<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Concerns\ResolvesReachEditorContent;
use App\Http\Controllers\Controller;
use App\Jobs\SendReachEmailCampaignRecipientJob;
use App\Mail\ReachCampaignMail;
use App\Models\EmailLog;
use App\Models\ReachAutomation;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use App\Models\ReachEmailTemplate;
use App\Services\AdminReachAudienceResolver;
use App\Services\ReachEmailPersonalization;
use App\Services\ReachEmailTemplateLibrary;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * AdminReachCampaignController
 *
 * Manages email campaigns for admin Reach (software admin -> gym owners).
 * Campaigns created here have gym_id = NULL (platform-level).
 */
class AdminReachCampaignController extends Controller
{
    use ReadsScalarQueryInput;
    use ResolvesReachEditorContent;

    private const PER_PAGE = 25;

    private const CAMPAIGN_STATUSES = ['draft', 'queued', 'sent'];

    public function index(Request $request, AdminReachAudienceResolver $audiences): View
    {
        $this->authorize('viewAny', ReachEmailCampaign::class);

        return view('admin.reach.campaigns.index', [
            'reachCampaignsPayload' => $this->pagePayload($request, $audiences),
        ]);
    }

    public function data(Request $request, AdminReachAudienceResolver $audiences): JsonResponse
    {
        $this->authorize('viewAny', ReachEmailCampaign::class);

        return response()->json($this->pagePayload($request, $audiences));
    }

    public function destroy(Request $request, string $uuid): RedirectResponse|JsonResponse
    {
        $campaign = ReachEmailCampaign::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->authorize('delete', $campaign);

        if ($campaign->status !== 'draft') {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Only draft campaigns can be deleted.'], 422);
            }

            return back()->withErrors(['campaign' => 'Only draft campaigns can be deleted.']);
        }

        $campaign->delete();

        if ($request->expectsJson()) {
            return response()->json(['message' => 'Campaign deleted.']);
        }

        return redirect()
            ->route('admin.reach.campaigns.index')
            ->with('success', 'Campaign deleted.');
    }

    public function create(Request $request): View
    {
        $this->authorize('create', ReachEmailCampaign::class);

        $templateUuid = $request->query('template');

        $templates = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id') // Platform-level templates only
            ->orderBy('name')
            ->get(['uuid', 'name']);

        $selectedTemplate = null;
        if (is_string($templateUuid) && $templateUuid !== '') {
            $selectedTemplate = ReachEmailTemplate::query()
                ->withoutGlobalScope('gym')
                ->whereNull('gym_id')
                ->where('uuid', $templateUuid)
                ->first();
        }

        $initialDesign = $selectedTemplate
            ? $this->designFromState($selectedTemplate->editor_state_json)
                ?? $this->importDesign((string) $selectedTemplate->html)
            : $this->importDesign(self::starterEmailHtml());

        return view('admin.reach.campaigns.create', [
            'campaign' => new ReachEmailCampaign([
                'name' => 'New campaign',
                'segment_key' => 'all_gym_owners',
                'subject' => 'Your subject line',
                'replies_enabled' => true,
                'is_marketing' => false,
            ]),
            'audiences' => AdminReachAudienceResolver::audienceOptions(),
            'templates' => $templates,
            'selectedTemplateUuid' => $selectedTemplate?->uuid,
            'editorProps' => $this->editorProps($initialDesign, new ReachEmailCampaign([
                'name' => 'New campaign',
                'subject' => 'Your subject line',
            ])),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', ReachEmailCampaign::class);

        $audienceKeys = array_keys(AdminReachAudienceResolver::audienceOptions());

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:200'],
            'segment_key' => ['required', 'string', Rule::in($audienceKeys)],
            'subject' => ['required', 'string', 'max:255'],
            'editor_state_json' => ['nullable', 'string'],
            'html' => ['nullable', 'string'],
            'replies_enabled' => ['nullable'],
            'is_marketing' => ['nullable'],
        ]);

        [$editorState, $html] = $this->resolveEditorContent($validated);

        $campaign = ReachEmailCampaign::create([
            'gym_id' => null, // Platform-level campaign
            'name' => $validated['name'] ?? null,
            'segment_key' => $validated['segment_key'],
            'subject' => $validated['subject'],
            'editor_state_json' => $editorState,
            'html' => $html,
            'replies_enabled' => $request->boolean('replies_enabled'),
            'is_marketing' => $request->boolean('is_marketing'),
            'status' => 'draft',
            'created_by_user_id' => $request->user()?->id,
        ]);

        return redirect()
            ->route('admin.reach.campaigns.edit', $campaign->uuid)
            ->with('success', 'Campaign draft created.');
    }

    public function edit(Request $request, string $uuid): View
    {
        $campaign = ReachEmailCampaign::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->authorize('update', $campaign);

        $recipientStats = ReachEmailCampaignRecipient::query()
            ->withoutGlobalScope('gym')
            ->where('reach_email_campaign_id', $campaign->id)
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->all();

        $recentRecipients = ReachEmailCampaignRecipient::query()
            ->withoutGlobalScope('gym')
            ->where('reach_email_campaign_id', $campaign->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $initialDesign = $this->designFromState($campaign->editor_state_json)
            ?? $this->importDesign((string) $campaign->html)
            ?? $this->importDesign(self::starterEmailHtml());

        return view('admin.reach.campaigns.edit', [
            'campaign' => $campaign,
            'audiences' => AdminReachAudienceResolver::audienceOptions(),
            'recipientStats' => $recipientStats,
            'recentRecipients' => $recentRecipients,
            'editorProps' => $this->editorProps($initialDesign, $campaign),
        ]);
    }

    public function update(Request $request, string $uuid, AdminReachAudienceResolver $audiences): RedirectResponse
    {
        $campaign = ReachEmailCampaign::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->authorize('update', $campaign);

        $audienceKeys = array_keys(AdminReachAudienceResolver::audienceOptions());

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:200'],
            'segment_key' => ['required', 'string', Rule::in($audienceKeys)],
            'subject' => ['required', 'string', 'max:255'],
            'editor_state_json' => ['nullable', 'string'],
            'html' => ['nullable', 'string'],
            'replies_enabled' => ['nullable'],
            'is_marketing' => ['nullable'],
        ]);

        [$editorState, $html] = $this->resolveEditorContent($validated);

        $campaign->update([
            'name' => $validated['name'] ?? null,
            'segment_key' => $validated['segment_key'],
            'subject' => $validated['subject'],
            'editor_state_json' => $editorState,
            'html' => $html,
            'replies_enabled' => $request->boolean('replies_enabled'),
            'is_marketing' => $request->boolean('is_marketing'),
        ]);

        // "Queue send" on the edit page submits this form, so the campaign
        // goes out as it is on screen and not as it was last saved.
        if ($request->boolean('save_and_queue')) {
            return $this->queue($request, $uuid, $audiences);
        }

        return redirect()
            ->route('admin.reach.campaigns.edit', $campaign->uuid)
            ->with('success', 'Campaign saved.');
    }

    public function queue(Request $request, string $uuid, AdminReachAudienceResolver $audiences): RedirectResponse
    {
        $campaign = ReachEmailCampaign::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->authorize('update', $campaign);

        if ($campaign->status !== 'draft') {
            return back()->withErrors([
                'campaign' => 'Only draft campaigns can be queued for sending.',
            ]);
        }

        $subjectSource = trim((string) ($campaign->subject ?: $campaign->name));
        if ($subjectSource === '' || !is_string($campaign->html) || trim($campaign->html) === '') {
            return back()->withErrors([
                'campaign' => 'Campaign must have a subject and HTML content before it can be queued.',
            ]);
        }

        // The send fills the owner, gym and platform tags only. The preview
        // and test send fill sample values for more (such as {{feature_name}}),
        // so a tag like that looked fine and then reached every gym owner as
        // raw text. Stop here and say which tags to replace.
        $tokenNames = ReachEmailPersonalization::platformCampaignTokenNames();
        $unfilledTags = ReachEmailPersonalization::unfilledTags(
            $tokenNames,
            (string) $campaign->subject,
            (string) $campaign->html,
        );

        if ($unfilledTags !== []) {
            return back()->withErrors([
                'campaign' => $this->unfilledTagsMessage($unfilledTags, $tokenNames),
            ]);
        }

        $campaign->update([
            'status' => 'queued',
            'queued_at' => now(),
        ]);

        $dispatched = 0;

        // A campaign ticked "Marketing message" only goes to owners who said
        // yes to marketing email, the same rule as gym campaigns. The send job
        // checks again before each email goes out.
        $audiences->chunkGymOwners($campaign->segment_key, function ($users) use ($campaign, &$dispatched) {
            foreach ($users as $user) {
                $email = is_string($user->email) ? trim($user->email) : '';
                if ($email === '') {
                    continue;
                }

                $recipient = ReachEmailCampaignRecipient::withoutGlobalScope('gym')->firstOrCreate(
                    [
                        'gym_id' => null, // Platform-level
                        'reach_email_campaign_id' => $campaign->id,
                        'user_id' => $user->id,
                    ],
                    [
                        'email' => $email,
                        'status' => 'pending',
                    ]
                );

                // Keep email in sync
                if ($recipient->email !== $email) {
                    $recipient->update(['email' => $email]);
                }

                if ($recipient->status === 'pending') {
                    // Note: SendReachEmailCampaignRecipientJob expects gym_id as first param
                    // For admin reach, we pass null
                    SendReachEmailCampaignRecipientJob::dispatch(null, $recipient->id);
                    $dispatched++;
                }
            }
        }, marketing: (bool) $campaign->is_marketing);

        if ($dispatched === 0) {
            $campaign->update([
                'status' => 'draft',
                'queued_at' => null,
            ]);

            // Say why a marketing campaign found nobody, rather than leave
            // the admin guessing.
            return back()->withErrors([
                'campaign' => $campaign->is_marketing
                    ? 'No gym owners in this audience can get this email. A marketing message only goes to owners who said yes to marketing emails.'
                    : 'No recipients matched this segment (or all recipients were already sent).',
            ]);
        }

        return back()->with('success', "Campaign queued. Dispatched {$dispatched} email jobs.");
    }

    /**
     * Email-log statuses that count as an attempted send.
     */
    private const ACTIVE_SEND_STATUSES = [
        EmailLog::STATUS_SENT,
        EmailLog::STATUS_DELIVERED,
        EmailLog::STATUS_OPENED,
        EmailLog::STATUS_FAILED,
        EmailLog::STATUS_BOUNCED,
    ];

    /**
     * Build the full payload for the React campaigns page (index view + data endpoint).
     */
    private function pagePayload(Request $request, AdminReachAudienceResolver $audiences): array
    {
        $audienceOptions = AdminReachAudienceResolver::audienceOptions();

        $search = trim($this->scalarInput($request, 'search', ''));
        $status = trim($this->scalarInput($request, 'status', 'all'));
        $audience = trim($this->scalarInput($request, 'audience', 'all'));
        $type = trim($this->scalarInput($request, 'type', 'all'));
        $dateFrom = $this->scalarDateInput($request, 'date_from')?->startOfDay();
        $dateTo = $this->scalarDateInput($request, 'date_to')?->endOfDay();

        if (! in_array($status, self::CAMPAIGN_STATUSES, true)) {
            $status = 'all';
        }
        if (! array_key_exists($audience, $audienceOptions)) {
            $audience = 'all';
        }
        if (! in_array($type, ['announcement', 'promotional'], true)) {
            $type = 'all';
        }

        $insightsRange = (int) $request->integer('insights_range', 30);
        if (! in_array($insightsRange, [7, 30, 90], true)) {
            $insightsRange = 30;
        }

        $query = $this->platformCampaignQuery();

        if ($search !== '') {
            $query->where(function (Builder $inner) use ($search): void {
                $inner->where('name', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%");
            });
        }
        if ($status !== 'all') {
            $query->where('status', $status);
        }
        if ($audience !== 'all') {
            $query->where('segment_key', $audience);
        }
        if ($type !== 'all') {
            $query->where('is_marketing', $type === 'promotional');
        }
        if ($dateFrom) {
            $query->where('created_at', '>=', $dateFrom);
        }
        if ($dateTo) {
            $query->where('created_at', '<=', $dateTo);
        }

        $paginator = $query
            ->orderByDesc('created_at')
            ->paginate(self::PER_PAGE, ['*'], 'page', max(1, (int) $request->integer('page', 1)));

        $recipientCounts = ReachEmailCampaignRecipient::query()
            ->withoutGlobalScope('gym')
            ->whereIn('reach_email_campaign_id', $paginator->getCollection()->pluck('id'))
            ->selectRaw('reach_email_campaign_id, status, COUNT(*) as total')
            ->groupBy('reach_email_campaign_id', 'status')
            ->get()
            ->groupBy('reach_email_campaign_id')
            ->map(fn ($rows) => $rows->pluck('total', 'status')->map(fn ($count) => (int) $count)->all());

        $audienceSizes = [];
        $rows = $paginator->getCollection()
            ->map(function (ReachEmailCampaign $campaign) use ($recipientCounts, $audienceOptions, $audiences, &$audienceSizes): array {
                $counts = $recipientCounts->get($campaign->id, []);

                // Drafts have no recipient rows yet — show the live segment size instead.
                $estimated = null;
                // A marketing draft counts only the owners it would really go to.
                if (array_sum($counts) === 0) {
                    $segment = (string) $campaign->segment_key;
                    $marketing = (bool) $campaign->is_marketing;
                    $sizeKey = $segment.($marketing ? '|marketing' : '');
                    if (! array_key_exists($sizeKey, $audienceSizes)) {
                        $audienceSizes[$sizeKey] = $audiences->countGymOwners($segment, $marketing);
                    }
                    $estimated = $audienceSizes[$sizeKey];
                }

                return $this->campaignRow($campaign, $counts, $estimated, $audienceOptions);
            })
            ->values()
            ->all();

        return [
            'title' => 'Platform Email Campaigns',
            'subtitle' => 'Create, send and manage platform-wide email campaigns for gyms and owners.',
            'campaigns' => $rows,
            'pagination' => [
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
                'lastPage' => $paginator->lastPage(),
                'from' => $paginator->firstItem() ?? 0,
                'to' => $paginator->lastItem() ?? 0,
            ],
            'stats' => $this->statsPayload(),
            'insights' => $this->insightsPayload($insightsRange),
            'popularTemplates' => $this->popularTemplatesPayload(),
            'filters' => [
                'search' => $search,
                'status' => $status,
                'audience' => $audience,
                'type' => $type,
                'dateFrom' => $dateFrom?->toDateString(),
                'dateTo' => $dateTo?->toDateString(),
                'insightsRange' => $insightsRange,
                'statusOptions' => [
                    ['id' => 'all', 'label' => 'All Status'],
                    ['id' => 'draft', 'label' => 'Draft'],
                    ['id' => 'queued', 'label' => 'Queued'],
                    ['id' => 'sent', 'label' => 'Sent'],
                ],
                'audienceOptions' => collect($audienceOptions)
                    ->map(fn (string $label, string $key): array => ['id' => $key, 'label' => $label])
                    ->values()
                    ->all(),
                'typeOptions' => [
                    ['id' => 'all', 'label' => 'All Types'],
                    ['id' => 'announcement', 'label' => 'Announcement'],
                    ['id' => 'promotional', 'label' => 'Promotional'],
                ],
            ],
            'routes' => [
                'index' => route('admin.reach.campaigns.index'),
                'data' => route('admin.reach.campaigns.data'),
                'create' => route('admin.reach.campaigns.create'),
                'templates' => route('admin.reach.templates.index'),
                'automations' => route('admin.reach.automations.index'),
                'emailSettings' => route('admin.settings.index', ['tab' => 'email']),
                'analytics' => route('admin.mail-history.index'),
            ],
            'csrfToken' => csrf_token(),
            'flash' => [
                'success' => session('success'),
                'errors' => collect(session('errors')?->getBag('default')?->getMessages() ?? [])
                    ->map(fn (array $messages): string => implode(' ', $messages))
                    ->values()
                    ->all(),
            ],
        ];
    }

    private function platformCampaignQuery(): Builder
    {
        return ReachEmailCampaign::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id');
    }

    /**
     * Recipient rows for platform campaigns (gym_id is NULL on platform sends).
     */
    private function platformRecipientQuery(): Builder
    {
        return ReachEmailCampaignRecipient::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id');
    }

    /**
     * @param  array<string, int>  $counts
     * @param  array<string, string>  $audienceOptions
     */
    private function campaignRow(
        ReachEmailCampaign $campaign,
        array $counts,
        ?int $estimatedAudience,
        array $audienceOptions
    ): array {
        $total = array_sum($counts);
        $sent = $counts['sent'] ?? 0;
        $failed = $counts['failed'] ?? 0;
        $pending = $counts['pending'] ?? 0;
        // Owners dropped at send time because they turned marketing email
        // off. Without this the sent, failed and pending figures did not add
        // up to the recipient total.
        $skipped = $counts['skipped'] ?? 0;
        // Delivered and failed rates are out of the emails we tried to send,
        // so owners left out for marketing do not look like failed deliveries.
        $attempted = $total - $skipped;

        $statusDate = match ($campaign->status) {
            'sent' => $campaign->sent_at,
            'queued' => $campaign->queued_at,
            default => null,
        };

        return [
            'id' => (int) $campaign->id,
            'uuid' => (string) $campaign->uuid,
            'name' => (string) ($campaign->name ?: 'Untitled campaign'),
            'subject' => (string) ($campaign->subject ?? ''),
            'audienceKey' => (string) $campaign->segment_key,
            'audienceLabel' => (string) ($audienceOptions[$campaign->segment_key] ?? $campaign->segment_key),
            'type' => $campaign->is_marketing ? 'promotional' : 'announcement',
            'status' => (string) ($campaign->status ?: 'draft'),
            'statusDate' => $statusDate?->toIso8601String(),
            'recipientsTotal' => $total,
            'estimatedAudience' => $estimatedAudience,
            'sentCount' => $sent,
            'failedCount' => $failed,
            'pendingCount' => $pending,
            'skippedCount' => $skipped,
            'deliveredPct' => $attempted > 0 ? round(($sent / $attempted) * 100, 1) : null,
            'failedPct' => $attempted > 0 ? round(($failed / $attempted) * 100, 1) : null,
            'updatedAt' => $campaign->updated_at?->toIso8601String(),
            'routes' => [
                'edit' => route('admin.reach.campaigns.edit', $campaign->uuid),
                'queue' => route('admin.reach.campaigns.queue', $campaign->uuid),
                'destroy' => route('admin.reach.campaigns.destroy', $campaign->uuid),
            ],
        ];
    }

    /**
     * All-time stat cards. Open rate comes from email_logs; when no campaign
     * email has an "opened" status (no tracking source), the card reports it
     * as not tracked instead of showing 0%.
     */
    private function statsPayload(): array
    {
        $now = now();
        $windowStart = $now->copy()->subDays(29)->startOfDay();
        $previousStart = $windowStart->copy()->subDays(30);
        $previousEnd = $windowStart->copy()->subSecond();

        [$openRate] = $this->openStatsBetween(null, null);
        [$openRateCurrent] = $this->openStatsBetween($windowStart, $now);
        [$openRatePrevious] = $this->openStatsBetween($previousStart, $previousEnd);

        [$deliveryRate] = $this->deliveryStatsBetween(null, null);
        [$deliveryRateCurrent] = $this->deliveryStatsBetween($windowStart, $now);
        [$deliveryRatePrevious] = $this->deliveryStatsBetween($previousStart, $previousEnd);

        return [
            'totalCampaigns' => $this->platformCampaignQuery()->count(),
            'emailsSent' => $this->platformRecipientQuery()->where('status', 'sent')->count(),
            'openRate' => $openRate,
            'openRateTrend' => $this->ratePointTrend($openRateCurrent, $openRatePrevious),
            'hasOpenTracking' => $openRate !== null && $openRate > 0,
            'deliveryRate' => $deliveryRate,
            'deliveryRateTrend' => $this->ratePointTrend($deliveryRateCurrent, $deliveryRatePrevious),
        ];
    }

    private function insightsPayload(int $rangeDays): array
    {
        $now = now();
        $start = $now->copy()->subDays($rangeDays - 1)->startOfDay();
        $previousStart = $start->copy()->subDays($rangeDays);
        $previousEnd = $start->copy()->subSecond();

        $emailsSent = $this->platformRecipientQuery()
            ->where('status', 'sent')
            ->whereBetween('sent_at', [$start, $now])
            ->count();
        $previousEmailsSent = $this->platformRecipientQuery()
            ->where('status', 'sent')
            ->whereBetween('sent_at', [$previousStart, $previousEnd])
            ->count();

        [$openRate] = $this->openStatsBetween($start, $now);
        [$previousOpenRate] = $this->openStatsBetween($previousStart, $previousEnd);

        [$deliveryRate, $failedRate] = $this->deliveryStatsBetween($start, $now);
        [$previousDeliveryRate, $previousFailedRate] = $this->deliveryStatsBetween($previousStart, $previousEnd);

        return [
            'rangeDays' => $rangeDays,
            'emailsSent' => $emailsSent,
            'emailsSentTrend' => $this->countChangeTrend($emailsSent, $previousEmailsSent),
            'openRate' => $openRate,
            'openRateTrend' => $this->ratePointTrend($openRate, $previousOpenRate),
            'deliveryRate' => $deliveryRate,
            'deliveryRateTrend' => $this->ratePointTrend($deliveryRate, $previousDeliveryRate),
            'failedRate' => $failedRate,
            'failedRateTrend' => $this->ratePointTrend($failedRate, $previousFailedRate),
        ];
    }

    /**
     * Platform templates ranked by how many automations currently use them.
     */
    private function popularTemplatesPayload(): array
    {
        $usage = ReachAutomation::query()
            ->whereNotNull('email_template_id')
            ->selectRaw('email_template_id, COUNT(*) as total')
            ->groupBy('email_template_id')
            ->pluck('total', 'email_template_id');

        return ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->orderByDesc('updated_at')
            ->get(['id', 'uuid', 'name', 'updated_at'])
            ->map(fn (ReachEmailTemplate $template): array => [
                'uuid' => (string) $template->uuid,
                'name' => (string) $template->name,
                'automationCount' => (int) ($usage[$template->id] ?? 0),
                'editUrl' => route('admin.reach.templates.edit', $template),
            ])
            ->sortByDesc('automationCount')
            ->take(3)
            ->values()
            ->all();
    }

    /**
     * Emails logged for platform campaign sends. Filters by the campaign
     * mailable class and restricts to addresses that received a platform
     * campaign, so gym-level Reach campaigns are excluded.
     */
    private function campaignEmailLogQuery(): Builder
    {
        return EmailLog::query()
            ->where('source_class', ReachCampaignMail::class)
            // Platform campaigns are sent from this node. Rows relayed for a
            // gym on a client node are that gym's own campaigns, even when
            // they reach an owner who is also on a platform list.
            ->where(fn (Builder $query) => $query
                ->whereNull('source_type')
                ->orWhere('source_type', '!=', EmailLog::SOURCE_RELAY))
            ->whereIn('recipient_email', $this->platformRecipientQuery()->select('email'));
    }

    /**
     * Say what to do about each tag the send would leave as raw text. A tag
     * the send knows but written with spaces, such as {{ owner_first_name }},
     * only needs the spaces taken out; any other tag needs real text.
     *
     * @param  list<string>  $unfilledTags  as written in the email
     * @param  list<string>  $tokenNames
     */
    private function unfilledTagsMessage(array $unfilledTags, array $tokenNames): string
    {
        $unknown = [];
        $spaced = [];

        foreach ($unfilledTags as $tag) {
            $name = trim($tag, "{}[] \t\r\n");

            if (in_array($name, $tokenNames, true)) {
                $spaced[$tag] = '{{'.$name.'}}';
            } else {
                $unknown[] = $tag;
            }
        }

        $sentences = [];

        if ($unknown !== []) {
            $sentences[] = 'This email still has '.implode(', ', $unknown)
                .', which cannot be filled in for each gym owner. Type the real text in '
                .(count($unknown) === 1 ? 'its' : 'their').' place.';
        }

        foreach ($spaced as $written => $exact) {
            $sentences[] = 'Write '.$written.' as '.$exact.', with no spaces inside the brackets.';
        }

        $sentences[] = 'Then queue the campaign again.';

        return implode(' ', $sentences);
    }

    /**
     * @return array{0: float|null, 1: int, 2: int}  [openRate, sends, opened]
     */
    private function openStatsBetween(?Carbon $start, ?Carbon $end): array
    {
        $base = $this->campaignEmailLogQuery();

        if ($start && $end) {
            $base->where(function (Builder $query) use ($start, $end): void {
                $query->whereBetween('sent_at', [$start, $end])
                    ->orWhere(fn (Builder $fallback) => $fallback
                        ->whereNull('sent_at')
                        ->whereBetween('created_at', [$start, $end]));
            });
        }

        $sends = (clone $base)->whereIn('status', self::ACTIVE_SEND_STATUSES)->count();
        $opened = (clone $base)->where('status', EmailLog::STATUS_OPENED)->count();

        return [
            $sends > 0 ? round(($opened / $sends) * 100, 1) : null,
            (int) $sends,
            (int) $opened,
        ];
    }

    /**
     * Delivery/failure rates from recipient outcomes, windowed on when the
     * recipients were queued.
     *
     * @return array{0: float|null, 1: float|null}  [deliveredRate, failedRate]
     */
    private function deliveryStatsBetween(?Carbon $start, ?Carbon $end): array
    {
        $base = $this->platformRecipientQuery();

        if ($start && $end) {
            $base->whereBetween('created_at', [$start, $end]);
        }

        $counts = $base
            ->selectRaw('status, COUNT(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $sent = (int) ($counts['sent'] ?? 0);
        $failed = (int) ($counts['failed'] ?? 0);
        $attempted = $sent + $failed;

        if ($attempted === 0) {
            return [null, null];
        }

        return [
            round(($sent / $attempted) * 100, 1),
            round(($failed / $attempted) * 100, 1),
        ];
    }

    /**
     * Percentage-point change between two rates.
     */
    private function ratePointTrend(?float $current, ?float $previous): array
    {
        if ($current === null || $previous === null) {
            return ['value' => null, 'direction' => 'flat', 'label' => 'No comparison data'];
        }

        $difference = round($current - $previous, 1);

        return [
            'value' => $difference,
            'direction' => $difference > 0 ? 'up' : ($difference < 0 ? 'down' : 'flat'),
            'label' => ($difference > 0 ? '+' : '') . $difference . ' pts vs previous period',
        ];
    }

    /**
     * Percentage change between two counts.
     */
    private function countChangeTrend(int $current, int $previous): array
    {
        if ($previous === 0) {
            return [
                'value' => $current === 0 ? 0.0 : null,
                'direction' => $current === 0 ? 'flat' : 'up',
                'label' => $current === 0 ? 'No sends either period' : 'No sends in previous period',
            ];
        }

        $difference = round((($current - $previous) / $previous) * 100, 1);

        return [
            'value' => $difference,
            'direction' => $difference > 0 ? 'up' : ($difference < 0 ? 'down' : 'flat'),
            'label' => ($difference > 0 ? '+' : '') . $difference . '% vs previous period',
        ];
    }

    private static function starterEmailHtml(): string
    {
        return ReachEmailTemplateLibrary::starterEmailHtml();
    }

    /**
     * Island props for the self-hosted editor in embedded (host-form) mode.
     */
    private function editorProps(?array $initialDesign, ReachEmailCampaign $campaign): array
    {
        return [
            'apiBase' => url('admin/reach/editor'),
            'mode' => 'embedded',
            'template' => [
                'uuid' => null,
                'name' => (string) ($campaign->name ?? ''),
                'subject' => (string) ($campaign->subject ?? ''),
            ],
            'backUrl' => route('admin.reach.campaigns.index'),
            'logoUrl' => '/images/logo-black.png',
            'initialDesign' => $initialDesign,
        ];
    }




}
