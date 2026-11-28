<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ReportSchedule;
use App\Services\Reports\GymReportBuilder;
use App\Services\Reports\ScheduledReportSender;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Manages the saved "email me this report" schedules shown on the admin report
 * pages. Schedules belong to the platform, not to an individual admin, so any
 * software admin can see and edit the whole list.
 */
class AdminReportScheduleController extends Controller
{
    public function __construct(
        private readonly GymReportBuilder $builder,
        private readonly ScheduledReportSender $sender,
    ) {
    }

    public function index(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        // ?report_key[]=x arrives as an array; treat it as not sent rather than 500.
        $reportKey = $request->query('report_key', ReportSchedule::REPORT_GYMS);
        $reportKey = is_string($reportKey) ? $reportKey : ReportSchedule::REPORT_GYMS;

        return response()->json(['schedules' => $this->listFor($reportKey)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $data = $this->validated($request);

        $schedule = new ReportSchedule($data);
        $schedule->created_by = $request->user()->id;
        $schedule->next_run_at = $schedule->computeNextRunAt();
        $schedule->save();

        return response()->json([
            'schedule' => $schedule->toPayload($this->builder),
            'schedules' => $this->listFor($schedule->report_key),
        ], 201);
    }

    public function update(Request $request, ReportSchedule $schedule): JsonResponse
    {
        $this->authorizeAdmin($request);

        // Toggling active state is its own action and carries no other fields.
        if ($request->has('is_active') && $request->keys() === ['is_active']) {
            $schedule->is_active = $request->boolean('is_active');
            $schedule->next_run_at = $schedule->is_active ? $schedule->computeNextRunAt() : null;
            $schedule->save();

            return response()->json([
                'schedule' => $schedule->toPayload($this->builder),
                'schedules' => $this->listFor($schedule->report_key),
            ]);
        }

        $schedule->fill($this->validated($request, $schedule));
        $schedule->next_run_at = $schedule->is_active ? $schedule->computeNextRunAt() : null;
        $schedule->save();

        return response()->json([
            'schedule' => $schedule->toPayload($this->builder),
            'schedules' => $this->listFor($schedule->report_key),
        ]);
    }

    public function destroy(Request $request, ReportSchedule $schedule): JsonResponse
    {
        $this->authorizeAdmin($request);

        $reportKey = (string) $schedule->report_key;
        $schedule->delete();

        return response()->json(['schedules' => $this->listFor($reportKey)]);
    }

    /**
     * Send a schedule immediately without moving its next scheduled delivery.
     */
    public function sendNow(Request $request, ReportSchedule $schedule): JsonResponse
    {
        $this->authorizeAdmin($request);

        $sent = $this->sender->send($schedule, advance: false);
        $schedule->refresh();

        return response()->json([
            'sent' => $sent,
            'message' => $sent
                ? sprintf('Sent to %s.', implode(', ', (array) $schedule->recipients))
                : ($schedule->last_error ?: 'The report could not be sent.'),
            'schedule' => $schedule->toPayload($this->builder),
            'schedules' => $this->listFor($schedule->report_key),
        ], $sent ? 200 : 422);
    }

    /**
     * @return array<string, mixed>
     */
    private function validated(Request $request, ?ReportSchedule $existing = null): array
    {
        $validated = $request->validate([
            'report_key' => [$existing ? 'sometimes' : 'required', Rule::in([ReportSchedule::REPORT_GYMS])],
            'name' => ['required', 'string', 'max:120'],
            'frequency' => ['required', Rule::in(ReportSchedule::FREQUENCIES)],
            'day_of_week' => ['nullable', 'integer', 'between:0,6', Rule::requiredIf(fn () => $request->input('frequency') === ReportSchedule::FREQUENCY_WEEKLY)],
            'day_of_month' => ['nullable', 'integer', 'between:1,28', Rule::requiredIf(fn () => $request->input('frequency') === ReportSchedule::FREQUENCY_MONTHLY)],
            'send_at' => ['required', 'date_format:H:i'],
            'timezone' => ['required', 'string', 'timezone'],
            'recipients' => ['required', 'array', 'min:1', 'max:20'],
            'recipients.*' => ['required', 'email:rfc', 'max:190'],
            'filters' => ['nullable', 'array'],
            'is_active' => ['sometimes', 'boolean'],
        ], [
            'day_of_week.required' => 'Choose which day of the week to send on.',
            'day_of_month.required' => 'Choose which day of the month to send on.',
            'recipients.required' => 'Add at least one email address.',
            'recipients.*.email' => 'Check the email addresses — one of them is not valid.',
        ]);

        // Only the fields the report page actually understands are stored, and
        // paging is dropped so an emailed report always covers every row.
        $filters = $this->builder->normaliseFilters($validated['filters'] ?? []);
        unset($filters['page'], $filters['per_page']);

        // The edit form sends no filters: a schedule keeps the ones it was
        // saved with, so an edit without them must not reset them to defaults.
        if ($existing !== null && ! isset($validated['filters'])) {
            $filters = (array) $existing->filters;
        }

        return [
            'report_key' => $validated['report_key'] ?? $existing?->report_key ?? ReportSchedule::REPORT_GYMS,
            'name' => $validated['name'],
            'frequency' => $validated['frequency'],
            'day_of_week' => $validated['frequency'] === ReportSchedule::FREQUENCY_WEEKLY ? (int) $validated['day_of_week'] : null,
            'day_of_month' => $validated['frequency'] === ReportSchedule::FREQUENCY_MONTHLY ? (int) $validated['day_of_month'] : null,
            'send_at' => $validated['send_at'] . ':00',
            'timezone' => $validated['timezone'],
            'recipients' => array_values(array_unique($validated['recipients'])),
            'filters' => $filters,
            'is_active' => $validated['is_active'] ?? $existing?->is_active ?? true,
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function listFor(string $reportKey): array
    {
        return ReportSchedule::query()
            ->where('report_key', $reportKey)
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
