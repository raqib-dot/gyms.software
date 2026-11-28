<?php

namespace App\Http\Controllers;

use App\Models\Gym;
use App\Models\GymReportExport;
use App\Models\GymReportSchedule;
use App\Services\AttendanceReportPayload;
use App\Services\ClassReportPayload;
use App\Services\MembershipReportPayload;
use App\Services\ReportingService;
use App\Services\Reports\GymReportCsv;
use App\Services\Reports\GymReportScheduleAccess;
use App\Services\ReportsOverviewPayload;
use App\Services\RevenueReportPayload;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class ReportController extends Controller
{
    public function __construct(
        protected ReportingService $reportingService,
        protected ReportsOverviewPayload $overviewPayload,
        protected RevenueReportPayload $revenuePayload,
        protected MembershipReportPayload $membershipPayload,
        protected AttendanceReportPayload $attendancePayload,
        protected ClassReportPayload $classPayload,
        protected GymReportCsv $reportCsv,
    ) {}

    /**
     * The reports overview page (React).
     */
    public function index(Request $request): View
    {
        $gym = $this->currentGym($request);

        return view('reports.index', [
            'reportsPayload' => $this->overviewPayload->build($gym, $request->query()),
        ]);
    }

    /**
     * The overview payload rebuilt for a new date range or filter set.
     */
    public function data(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);

        return response()->json($this->overviewPayload->build($gym, $request->query()));
    }

    /**
     * Resolve the viewer's gym and align the clock with it.
     */
    protected function currentGym(Request $request): Gym
    {
        $gymId = (int) $request->user()->gym_id;
        TenantContext::applyGymTimezoneByGymId($gymId);

        return Gym::query()->findOrFail($gymId);
    }

    /**
     * The revenue report page (React).
     */
    public function revenue(Request $request): View
    {
        $gym = $this->currentGym($request);
        $query = $this->translateLegacyPeriod($request->query());

        return view('reports.revenue', [
            'revenuePayload' => $this->revenuePayload->build($gym, $query),
        ]);
    }

    /**
     * The revenue payload rebuilt for a new date range or filter set.
     */
    public function revenueData(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);

        return response()->json($this->revenuePayload->build($gym, $request->query()));
    }

    /**
     * The membership report page (React).
     */
    public function memberships(Request $request): View
    {
        $gym = $this->currentGym($request);
        $query = $this->translateLegacyPeriod($request->query());

        return view('reports.memberships', [
            'membershipPayload' => $this->membershipPayload->build($gym, $query),
        ]);
    }

    /**
     * The membership payload rebuilt for a new date range or filter set.
     */
    public function membershipsData(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);

        return response()->json($this->membershipPayload->build($gym, $request->query()));
    }

    /**
     * The attendance report page (React).
     */
    public function attendance(Request $request): View
    {
        $gym = $this->currentGym($request);
        $query = $this->translateLegacyPeriod($request->query());

        return view('reports.attendance', [
            'attendancePayload' => $this->attendancePayload->build($gym, $query),
        ]);
    }

    /**
     * The attendance payload rebuilt for a new date range or filter set.
     */
    public function attendanceData(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);

        return response()->json($this->attendancePayload->build($gym, $request->query()));
    }

    /**
     * The classes report page (React).
     */
    public function classes(Request $request): View
    {
        $gym = $this->currentGym($request);
        $query = $this->translateLegacyPeriod($request->query());

        return view('reports.classes', [
            'classPayload' => $this->classPayload->build($gym, $query),
        ]);
    }

    /**
     * The classes payload rebuilt for a new date range or filter set.
     */
    public function classesData(Request $request): JsonResponse
    {
        $gym = $this->currentGym($request);

        return response()->json($this->classPayload->build($gym, $request->query()));
    }

    /**
     * Export a report as CSV, or the overview as PDF.
     */
    public function export(Request $request, string $type)
    {
        abort_unless(in_array($type, GymReportSchedule::REPORT_TYPES, true), 404);

        $gym = $this->currentGym($request);
        $gymId = (int) $gym->id;

        $format = $request->input('format', 'csv') === 'pdf' ? 'pdf' : 'csv';
        if ($format === 'pdf' && !in_array($type, ['overview', 'revenue', 'memberships', 'attendance', 'classes'], true)) {
            $format = 'csv';
        }

        $query = $this->translateLegacyPeriod($request->query());
        // Each report reads the query with its own rules: the same dates the
        // page showed, plus its filters (payment method, location, plan...).
        // The CSV used to get the dates only, so a "card only" export held
        // cash as well and disagreed with the PDF of the same view.
        $filters = match ($type) {
            'revenue' => $this->revenuePayload->normalizeFilters($gymId, $query),
            'memberships' => $this->membershipPayload->normalizeFilters($gymId, $query),
            'attendance' => $this->attendancePayload->normalizeFilters($gymId, $query),
            'classes' => $this->classPayload->normalizeFilters($gymId, $query),
            default => $this->overviewPayload->normalizeFilters($gymId, $query),
        };
        $from = $filters['fromDate'];
        $to = $filters['toDate'];

        GymReportExport::create([
            'gym_id' => $gymId,
            'user_id' => $request->user()->id,
            'report_type' => $type,
            'format' => $format,
            'period_start' => $from->toDateString(),
            'period_end' => $to->toDateString(),
        ]);

        $filename = sprintf('%s-report-%s.%s', $type, now()->format('Y-m-d'), $format);

        if ($type === 'overview') {
            $payload = $this->overviewPayload->build($gym, $query);

            if ($format === 'pdf') {
                return $this->reportPdf('reports.overview-pdf', $payload, $filename);
            }

            $csv = $this->reportCsv->overview($payload);
        } elseif ($type === 'revenue' && $format === 'pdf') {
            return $this->reportPdf('reports.revenue-pdf', $this->revenuePayload->build($gym, $query), $filename);
        } elseif ($type === 'memberships' && $format === 'pdf') {
            return $this->reportPdf('reports.memberships-pdf', $this->membershipPayload->build($gym, $query), $filename);
        } elseif ($type === 'attendance' && $format === 'pdf') {
            return $this->reportPdf('reports.attendance-pdf', $this->attendancePayload->build($gym, $query), $filename);
        } elseif ($type === 'classes' && $format === 'pdf') {
            return $this->reportPdf('reports.classes-pdf', $this->classPayload->build($gym, $query), $filename);
        } elseif ($type === 'attendance') {
            // A year of check-ins at a busy gym is hundreds of thousands of
            // rows. They are sent as they are read, so the download starts
            // at once and the file is never held in memory whole.
            @set_time_limit(0);

            return response()->streamDownload(
                function () use ($gymId, $from, $to, $filters): void {
                    $out = fopen('php://output', 'w');
                    $this->reportCsv->writeAttendance($out, $gymId, $from, $to, $filters);
                    fclose($out);
                },
                $filename,
                ['Content-Type' => 'text/csv']
            );
        } else {
            $csv = $this->reportCsv->build($type, $gymId, $from, $to, [], $filters);
        }

        return response()->streamDownload(
            function () use ($csv): void {
                echo $csv;
            },
            $filename,
            ['Content-Type' => 'text/csv']
        );
    }

    /**
     * Render a report payload as a PDF download.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function reportPdf(string $view, array $payload, string $filename)
    {
        abort_unless(class_exists(\Dompdf\Dompdf::class), 404);

        $options = new \Dompdf\Options;
        $options->set('isRemoteEnabled', false);

        $dompdf = new \Dompdf\Dompdf($options);
        $dompdf->loadHtml(view($view, ['payload' => $payload])->render());
        $dompdf->setPaper('a4');
        $dompdf->render();

        return response($dompdf->output(), 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => "attachment; filename=\"{$filename}\"",
        ]);
    }

    /**
     * Old export links pass ?period=; map it onto the preset params the
     * overview payload understands.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    protected function translateLegacyPeriod(array $query): array
    {
        if (!isset($query['period']) || isset($query['preset']) || isset($query['from'])) {
            return $query;
        }

        return match ($query['period']) {
            'week' => ['preset' => '7d'] + $query,
            'quarter' => [
                'preset' => 'custom',
                'from' => now()->startOfQuarter()->toDateString(),
                'to' => today()->toDateString(),
            ] + $query,
            'year' => [
                'preset' => 'custom',
                'from' => now()->startOfYear()->toDateString(),
                'to' => today()->toDateString(),
            ] + $query,
            default => ['preset' => 'month'] + $query,
        };
    }

    /**
     * Save a new emailed report schedule.
     */
    public function storeSchedule(Request $request): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'report_type' => ['required', Rule::in(GymReportSchedule::REPORT_TYPES)],
            'frequency' => ['required', Rule::in(GymReportSchedule::FREQUENCIES)],
            'day_of_week' => ['nullable', 'integer', 'between:0,6'],
            'day_of_month' => ['nullable', 'integer', 'between:1,28'],
            'send_at' => ['required', 'date_format:H:i'],
            'recipients' => ['required', 'array', 'min:1', 'max:10'],
            'recipients.*' => ['required', 'email', 'max:190'],
        ]);

        $gym = $this->currentGym($request);

        $schedule = new GymReportSchedule([
            'name' => $data['name'],
            'report_type' => $data['report_type'],
            'frequency' => $data['frequency'],
            'day_of_week' => $data['frequency'] === GymReportSchedule::FREQUENCY_WEEKLY
                ? (int) ($data['day_of_week'] ?? 1)
                : null,
            'day_of_month' => $data['frequency'] === GymReportSchedule::FREQUENCY_MONTHLY
                ? (int) ($data['day_of_month'] ?? 1)
                : null,
            'send_at' => $data['send_at'].':00',
            'timezone' => (string) ($gym->timezone ?: 'UTC'),
            'recipients' => array_values(array_unique($data['recipients'])),
            'is_active' => true,
        ]);
        $schedule->gym_id = (int) $gym->id;
        $schedule->created_by = $request->user()->id;
        $schedule->next_run_at = $schedule->computeNextRunAt(now());
        $schedule->save();

        return response()->json(['message' => 'Schedule saved. The first report goes out '.$schedule->next_run_at->timezone($schedule->timezone)->format('M j \a\t H:i').'.']);
    }

    /**
     * Pause or resume a schedule.
     */
    public function toggleSchedule(Request $request, GymReportSchedule $schedule): JsonResponse
    {
        // A schedule paused because its creator lost reports would start
        // mailing their chosen addresses again, and the owner cannot see who
        // those are. They set up a new one instead.
        if (! $schedule->is_active) {
            $blocked = app(GymReportScheduleAccess::class)->resumeBlockedReason($schedule);
            if ($blocked !== null) {
                return response()->json(['message' => $blocked], 422);
            }
        }

        $schedule->is_active = !$schedule->is_active;
        if ($schedule->is_active) {
            $schedule->next_run_at = $schedule->computeNextRunAt(now());
        }
        $schedule->save();

        return response()->json([
            'message' => $schedule->is_active ? 'Schedule resumed.' : 'Schedule paused.',
        ]);
    }

    /**
     * Delete a schedule.
     */
    public function destroySchedule(Request $request, GymReportSchedule $schedule): JsonResponse
    {
        $schedule->delete();

        return response()->json(['message' => 'Schedule deleted.']);
    }

}
