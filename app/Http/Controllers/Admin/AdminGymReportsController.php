<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReportSchedule;
use App\Services\Reports\GymReportBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Response;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Gym Reports (/admin/reports/gyms).
 *
 * Serves the React page shell with an embedded payload, a JSON endpoint the
 * page re-fetches on filter changes / auto-refresh, and a CSV export. The
 * figures themselves are built by GymReportBuilder, which the scheduled-report
 * sender shares so an emailed report matches the page exactly.
 */
class AdminGymReportsController extends Controller
{
    public function __construct(private readonly GymReportBuilder $builder)
    {
    }

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.reports.gyms', [
            'gymReportsPayload' => $this->payload($request),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->payload($request));
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $filters = $this->builder->normaliseFilters($request->query());
        $csv = $this->builder->toCsv($this->builder->build($filters, exportAll: true));
        $filename = sprintf('gym-reports-%s-to-%s.csv', $filters['from'], $filters['to']);

        return Response::streamDownload(
            function () use ($csv): void {
                echo $csv;
            },
            $filename,
            ['Content-Type' => 'text/csv; charset=UTF-8']
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function payload(Request $request): array
    {
        $filters = $this->builder->normaliseFilters($request->query());

        return array_merge($this->builder->build($filters), [
            'filterSummary' => $this->builder->describeFilters($filters),
            'schedules' => $this->schedules(),
            'urls' => [
                'data' => route('admin.reports.gyms.data'),
                'export' => route('admin.reports.gyms.export'),
                'reports' => route('admin.reports.index'),
                'schedules' => route('admin.reports.schedules.store'),
            ],
        ]);
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function schedules(): array
    {
        return ReportSchedule::query()
            ->where('report_key', ReportSchedule::REPORT_GYMS)
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get()
            ->map(fn (ReportSchedule $schedule) => $schedule->toPayload($this->builder))
            ->all();
    }

    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }
}
