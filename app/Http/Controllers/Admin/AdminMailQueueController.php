<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use App\Models\Setting;
use App\Services\MailQueueStatsService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\View\View;

class AdminMailQueueController extends Controller
{
    use ReadsScalarQueryInput;

    private const SIDE_PANEL_ROW_LIMIT = 6;

    public function __construct(private readonly MailQueueStatsService $queueStats)
    {
    }

    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()?->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    public function index(Request $request): View
    {
        $this->authorizeAdmin($request);

        return view('admin.mail-queue.index', [
            'mailQueuePayload' => $this->buildPayload($request),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->buildPayload($request));
    }

    /**
     * Run one bounded pass of the database queue worker from the page.
     */
    public function runWorker(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        if ($this->queuePaused()) {
            return response()->json([
                'message' => 'Queue workers are paused from System Settings → Maintenance. Resume them before running a worker pass.',
            ], 409);
        }

        $tries = max(1, min(10, (int) Setting::get('advanced.queue.retry_attempts', 5)));

        Artisan::call('queue:work', [
            '--queue' => 'gym-emails,launches,default',
            '--stop-when-empty' => true,
            '--max-time' => 30,
            '--max-jobs' => 200,
            '--tries' => $tries,
            '--backoff' => $this->queueBackoff(),
        ]);

        $output = trim(Artisan::output());
        $processed = preg_match_all('/\b(DONE|Processed)\b/i', $output, $matches);

        return response()->json([
            'message' => $processed > 0
                ? "Worker pass finished. {$processed} job(s) processed."
                : 'Worker pass finished. The queue was already empty.',
            'payload' => $this->buildPayload($request),
        ]);
    }

    /**
     * Make a delayed/retrying job available to workers immediately.
     */
    public function releaseJob(Request $request, int $job): JsonResponse
    {
        $this->authorizeAdmin($request);

        $updated = 0;
        if (Schema::hasTable('jobs')) {
            $updated = DB::table('jobs')
                ->where('id', $job)
                ->whereNull('reserved_at')
                ->update(['available_at' => now()->timestamp]);
        }

        return response()->json([
            'message' => $updated > 0
                ? "Job #{$job} is now available to the next worker pass."
                : "Job #{$job} is reserved by a worker or no longer queued.",
            'payload' => $this->buildPayload($request),
        ], $updated > 0 ? 200 : 409);
    }

    /**
     * Delete a queued job row that has not been picked up by a worker.
     */
    public function deleteJob(Request $request, int $job): JsonResponse
    {
        $this->authorizeAdmin($request);

        $deleted = 0;
        if (Schema::hasTable('jobs')) {
            $deleted = DB::table('jobs')
                ->where('id', $job)
                ->whereNull('reserved_at')
                ->delete();
        }

        return response()->json([
            'message' => $deleted > 0
                ? "Job #{$job} was removed from the queue."
                : "Job #{$job} is reserved by a worker or no longer queued.",
            'payload' => $this->buildPayload($request),
        ], $deleted > 0 ? 200 : 409);
    }

    /**
     * Full JSON payload for the React Mail Queue page.
     *
     * @return array<string, mixed>
     */
    protected function buildPayload(Request $request): array
    {
        $filters = $this->resolveFilters($request);
        $maxTries = max(1, min(10, (int) Setting::get('advanced.queue.retry_attempts', 5)));

        $jobsPage = $this->queuedMailJobs($request, $filters, $maxTries);
        $jobCounts = $this->mailJobCounts($filters);
        $failed = $this->failedMailJobs($maxTries);
        $pendingLogs = $this->pendingMailLogs();
        $volume = $this->mailVolumeStats();

        return [
            'urls' => [
                'index' => route('admin.mail-queue.index'),
                'data' => route('admin.mail-queue.data'),
                'runWorker' => route('admin.mail-queue.run-worker'),
                'releaseJobBase' => route('admin.mail-queue.index').'/jobs/',
                'mailHistory' => route('admin.mail-history.index'),
                'pendingLogs' => route('admin.mail-history.index').'?status='.EmailLog::STATUS_PENDING,
                'failedLogs' => route('admin.mail-history.index').'?status='.EmailLog::STATUS_FAILED,
                'workerSettings' => route('admin.settings.index'),
            ],
            'csrf' => csrf_token(),
            'stats' => [
                'queued' => [
                    'value' => $jobCounts['total'],
                    'availableNow' => $jobCounts['availableNow'],
                ],
                'inProgress' => [
                    'value' => $jobCounts['reserved'],
                ],
                'failed' => [
                    'value' => $failed['total'],
                    'deltaPct' => $failed['deltaPct'],
                ],
                'pendingLogs' => [
                    'value' => $pendingLogs['total'],
                ],
                'throughput24h' => [
                    'value' => $volume['sent24h'],
                    'deltaPct' => $volume['sentDeltaPct'],
                ],
                'avgProcessing' => [
                    'seconds' => $volume['avgSeconds'],
                    'deltaSeconds' => $volume['avgDeltaSeconds'],
                ],
            ],
            'health' => $this->queueHealth($jobCounts, $failed, $volume),
            'filters' => $filters,
            'options' => [
                'queues' => $this->queueOptions(),
                'states' => [
                    ['value' => 'pending', 'label' => 'Pending'],
                    ['value' => 'in_progress', 'label' => 'In Progress'],
                    ['value' => 'scheduled', 'label' => 'Scheduled / Retrying'],
                ],
                'perPage' => [25, 50, 100, 200],
            ],
            'jobs' => $jobsPage['rows'],
            'jobsPagination' => $jobsPage['pagination'],
            'pendingLogs' => $pendingLogs,
            'failedJobs' => $failed,
            'maxTries' => $maxTries,
            'generatedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private function resolveFilters(Request $request): array
    {
        $perPage = (int) $request->integer('per_page', 25);
        if (! in_array($perPage, [25, 50, 100, 200], true)) {
            $perPage = 25;
        }

        $state = trim($this->scalarInput($request, 'state', ''));
        if (! in_array($state, ['pending', 'in_progress', 'scheduled'], true)) {
            $state = '';
        }

        return [
            'search' => trim($this->scalarInput($request, 'search', '')),
            'queue' => trim($this->scalarInput($request, 'queue', '')),
            'state' => $state,
            'per_page' => (string) $perPage,
            'date_from' => $this->validDateInput($this->scalarInput($request, 'date_from', '')),
            'date_to' => $this->validDateInput($this->scalarInput($request, 'date_to', '')),
        ];
    }

    private function validDateInput(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        try {
            Carbon::parse($value);

            return $value;
        } catch (\Throwable) {
            return '';
        }
    }

    private function applyJobFilters(object $query, array $filters): void
    {
        $this->queueStats->applyMailJobFilter($query, 'payload', 'queue');

        if ($filters['queue'] !== '') {
            $query->where('queue', $filters['queue']);
        }

        if ($filters['search'] !== '') {
            $query->where(function ($builder) use ($filters): void {
                $builder->where('payload', 'like', '%'.$filters['search'].'%')
                    ->orWhere('queue', 'like', '%'.$filters['search'].'%');
            });
        }

        if ($filters['state'] === 'in_progress') {
            $query->whereNotNull('reserved_at');
        } elseif ($filters['state'] === 'pending') {
            $query->whereNull('reserved_at')->where('available_at', '<=', now()->timestamp);
        } elseif ($filters['state'] === 'scheduled') {
            $query->whereNull('reserved_at')->where('available_at', '>', now()->timestamp);
        }

        if ($filters['date_from'] !== '') {
            $query->where('created_at', '>=', Carbon::parse($filters['date_from'])->startOfDay()->timestamp);
        }

        if ($filters['date_to'] !== '') {
            $query->where('created_at', '<=', Carbon::parse($filters['date_to'])->endOfDay()->timestamp);
        }
    }

    /**
     * @return array{rows: array<int, array<string, mixed>>, pagination: array<string, int>}
     */
    private function queuedMailJobs(Request $request, array $filters, int $maxTries): array
    {
        $emptyPagination = [
            'page' => 1,
            'perPage' => (int) $filters['per_page'],
            'total' => 0,
            'lastPage' => 1,
            'from' => 0,
            'to' => 0,
        ];

        if (! Schema::hasTable('jobs')) {
            return ['rows' => [], 'pagination' => $emptyPagination];
        }

        $query = DB::table('jobs')->orderByDesc('id');
        $this->applyJobFilters($query, $filters);

        $paginator = $query->paginate((int) $filters['per_page'])->withQueryString();

        $rows = collect($paginator->items())
            ->map(fn ($job): array => $this->mapQueuedJob($job, $maxTries))
            ->values()
            ->all();

        return [
            'rows' => $rows,
            'pagination' => [
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
                'lastPage' => $paginator->lastPage(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ],
        ];
    }

    /**
     * @return array{total: int, reserved: int, availableNow: int, oldestSeconds: int|null}
     */
    private function mailJobCounts(array $filters): array
    {
        if (! Schema::hasTable('jobs')) {
            return ['total' => 0, 'reserved' => 0, 'availableNow' => 0, 'oldestSeconds' => null];
        }

        $unfiltered = ['search' => '', 'queue' => '', 'state' => '', 'per_page' => '25', 'date_from' => '', 'date_to' => ''];

        $query = DB::table('jobs');
        $this->applyJobFilters($query, array_merge($unfiltered, [
            'search' => $filters['search'],
            'queue' => $filters['queue'],
            'date_from' => $filters['date_from'],
            'date_to' => $filters['date_to'],
        ]));

        $oldestCreatedAt = (clone $query)->whereNull('reserved_at')->min('created_at');

        return [
            'total' => (clone $query)->count(),
            'reserved' => (clone $query)->whereNotNull('reserved_at')->count(),
            'availableNow' => (clone $query)->whereNull('reserved_at')->where('available_at', '<=', now()->timestamp)->count(),
            'oldestSeconds' => is_numeric($oldestCreatedAt)
                ? max(0, now()->timestamp - (int) $oldestCreatedAt)
                : null,
        ];
    }

    /**
     * @return array{total: int, deltaPct: float|null, rows: array<int, array<string, mixed>>}
     */
    private function failedMailJobs(int $maxTries): array
    {
        if (! Schema::hasTable('failed_jobs')) {
            return ['total' => 0, 'deltaPct' => null, 'rows' => []];
        }

        $base = DB::table('failed_jobs');
        $this->queueStats->applyMailJobFilter($base, 'payload', 'queue');

        $rows = (clone $base)
            ->orderByDesc('id')
            ->limit(self::SIDE_PANEL_ROW_LIMIT)
            ->get()
            ->map(fn ($job): array => $this->mapFailedJob($job, $maxTries))
            ->values()
            ->all();

        $failedLast24h = (clone $base)->where('failed_at', '>=', now()->subDay())->count();
        $failedPrev24h = (clone $base)
            ->where('failed_at', '>=', now()->subDays(2))
            ->where('failed_at', '<', now()->subDay())
            ->count();

        return [
            'total' => (clone $base)->count(),
            'deltaPct' => $this->deltaPct($failedLast24h, $failedPrev24h),
            'rows' => $rows,
        ];
    }

    /**
     * @return array{total: int, rows: array<int, array<string, mixed>>}
     */
    private function pendingMailLogs(): array
    {
        if (! Schema::hasTable('email_logs')) {
            return ['total' => 0, 'rows' => []];
        }

        $rows = EmailLog::query()
            ->with(['gym:id,name'])
            ->where('status', EmailLog::STATUS_PENDING)
            ->orderByDesc('created_at')
            ->limit(self::SIDE_PANEL_ROW_LIMIT)
            ->get()
            ->map(fn (EmailLog $log): array => [
                'id' => (int) $log->id,
                'when' => $log->created_at?->toIso8601String(),
                'recipientEmail' => (string) ($log->recipient_email ?? ''),
                'recipientName' => (string) ($log->recipient_name ?? ''),
                'gymName' => $log->gym?->name,
                'subject' => (string) ($log->subject ?? ''),
                'typeLabel' => Str::of((string) ($log->email_type ?: 'transactional'))->replace('_', ' ')->title()->toString(),
            ])
            ->values()
            ->all();

        return [
            'total' => EmailLog::query()->where('status', EmailLog::STATUS_PENDING)->count(),
            'rows' => $rows,
        ];
    }

    /**
     * Outbound mail volume and processing-time stats from the email log.
     *
     * @return array{
     *     sent24h: int, sentDeltaPct: float|null,
     *     avgSeconds: float|null, avgDeltaSeconds: float|null,
     *     sparkline: array<int, int>
     * }
     */
    private function mailVolumeStats(): array
    {
        if (! Schema::hasTable('email_logs')) {
            return ['sent24h' => 0, 'sentDeltaPct' => null, 'avgSeconds' => null, 'avgDeltaSeconds' => null, 'sparkline' => array_fill(0, 24, 0)];
        }

        $sentBase = EmailLog::query()->where('status', EmailLog::STATUS_SENT);

        $sent24h = (clone $sentBase)->where('created_at', '>=', now()->subDay())->count();
        $sentPrev24h = (clone $sentBase)
            ->where('created_at', '>=', now()->subDays(2))
            ->where('created_at', '<', now()->subDay())
            ->count();

        return [
            'sent24h' => $sent24h,
            'sentDeltaPct' => $this->deltaPct($sent24h, $sentPrev24h),
            'avgSeconds' => $this->avgProcessingSeconds(now()->subDay(), now()),
            'avgDeltaSeconds' => $this->avgProcessingDelta(),
            'sparkline' => $this->hourlyVolumeSparkline(),
        ];
    }

    private function avgProcessingSeconds(Carbon $from, Carbon $to): ?float
    {
        $samples = EmailLog::query()
            ->where('status', EmailLog::STATUS_SENT)
            ->whereNotNull('sent_at')
            ->where('created_at', '>=', $from)
            ->where('created_at', '<', $to)
            ->orderByDesc('id')
            ->limit(500)
            ->get(['created_at', 'sent_at'])
            ->map(fn (EmailLog $log): ?int => ($log->created_at && $log->sent_at)
                ? max(0, $log->sent_at->getTimestamp() - $log->created_at->getTimestamp())
                : null)
            ->filter(fn (?int $seconds): bool => $seconds !== null && $seconds < 3600);

        if ($samples->isEmpty()) {
            return null;
        }

        return round($samples->avg(), 2);
    }

    private function avgProcessingDelta(): ?float
    {
        $current = $this->avgProcessingSeconds(now()->subDay(), now());
        $previous = $this->avgProcessingSeconds(now()->subDays(2), now()->subDay());

        if ($current === null || $previous === null) {
            return null;
        }

        return round($current - $previous, 2);
    }

    /**
     * Emails created per hour across the last 24 hours, oldest hour first.
     *
     * @return array<int, int>
     */
    private function hourlyVolumeSparkline(): array
    {
        $buckets = array_fill(0, 24, 0);
        $windowStart = now()->subHours(23)->startOfHour();

        EmailLog::query()
            ->where('created_at', '>=', $windowStart)
            ->orderByDesc('id')
            ->limit(50000)
            ->pluck('created_at')
            ->each(function ($createdAt) use (&$buckets, $windowStart): void {
                if (! $createdAt instanceof Carbon) {
                    return;
                }

                $bucket = (int) floor($windowStart->diffInMinutes($createdAt, false) / 60);
                if ($bucket >= 0 && $bucket < 24) {
                    $buckets[$bucket]++;
                }
            });

        return $buckets;
    }

    /**
     * @param  array{total: int, reserved: int, availableNow: int, oldestSeconds: int|null}  $jobCounts
     * @param  array{total: int, deltaPct: float|null}  $failed
     * @param  array{sent24h: int, sentDeltaPct: float|null, avgSeconds: float|null, sparkline: array<int, int>}  $volume
     * @return array<string, mixed>
     */
    private function queueHealth(array $jobCounts, array $failed, array $volume): array
    {
        $paused = $this->queuePaused();
        $oldestSeconds = $jobCounts['oldestSeconds'];
        $latency = $volume['avgSeconds'];

        $issues = [];
        if ($paused) {
            $issues[] = 'Queue workers are paused from System Settings → Maintenance.';
        }
        if ($oldestSeconds !== null && $oldestSeconds > 900) {
            $issues[] = 'The oldest queued mail job has been waiting more than 15 minutes.';
        }
        if ($failed['total'] > 0) {
            $issues[] = 'There are failed mail jobs awaiting review.';
        }

        return [
            'status' => $issues === [] ? 'healthy' : 'attention',
            'summary' => $issues === [] ? 'All systems operational' : $issues[0],
            'workers' => [
                'paused' => $paused,
                'label' => $paused ? 'Paused' : 'Scheduled',
                'detail' => $paused
                    ? 'Resume from System Settings → Maintenance'
                    : 'Background pass every minute',
            ],
            'latencySeconds' => $latency,
            'latencyRating' => $latency === null ? null : ($latency <= 5 ? 'good' : ($latency <= 30 ? 'fair' : 'slow')),
            'oldestJobSeconds' => $oldestSeconds,
            'sparkline' => $volume['sparkline'],
            'trendPct' => $volume['sentDeltaPct'],
        ];
    }

    private function queuePaused(): bool
    {
        try {
            return filter_var(Setting::get('maintenance.queue.paused', false), FILTER_VALIDATE_BOOLEAN);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Seconds a failed job waits before each retry: the same waits as the
     * scheduled worker in routes/console.php. Without one, a job that fails
     * uses every try within this single pass.
     */
    private function queueBackoff(): string
    {
        return match ((string) Setting::get('advanced.queue.backoff_strategy', 'fixed')) {
            'linear' => '10,20,30,40,50,60,90,120,180,240',
            'exponential' => '10,30,60,120,300,600,900,1200,1800,3600',
            default => '60',
        };
    }

    private function deltaPct(int $current, int $previous): ?float
    {
        if ($previous <= 0) {
            return null;
        }

        return round((($current - $previous) / $previous) * 100, 1);
    }

    /**
     * @return array<int, string>
     */
    private function queueOptions(): array
    {
        $options = collect();

        if (Schema::hasTable('jobs')) {
            $options = $options->merge(
                DB::table('jobs')->distinct()->orderBy('queue')->pluck('queue')->all()
            );
        }

        if (Schema::hasTable('failed_jobs')) {
            $options = $options->merge(
                DB::table('failed_jobs')->distinct()->orderBy('queue')->pluck('queue')->all()
            );
        }

        return $options
            ->filter(fn ($queue): bool => is_string($queue) && trim($queue) !== '')
            ->unique()
            ->values()
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function mapQueuedJob(object $job, int $maxTries): array
    {
        $rawPayload = (string) ($job->payload ?? '');
        $payload = $this->decodedPayload($rawPayload);
        $displayName = $this->payloadDisplayName($payload);

        $reservedAt = $this->timestampToCarbon($job->reserved_at ?? null);
        $availableAt = $this->timestampToCarbon($job->available_at ?? null);
        $attempts = (int) ($job->attempts ?? 0);

        $state = 'pending';
        if ($reservedAt !== null) {
            $state = 'in_progress';
        } elseif ($availableAt !== null && $availableAt->isFuture()) {
            $state = 'scheduled';
        }

        return [
            'id' => (int) ($job->id ?? 0),
            'queue' => (string) ($job->queue ?? '') ?: 'default',
            'state' => $state,
            'name' => Str::afterLast($displayName, '\\'),
            'fullName' => $displayName,
            'attempts' => $attempts,
            'maxTries' => $maxTries,
            'isRetry' => $attempts > 0,
            'reservedAt' => $reservedAt?->toIso8601String(),
            'availableAt' => $availableAt?->toIso8601String(),
            'createdAt' => $this->timestampToCarbon($job->created_at ?? null)?->toIso8601String(),
            'payloadKind' => 'email',
            'payloadBytes' => strlen($rawPayload),
            'payloadExcerpt' => $this->payloadExcerpt($rawPayload, 600),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function mapFailedJob(object $job, int $maxTries): array
    {
        $rawPayload = (string) ($job->payload ?? '');
        $payload = $this->decodedPayload($rawPayload);
        $displayName = $this->payloadDisplayName($payload);

        $failedAt = null;
        if (! empty($job->failed_at)) {
            try {
                $failedAt = Carbon::parse((string) $job->failed_at);
            } catch (\Throwable) {
                $failedAt = null;
            }
        }

        return [
            'id' => (int) ($job->id ?? 0),
            'queue' => (string) ($job->queue ?? '') ?: 'default',
            'name' => Str::afterLast($displayName, '\\'),
            'fullName' => $displayName,
            'failedAt' => $failedAt?->toIso8601String(),
            'recipient' => $this->payloadRecipient($rawPayload),
            'maxTries' => $maxTries,
            'failureExcerpt' => Str::limit(trim((string) ($job->exception ?? '')), 220),
            'payloadExcerpt' => $this->payloadExcerpt($rawPayload, 600),
        ];
    }

    /**
     * Best-effort recipient address pulled out of the serialized payload.
     */
    private function payloadRecipient(string $payload): ?string
    {
        if (preg_match('/[a-z0-9._%+\-]+@[a-z0-9.\-]+\.[a-z]{2,}/i', $payload, $matches) === 1) {
            return strtolower($matches[0]);
        }

        return null;
    }

    /**
     * @return array<string, mixed>
     */
    private function decodedPayload(string $payload): array
    {
        $decoded = json_decode($payload, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function payloadDisplayName(array $payload): string
    {
        $displayName = trim((string) ($payload['displayName'] ?? data_get($payload, 'data.commandName', '')));

        return $displayName !== '' ? $displayName : 'Queued job';
    }

    private function payloadExcerpt(string $payload, int $limit = 180): string
    {
        return Str::limit(
            preg_replace('/\s+/', ' ', trim($payload)) ?: '',
            $limit
        );
    }

    private function timestampToCarbon(mixed $timestamp): ?Carbon
    {
        if (! is_numeric($timestamp)) {
            return null;
        }

        return Carbon::createFromTimestamp((int) $timestamp, date_default_timezone_get());
    }
}
