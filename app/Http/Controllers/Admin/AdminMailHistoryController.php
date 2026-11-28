<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use App\Models\Gym;
use App\Services\MailHistoryService;
use App\Services\MailResendService;
use App\Support\CsvCell;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminMailHistoryController extends Controller
{
    use ReadsScalarQueryInput;

    /**
     * Sortable columns exposed to the React table, mapped to real columns.
     *
     * @var array<string, string>
     */
    private const SORTABLE_COLUMNS = [
        'when' => 'created_at',
        'type' => 'email_type',
        'status' => 'status',
        'source' => 'source_type',
        'gym' => 'gym_id',
        'recipient' => 'recipient_email',
        'subject' => 'subject',
        'sender' => 'sender_email',
    ];

    private const EXPORT_ROW_LIMIT = 10000;

    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    public function index(Request $request, MailHistoryService $mailHistoryService): View
    {
        $this->authorizeAdmin($request);
        $mailHistoryService->pruneOldLogsIfDue();

        $mailHistoryPayload = $this->buildMailHistoryPayload($request);

        return view('admin.mail-history.index', compact('mailHistoryPayload'));
    }

    public function data(Request $request, MailHistoryService $mailHistoryService): JsonResponse
    {
        $this->authorizeAdmin($request);
        $mailHistoryService->pruneOldLogsIfDue();

        return response()->json($this->buildMailHistoryPayload($request));
    }

    /**
     * Stream the currently filtered window as CSV.
     */
    public function export(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $query = EmailLog::query()
            ->where('created_at', '>=', now()->subDays(30));

        $this->applyFilters($query, $request);
        $this->applySort($query, $request);

        $filename = 'email-history-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(function () use ($query): void {
            $out = fopen('php://output', 'w');
            fputcsv($out, [
                'When', 'Type', 'Status', 'Source Type', 'Source Class', 'Gym',
                'Recipient Name', 'Recipient Email', 'Subject', 'Sender Name',
                'Sender Email', 'Mailer', 'Message ID', 'Status Code', 'Error',
            ]);

            $exported = 0;
            $query
                ->with(['gym:id,name'])
                ->chunk(500, function ($logs) use ($out, &$exported): bool {
                    foreach ($logs as $log) {
                        if ($exported >= self::EXPORT_ROW_LIMIT) {
                            return false;
                        }

                        // Recipient names and subjects carry member-typed text.
                        fputcsv($out, CsvCell::row([
                            ($log->sent_at ?? $log->created_at)?->format('Y-m-d H:i:s'),
                            $log->email_type,
                            $log->status,
                            $log->source_type,
                            $log->source_class,
                            $log->gym?->name,
                            $log->recipient_name,
                            $log->recipient_email,
                            $log->subject,
                            $log->sender_name,
                            $log->sender_email,
                            $log->mailer,
                            $log->message_id,
                            $log->status_code,
                            $log->error_message,
                        ]));
                        $exported++;
                    }

                    return true;
                });

            fclose($out);
        }, $filename, ['Content-Type' => 'text/csv']);
    }

    public function show(Request $request, int $log): View
    {
        $this->authorizeAdmin($request);

        $entry = EmailLog::query()
            ->with(['gym:id,name', 'user:id,name,email,role,gym_id', 'content:id,size_bytes'])
            ->findOrFail($log);

        $metadata = is_array($entry->metadata) ? $entry->metadata : [];
        ksort($metadata);

        return view('admin.mail-history.show', [
            'entry' => $entry,
            'metadata' => $metadata,
        ]);
    }

    /**
     * Send the stored message again to this row's recipient only.
     */
    public function resend(Request $request, int $log, MailResendService $mailResendService): JsonResponse|RedirectResponse
    {
        $this->authorizeAdmin($request);

        $entry = EmailLog::query()->with('content')->findOrFail($log);
        $result = $mailResendService->resend($entry);

        if ($request->expectsJson()) {
            return response()->json([
                'success' => $result['success'],
                'message' => $result['message'],
                'showUrl' => $result['log'] ? route('admin.mail-history.show', ['log' => $result['log']->id]) : null,
            ], $result['success'] ? 200 : 422);
        }

        return back()->with($result['success'] ? 'success' : 'error', $result['message']);
    }

    /**
     * Full JSON payload for the React Email History page.
     *
     * @return array<string, mixed>
     */
    protected function buildMailHistoryPayload(Request $request): array
    {
        $windowStart = now()->subDays(30);

        $baseQuery = EmailLog::query()
            ->where('created_at', '>=', $windowStart);

        $this->applyFilters($baseQuery, $request);

        $perPage = max(20, min(200, (int) $request->integer('per_page', 50)));

        $logsQuery = (clone $baseQuery)
            ->with(['gym:id,name,slug']);
        $this->applySort($logsQuery, $request);

        $logs = $logsQuery
            ->paginate($perPage)
            ->withQueryString();

        $aggregateRow = (clone $baseQuery)
            ->selectRaw('COUNT(*) as total')
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as sent', [EmailLog::STATUS_SENT])
            ->selectRaw('SUM(CASE WHEN status = ? THEN 1 ELSE 0 END) as failed', [EmailLog::STATUS_FAILED])
            ->selectRaw('SUM(CASE WHEN email_type = ? THEN 1 ELSE 0 END) as otp', [EmailLog::TYPE_OTP])
            ->selectRaw('SUM(CASE WHEN email_type = ? THEN 1 ELSE 0 END) as transactional', [EmailLog::TYPE_TRANSACTIONAL])
            ->first();

        $gyms = Cache::remember('admin.mail-history.gyms', now()->addMinutes(15), static function () {
            return Gym::query()->orderBy('name')->get(['id', 'name']);
        });

        $emailTypeOptions = Cache::remember('admin.mail-history.email-types', now()->addMinutes(15), function () use ($windowStart) {
            return EmailLog::query()
                ->where('created_at', '>=', $windowStart)
                ->whereNotNull('email_type')
                ->where('email_type', '!=', '')
                ->distinct()
                ->orderBy('email_type')
                ->pluck('email_type')
                ->all();
        });

        $sourceTypeOptions = Cache::remember('admin.mail-history.source-types', now()->addMinutes(15), function () use ($windowStart) {
            return EmailLog::query()
                ->where('created_at', '>=', $windowStart)
                ->whereNotNull('source_type')
                ->where('source_type', '!=', '')
                ->distinct()
                ->orderBy('source_type')
                ->pluck('source_type')
                ->all();
        });

        [$sortKey, $sortDir] = $this->resolveSort($request);

        return [
            'urls' => [
                'index' => route('admin.mail-history.index'),
                'data' => route('admin.mail-history.data'),
                'export' => route('admin.mail-history.export'),
                'showBase' => route('admin.mail-history.index').'/',
            ],
            'csrf' => csrf_token(),
            'stats' => [
                'total' => (int) ($aggregateRow->total ?? 0),
                'sent' => (int) ($aggregateRow->sent ?? 0),
                'failed' => (int) ($aggregateRow->failed ?? 0),
                'otp' => (int) ($aggregateRow->otp ?? 0),
                'transactional' => (int) ($aggregateRow->transactional ?? 0),
            ],
            'filters' => [
                'search' => trim($this->scalarInput($request, 'search', '')),
                'status' => trim($this->scalarInput($request, 'status', '')),
                'email_type' => trim($this->scalarInput($request, 'email_type', '')),
                'source_type' => trim($this->scalarInput($request, 'source_type', '')),
                'gym_id' => is_numeric($request->input('gym_id')) ? (string) (int) $request->input('gym_id') : '',
                'recipient_email' => trim($this->scalarInput($request, 'recipient_email', '')),
                'sender_email' => trim($this->scalarInput($request, 'sender_email', '')),
                'date_from' => trim($this->scalarInput($request, 'date_from', '')),
                'date_to' => trim($this->scalarInput($request, 'date_to', '')),
                'per_page' => (string) $perPage,
            ],
            'sort' => ['key' => $sortKey, 'dir' => $sortDir],
            'options' => [
                'statuses' => [
                    ['value' => EmailLog::STATUS_SENT, 'label' => 'Sent'],
                    ['value' => EmailLog::STATUS_FAILED, 'label' => 'Failed'],
                    ['value' => EmailLog::STATUS_PENDING, 'label' => 'Pending'],
                    ['value' => EmailLog::STATUS_DELIVERED, 'label' => 'Delivered'],
                    ['value' => EmailLog::STATUS_BOUNCED, 'label' => 'Bounced'],
                    ['value' => EmailLog::STATUS_OPENED, 'label' => 'Opened'],
                ],
                'emailTypes' => array_values(array_map(
                    static fn (string $type): array => [
                        'value' => $type,
                        'label' => Str::of($type)->replace('_', ' ')->title()->toString(),
                    ],
                    $emailTypeOptions
                )),
                'sourceTypes' => array_values(array_map(
                    static fn (string $type): array => [
                        'value' => $type,
                        'label' => Str::of($type)->replace('_', ' ')->title()->toString(),
                    ],
                    $sourceTypeOptions
                )),
                'gyms' => $gyms
                    ->map(static fn (Gym $gym): array => ['id' => (int) $gym->id, 'name' => (string) $gym->name])
                    ->values()
                    ->all(),
                'perPage' => [20, 50, 100, 200],
            ],
            'logs' => collect($logs->items())
                ->map(fn (EmailLog $log): array => $this->serializeLogRow($log))
                ->values()
                ->all(),
            'pagination' => [
                'page' => $logs->currentPage(),
                'perPage' => $logs->perPage(),
                'total' => $logs->total(),
                'lastPage' => $logs->lastPage(),
                'from' => $logs->firstItem() ?? 0,
                'to' => $logs->lastItem() ?? 0,
            ],
            'windowStart' => $windowStart->toIso8601String(),
            'generatedAt' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    protected function serializeLogRow(EmailLog $log): array
    {
        $when = $log->sent_at ?? $log->created_at;

        return [
            'id' => (int) $log->id,
            'when' => $when?->toIso8601String(),
            'emailType' => (string) ($log->email_type ?? ''),
            'emailTypeLabel' => Str::of((string) ($log->email_type ?: 'transactional'))->replace('_', ' ')->title()->toString(),
            'status' => (string) ($log->status ?? ''),
            'statusLabel' => (string) $log->status_label,
            'statusCode' => (string) ($log->status_code ?? ''),
            'sourceType' => (string) ($log->source_type ?? ''),
            'sourceTypeLabel' => Str::of((string) ($log->source_type ?: 'raw'))->replace('_', ' ')->title()->toString(),
            'sourceClass' => $log->source_class ? Str::afterLast((string) $log->source_class, '\\') : null,
            'gymName' => $log->gym?->name,
            'gymSlug' => $log->gym?->slug,
            'recipientName' => (string) ($log->recipient_name ?? ''),
            'recipientEmail' => (string) ($log->recipient_email ?? ''),
            'recipientType' => (string) ($log->recipient_type ?: 'to'),
            'senderName' => (string) ($log->sender_name ?? ''),
            'senderEmail' => (string) ($log->sender_email ?? ''),
            'subject' => (string) ($log->subject ?? ''),
            'mailer' => (string) ($log->mailer ?? ''),
            'messageId' => (string) ($log->message_id ?? ''),
            'errorMessage' => (string) ($log->error_message ?? ''),
            'showUrl' => route('admin.mail-history.show', ['log' => $log->id]),
            'resendUrl' => $log->canBeResent() ? route('admin.mail-history.resend', ['log' => $log->id]) : null,
            'resentFromId' => $log->resent_from_id ? (int) $log->resent_from_id : null,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveSort(Request $request): array
    {
        $sortKey = trim($this->scalarInput($request, 'sort', 'when'));
        if (! array_key_exists($sortKey, self::SORTABLE_COLUMNS)) {
            $sortKey = 'when';
        }

        $sortDir = strtolower(trim($this->scalarInput($request, 'dir', ''))) === 'asc' ? 'asc' : 'desc';

        return [$sortKey, $sortDir];
    }

    private function applySort(Builder $query, Request $request): void
    {
        [$sortKey, $sortDir] = $this->resolveSort($request);

        $query
            ->orderBy(self::SORTABLE_COLUMNS[$sortKey], $sortDir)
            ->orderByDesc('id');
    }

    private function applyFilters(Builder $query, Request $request): void
    {
        $search = trim($this->scalarInput($request, 'search', ''));
        if ($search !== '') {
            $query->where(function (Builder $inner) use ($search): void {
                $inner->where('subject', 'like', "%{$search}%")
                    ->orWhere('recipient_email', 'like', "%{$search}%")
                    ->orWhere('sender_email', 'like', "%{$search}%")
                    ->orWhere('source_class', 'like', "%{$search}%")
                    ->orWhere('message_id', 'like', "%{$search}%")
                    ->orWhere('error_message', 'like', "%{$search}%");
            });
        }

        $status = trim($this->scalarInput($request, 'status', ''));
        if ($status !== '') {
            $query->where('status', $status);
        }

        $emailType = trim($this->scalarInput($request, 'email_type', ''));
        if ($emailType !== '') {
            $query->where('email_type', $emailType);
        }

        $sourceType = trim($this->scalarInput($request, 'source_type', ''));
        if ($sourceType !== '') {
            $query->where('source_type', $sourceType);
        }

        $gymId = $request->input('gym_id');
        if (is_numeric($gymId)) {
            $query->where('gym_id', (int) $gymId);
        }

        $recipientEmail = trim($this->scalarInput($request, 'recipient_email', ''));
        if ($recipientEmail !== '') {
            $query->where('recipient_email', 'like', '%'.strtolower($recipientEmail).'%');
        }

        $senderEmail = trim($this->scalarInput($request, 'sender_email', ''));
        if ($senderEmail !== '') {
            $query->where('sender_email', 'like', '%'.strtolower($senderEmail).'%');
        }

        $dateFrom = trim($this->scalarInput($request, 'date_from', ''));
        if ($dateFrom !== '') {
            try {
                $query->where('created_at', '>=', Carbon::parse($dateFrom)->startOfDay());
            } catch (\Throwable) {
                // Ignore invalid date input.
            }
        }

        $dateTo = trim($this->scalarInput($request, 'date_to', ''));
        if ($dateTo !== '') {
            try {
                $query->where('created_at', '<=', Carbon::parse($dateTo)->endOfDay());
            } catch (\Throwable) {
                // Ignore invalid date input.
            }
        }
    }
}
