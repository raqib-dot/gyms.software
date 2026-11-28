<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\EmailLog;
use App\Models\ReachAutomation;
use App\Models\ReachAutomationLog;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailTemplate;
use App\Models\ReachSmsTemplate;
use App\Models\SmsMessage;
use App\Services\ReachAutomationDefaults;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class AdminReachAutomationController extends Controller
{
    use ReadsScalarQueryInput;

    private const ACTIVE_SEND_STATUSES = [
        EmailLog::STATUS_SENT,
        EmailLog::STATUS_DELIVERED,
        EmailLog::STATUS_OPENED,
        EmailLog::STATUS_FAILED,
        EmailLog::STATUS_BOUNCED,
    ];

    public function __construct(private readonly ReachAutomationDefaults $defaults)
    {
    }

    public function index(Request $request): View
    {
        $this->authorizeReach();

        return view('admin.reach.automations.index', [
            'reachAutomationsPayload' => $this->indexPayload($request),
        ]);
    }

    public function data(Request $request): JsonResponse
    {
        $this->authorizeReach();

        return response()->json($this->dataPayload($request));
    }

    public function create(Request $request): View
    {
        $this->authorizeReach();
        $this->defaults->ensureSystemAutomations($request->user()?->id);

        return view('admin.reach.automations.form', [
            'reachAutomationsPayload' => $this->formPayload($request, null, 'create'),
        ]);
    }

    public function store(Request $request): JsonResponse|RedirectResponse
    {
        $this->authorizeReach();

        if ($request->has('automations') && ! $request->has('name')) {
            return $this->storeLegacySettings($request);
        }

        $validated = $this->validatedAutomation($request);

        $automation = ReachAutomation::query()->create($this->automationAttributes($validated, [
            'is_system' => false,
            'is_wired' => false,
            'created_by_user_id' => $request->user()?->id,
            'updated_by_user_id' => $request->user()?->id,
        ]));

        return $this->automationResponse($automation->fresh(['emailTemplate', 'smsTemplate']), 201);
    }

    public function edit(Request $request, ReachAutomation $automation): View
    {
        $this->authorizeReach();
        $this->defaults->ensureSystemAutomations($request->user()?->id);

        return view('admin.reach.automations.form', [
            'reachAutomationsPayload' => $this->formPayload($request, $automation->fresh(['emailTemplate', 'smsTemplate']), 'edit'),
        ]);
    }

    public function update(Request $request, ReachAutomation $automation): JsonResponse|RedirectResponse
    {
        $this->authorizeReach();

        $validated = $this->validatedAutomation($request, $automation);

        if ($automation->is_system && $validated['key'] !== $automation->key) {
            throw ValidationException::withMessages([
                'key' => 'System automation keys cannot be changed.',
            ]);
        }

        $automation->fill($this->automationAttributes($validated, [
            'is_system' => (bool) $automation->is_system,
            'is_wired' => (bool) $automation->is_wired,
            'updated_by_user_id' => $request->user()?->id,
        ]));
        $automation->save();
        $this->defaults->syncLegacySetting($automation);

        return $this->automationResponse($automation->fresh(['emailTemplate', 'smsTemplate']));
    }

    public function toggle(Request $request, ReachAutomation $automation): JsonResponse
    {
        $this->authorizeReach();

        $validated = $request->validate([
            'enabled' => ['required', 'boolean'],
        ]);

        $enabled = (bool) $validated['enabled'];
        $status = $enabled ? ReachAutomation::STATUS_ACTIVE : ReachAutomation::STATUS_PAUSED;

        if ($enabled) {
            $this->assertAutomationHasRequiredTemplates($automation->channel, [
                'email_template_id' => $automation->email_template_id,
                'sms_template_id' => $automation->sms_template_id,
                'status' => $status,
            ]);
        }

        $automation->update([
            'enabled' => $enabled,
            'status' => $status,
            'updated_by_user_id' => $request->user()?->id,
        ]);

        $this->defaults->syncLegacySetting($automation);

        return $this->automationResponse($automation->fresh(['emailTemplate', 'smsTemplate']));
    }

    public function updateTemplate(Request $request, ReachAutomation $automation): JsonResponse
    {
        $this->authorizeReach();

        $validated = $request->validate([
            'email_template_id' => [
                'nullable',
                'integer',
                Rule::exists('reach_email_templates', 'id')->where(fn ($query) => $query
                    ->whereNull('gym_id')
                    ->whereNull('deleted_at')),
            ],
            'sms_template_id' => [
                'nullable',
                'integer',
                Rule::exists('reach_sms_templates', 'id')->where(fn ($query) => $query->whereNull('deleted_at')),
            ],
        ]);

        $attributes = [];
        if ($request->has('email_template_id')) {
            $attributes['email_template_id'] = $validated['email_template_id'] ?? null;
        }
        if ($request->has('sms_template_id')) {
            $attributes['sms_template_id'] = $validated['sms_template_id'] ?? null;
        }

        $candidate = array_merge($automation->only(['email_template_id', 'sms_template_id', 'status']), $attributes);
        $this->assertAutomationHasRequiredTemplates($automation->channel, $candidate);

        $attributes['updated_by_user_id'] = $request->user()?->id;
        $automation->update($attributes);
        $this->defaults->syncLegacySetting($automation);

        return $this->automationResponse($automation->fresh(['emailTemplate', 'smsTemplate']));
    }

    public function duplicate(Request $request, ReachAutomation $automation): JsonResponse
    {
        $this->authorizeReach();

        $copy = $automation->replicate([
            'key',
            'enabled',
            'status',
            'is_system',
            'created_by_user_id',
            'updated_by_user_id',
            'created_at',
            'updated_at',
            'deleted_at',
        ]);

        $copy->name = $this->copyName($automation->name);
        $copy->key = $this->copyKey($automation->key);
        $copy->enabled = false;
        $copy->status = ReachAutomation::STATUS_DRAFT;
        $copy->is_system = false;
        $copy->is_wired = false;
        $copy->created_by_user_id = $request->user()?->id;
        $copy->updated_by_user_id = $request->user()?->id;
        $copy->save();

        return $this->automationResponse($copy->fresh(['emailTemplate', 'smsTemplate']), 201);
    }

    public function analytics(Request $request, ReachAutomation $automation): JsonResponse
    {
        $this->authorizeReach();

        $rows = $this->analyticsRows($automation);
        $sendRows = $rows->filter(fn (array $row): bool => ! in_array($row['status'], ['queued', 'pending'], true));
        $sends = $sendRows->count();
        $delivered = $sendRows->filter(fn (array $row): bool => in_array($row['status'], ['sent', 'delivered', 'opened'], true))->count();
        $opened = $sendRows->where('status', 'opened')->count();
        $failed = $sendRows->filter(fn (array $row): bool => in_array($row['status'], ['failed', 'bounced'], true))->count();
        $bounced = $sendRows->where('status', 'bounced')->count();
        $lastTriggeredAt = $rows->max('sort_time');

        return response()->json([
            'automation' => $this->automationPayload($automation->fresh(['emailTemplate', 'smsTemplate'])),
            'summary' => [
                'sends' => $sends,
                'delivered' => $delivered,
                'opened' => $opened,
                'failed' => $failed,
                'bounced' => $bounced,
                'failureRate' => $sends > 0 ? round(($failed / $sends) * 100, 1) : 0.0,
                'bounceRate' => $sends > 0 ? round(($bounced / $sends) * 100, 1) : 0.0,
                'lastTriggeredAt' => $lastTriggeredAt,
            ],
            'recentRecipients' => $rows
                ->take(10)
                ->map(fn (array $row): array => [
                    'recipient' => $row['recipient'],
                    'gym' => $row['gym'],
                    'channel' => $row['channel'],
                    'status' => $row['status'],
                    'provider_message_id' => $row['provider_message_id'],
                    'when' => $row['occurred_at'],
                ])
                ->values()
                ->all(),
            'latestErrors' => $rows
                ->filter(fn (array $row): bool => in_array($row['status'], ['failed', 'bounced'], true))
                ->take(5)
                ->map(fn (array $row): array => [
                    'recipient' => $row['recipient'],
                    'failure_reason' => $row['failure_reason'],
                    'provider_message_id' => $row['provider_message_id'],
                    'when' => $row['occurred_at'],
                ])
                ->values()
                ->all(),
            'empty' => $sends === 0,
        ]);
    }

    public function activity(Request $request): View
    {
        $this->authorizeReach();
        $this->defaults->ensureSystemAutomations($request->user()?->id);

        return view('admin.reach.automations.activity', [
            'reachAutomationsPayload' => $this->activityPayload($request),
        ]);
    }

    public function activityData(Request $request): JsonResponse
    {
        $this->authorizeReach();
        $this->defaults->ensureSystemAutomations($request->user()?->id);

        $rows = $this->activityRows($request);
        $perPage = max(1, min(50, (int) $request->integer('per_page', 15)));
        $page = max(1, (int) $request->integer('page', 1));
        $total = $rows->count();

        return response()->json([
            'data' => $rows->forPage($page, $perPage)->values()->all(),
            'meta' => [
                'page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
            'filters' => $this->filtersPayload(),
        ]);
    }

    public function destroy(Request $request, ReachAutomation $automation): JsonResponse
    {
        $this->authorizeReach();

        if ($automation->is_system) {
            abort(403, 'System automations cannot be deleted.');
        }

        $automation->delete();

        return response()->json([
            'message' => 'Automation deleted.',
        ]);
    }

    private function authorizeReach(): void
    {
        $this->authorize('viewAny', ReachEmailCampaign::class);
    }

    private function indexPayload(Request $request): array
    {
        return array_merge($this->dataPayload($request), [
            'mode' => 'index',
            'view' => 'index',
        ]);
    }

    private function dataPayload(Request $request): array
    {
        $this->defaults->ensureSystemAutomations($request->user()?->id);

        $automations = $this->automationQuery()->get();

        return [
            'scope' => 'admin',
            'mode' => 'index',
            'view' => 'index',
            'title' => 'Email Automations',
            'subtitle' => 'Create and manage automated email & SMS workflows that engage your members.',
            'metrics' => $this->metricsPayload($request, $automations),
            'performanceSeries' => $this->performanceSeriesPayload($request, $automations),
            'statusBreakdown' => $this->statusBreakdownPayload($automations),
            'filters' => $this->filtersPayload($automations),
            'templates' => $this->templatesPayload(),
            'automations' => $automations->map(fn (ReachAutomation $automation): array => $this->automationPayload($automation))->values()->all(),
            'workflows' => $automations->map(fn (ReachAutomation $automation): array => $this->automationPayload($automation))->values()->all(),
            'recentActivity' => $this->activityRows($request, 4)->values()->all(),
            'tabs' => $this->tabsPayload($automations),
            'pagination' => [
                'page' => 1,
                'perPage' => 8,
            ],
            'routes' => $this->routesPayload(),
            'csrfToken' => csrf_token(),
            'flash' => [
                'success' => session('success'),
                'errors' => collect(session('errors')?->getBag('default')?->getMessages() ?? [])
                    ->map(fn (array $messages): string => implode(' ', $messages))
                    ->all(),
            ],
            'labels' => [
                'primaryAction' => 'New Automation',
                'templatesAction' => 'Templates',
                'campaignsAction' => 'Campaigns',
                'saveAction' => 'Save Changes',
            ],
        ];
    }

    private function formPayload(Request $request, ?ReachAutomation $automation, string $mode): array
    {
        $templates = $this->templatesPayload();

        return [
            'scope' => 'admin',
            'mode' => $mode,
            'view' => 'form',
            'title' => $mode === 'edit' ? 'Edit Automation' : 'New Automation',
            'subtitle' => 'Configure workflow settings, templates, schedule, and audience rules.',
            'automation' => $automation
                ? $this->automationPayload($automation)
                : $this->blankAutomationPayload(),
            'templates' => $templates,
            'filters' => $this->filtersPayload(),
            'routes' => $this->routesPayload(),
            'csrfToken' => csrf_token(),
            'labels' => [
                'primaryAction' => $mode === 'edit' ? 'Save Automation' : 'Create Automation',
            ],
        ];
    }

    private function activityPayload(Request $request): array
    {
        return [
            'scope' => 'admin',
            'mode' => 'activity',
            'view' => 'activity',
            'title' => 'Automation Activity',
            'subtitle' => 'Search and filter automation email and SMS execution logs.',
            'activity' => $this->activityRows($request, 15)->values()->all(),
            'filters' => $this->filtersPayload(),
            'routes' => $this->routesPayload(),
            'csrfToken' => csrf_token(),
        ];
    }

    private function automationQuery(): Builder
    {
        return ReachAutomation::query()
            ->with(['emailTemplate', 'smsTemplate', 'updater', 'creator'])
            ->orderByDesc('is_system')
            ->orderBy('name');
    }

    /**
     * @param  Collection<int, ReachAutomation>|null  $automations
     */
    private function filtersPayload(?Collection $automations = null): array
    {
        $automations ??= $this->automationQuery()->get();

        return [
            'availableChannels' => [
                ['id' => 'all', 'label' => 'All channels'],
                ['id' => ReachAutomation::CHANNEL_EMAIL, 'label' => 'Email'],
                ['id' => ReachAutomation::CHANNEL_SMS, 'label' => 'SMS'],
                ['id' => ReachAutomation::CHANNEL_BOTH, 'label' => 'Email + SMS'],
            ],
            'availableStatuses' => [
                ['id' => 'all', 'label' => 'All statuses'],
                ['id' => ReachAutomation::STATUS_ACTIVE, 'label' => 'Active'],
                ['id' => ReachAutomation::STATUS_PAUSED, 'label' => 'Paused'],
                ['id' => ReachAutomation::STATUS_DRAFT, 'label' => 'Draft'],
                ['id' => 'not_wired', 'label' => 'Not wired yet'],
            ],
            'availableTriggers' => $automations
                ->pluck('trigger_event')
                ->filter()
                ->unique()
                ->sort()
                ->map(fn (string $trigger): array => [
                    'id' => $trigger,
                    'label' => $this->labelFromKey($trigger),
                ])
                ->values()
                ->all(),
        ];
    }

    private function templatesPayload(): array
    {
        return [
            'email' => ReachEmailTemplate::query()
                ->withoutGlobalScope('gym')
                ->whereNull('gym_id')
                ->orderBy('id')
                ->get(['id', 'uuid', 'name', 'subject'])
                ->map(fn (ReachEmailTemplate $template): array => [
                    'id' => (int) $template->id,
                    'uuid' => (string) $template->uuid,
                    'name' => (string) $template->name,
                    'subject' => (string) ($template->subject ?? ''),
                    'editUrl' => route('admin.reach.templates.edit', $template),
                ])
                ->values()
                ->all(),
            'sms' => ReachSmsTemplate::query()
                ->orderBy('id')
                ->get(['id', 'uuid', 'name', 'body'])
                ->map(fn (ReachSmsTemplate $template): array => [
                    'id' => (int) $template->id,
                    'uuid' => (string) $template->uuid,
                    'name' => (string) $template->name,
                    'preview' => str($template->body ?? '')->squish()->limit(90)->toString(),
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * @param  Collection<int, ReachAutomation>  $automations
     */
    private function tabsPayload(Collection $automations): array
    {
        return [
            ['id' => 'all', 'label' => 'All Automations', 'count' => $automations->count()],
            ['id' => 'email', 'label' => 'Email', 'count' => $automations->filter(fn (ReachAutomation $automation): bool => in_array('email', $automation->channelList(), true))->count()],
            ['id' => 'sms', 'label' => 'SMS', 'count' => $automations->filter(fn (ReachAutomation $automation): bool => in_array('sms', $automation->channelList(), true))->count()],
            ['id' => 'active', 'label' => 'Active', 'count' => $automations->where('status', ReachAutomation::STATUS_ACTIVE)->count()],
            ['id' => 'paused', 'label' => 'Paused', 'count' => $automations->where('status', ReachAutomation::STATUS_PAUSED)->count()],
            ['id' => 'draft', 'label' => 'Draft', 'count' => $automations->where('status', ReachAutomation::STATUS_DRAFT)->count()],
        ];
    }

    private function routesPayload(): array
    {
        return [
            'index' => route('admin.reach.automations.index'),
            'data' => route('admin.reach.automations.data'),
            'store' => route('admin.reach.automations.store'),
            'create' => route('admin.reach.automations.create'),
            'activity' => route('admin.reach.automations.activity'),
            'activityData' => route('admin.reach.automations.activity.data'),
            'templates' => route('admin.reach.templates.index'),
            'campaigns' => route('admin.reach.campaigns.index'),
        ];
    }

    private function automationPayload(ReachAutomation $automation): array
    {
        $emailTemplate = $automation->emailTemplate;
        $smsTemplate = $automation->smsTemplate;
        $performance = $this->performanceForAutomation($automation);

        return [
            'id' => (int) $automation->id,
            'name' => (string) $automation->name,
            'title' => (string) $automation->name,
            'key' => (string) $automation->key,
            'description' => (string) ($automation->description ?? ''),
            'channel' => (string) $automation->channel,
            'channels' => $automation->channelList(),
            'enabled' => (bool) $automation->enabled,
            'is_system' => (bool) $automation->is_system,
            'is_wired' => (bool) $automation->is_wired,
            'wired' => (bool) $automation->is_wired,
            'status' => (string) $automation->status,
            'statusLabel' => $this->statusLabel($automation),
            'trigger_event' => (string) $automation->trigger_event,
            'trigger' => $this->labelFromKey((string) $automation->trigger_event),
            'email_template_id' => $automation->email_template_id ? (int) $automation->email_template_id : null,
            'sms_template_id' => $automation->sms_template_id ? (int) $automation->sms_template_id : null,
            'emailTemplate' => $emailTemplate ? [
                'id' => (int) $emailTemplate->id,
                'uuid' => (string) $emailTemplate->uuid,
                'name' => (string) $emailTemplate->name,
                'subject' => (string) ($emailTemplate->subject ?? ''),
                'editUrl' => route('admin.reach.templates.edit', $emailTemplate),
            ] : null,
            'smsTemplate' => $smsTemplate ? [
                'id' => (int) $smsTemplate->id,
                'uuid' => (string) $smsTemplate->uuid,
                'name' => (string) $smsTemplate->name,
                'preview' => str($smsTemplate->body ?? '')->squish()->limit(90)->toString(),
            ] : null,
            'selectedTemplateUuid' => (string) ($emailTemplate?->uuid ?? ''),
            'selectedTemplateName' => (string) ($emailTemplate?->name ?? 'No template selected'),
            'selectedTemplateSubject' => (string) ($emailTemplate?->subject ?? ''),
            'selectedTemplateEditUrl' => $emailTemplate ? route('admin.reach.templates.edit', $emailTemplate) : '',
            'delay_amount' => $automation->delay_amount ? (int) $automation->delay_amount : null,
            'delay_unit' => $automation->delay_unit,
            'audience_rules' => $automation->audience_rules ?? [],
            'performance' => $performance,
            'lastEditedAt' => $automation->updated_at?->toIso8601String(),
            'lastEditedLabel' => $automation->updated_at?->diffForHumans() ?? '',
            'lastEditedBy' => (string) ($automation->updater?->name ?? $automation->creator?->name ?? 'System'),
            'deleteDisabledReason' => $automation->is_system ? 'System automations are protected from deletion.' : null,
            'routes' => [
                'edit' => route('admin.reach.automations.edit', $automation),
                'update' => route('admin.reach.automations.update', $automation),
                'toggle' => route('admin.reach.automations.toggle', $automation),
                'template' => route('admin.reach.automations.template', $automation),
                'duplicate' => route('admin.reach.automations.duplicate', $automation),
                'analytics' => route('admin.reach.automations.analytics', $automation),
                'destroy' => route('admin.reach.automations.destroy', $automation),
                'logs' => route('admin.reach.automations.activity', ['automation' => $automation->key]),
            ],
        ];
    }

    private function blankAutomationPayload(): array
    {
        return [
            'id' => null,
            'name' => '',
            'key' => '',
            'description' => '',
            'channel' => ReachAutomation::CHANNEL_EMAIL,
            'channels' => [ReachAutomation::CHANNEL_EMAIL],
            'enabled' => true,
            'is_system' => false,
            'is_wired' => false,
            'status' => ReachAutomation::STATUS_DRAFT,
            'trigger_event' => '',
            'email_template_id' => null,
            'sms_template_id' => null,
            'delay_amount' => null,
            'delay_unit' => null,
            'audience_rules' => [],
            'routes' => [
                'store' => route('admin.reach.automations.store'),
                'cancel' => route('admin.reach.automations.index'),
            ],
        ];
    }

    /**
     * @param  Collection<int, ReachAutomation>  $automations
     */
    private function metricsPayload(Request $request, Collection $automations): array
    {
        [$start, $end, $previousStart, $previousEnd] = $this->metricWindows($request);
        $keys = $automations->pluck('key')->all();
        $currentEmail = $this->emailSendCount($keys, $start, $end);
        $previousEmail = $this->emailSendCount($keys, $previousStart, $previousEnd);
        $currentSms = $this->smsSendCount($keys, $start, $end);
        $previousSms = $this->smsSendCount($keys, $previousStart, $previousEnd);
        $opened = $this->openedEmailCount($keys, $start, $end);
        $previousOpened = $this->openedEmailCount($keys, $previousStart, $previousEnd);
        $engagement = $currentEmail > 0 ? round(($opened / $currentEmail) * 100, 1) : 0.0;
        $previousEngagement = $previousEmail > 0 ? round(($previousOpened / $previousEmail) * 100, 1) : 0.0;

        return [
            'activeAutomations' => $automations->filter(fn (ReachAutomation $automation): bool => $automation->enabled && $automation->status === ReachAutomation::STATUS_ACTIVE)->count(),
            'activeAutomationsTrend' => [
                'value' => null,
                'label' => 'Live count',
                'direction' => 'flat',
            ],
            'emailsSent' => $currentEmail,
            'emailsSentTrend' => $this->trendPayload($currentEmail, $previousEmail),
            'smsSent' => $currentSms,
            'smsSentTrend' => $this->trendPayload($currentSms, $previousSms),
            'engagementRate' => $engagement,
            'engagementRateTrend' => $this->trendPayload($engagement, $previousEngagement, 'pp'),
            'hasOpenTracking' => $opened > 0 || $previousOpened > 0,
            'dateRange' => [
                'from' => $start->toDateString(),
                'to' => $end->toDateString(),
            ],
        ];
    }

    /**
     * Daily send/open/failure counts for the performance chart, from real logs.
     *
     * @param  Collection<int, ReachAutomation>  $automations
     */
    private function performanceSeriesPayload(Request $request, Collection $automations): array
    {
        [$start, $end] = $this->metricWindows($request);
        $keys = $automations->pluck('key')->all();

        $days = [];
        for ($cursor = $start->copy()->startOfDay(); $cursor->lte($end); $cursor->addDay()) {
            $days[$cursor->toDateString()] = [
                'date' => $cursor->toDateString(),
                'emailsSent' => 0,
                'opened' => 0,
                'failed' => 0,
                'smsSent' => 0,
            ];
        }

        $bump = function (?string $day, string $series, int $count) use (&$days): void {
            if ($day !== null && isset($days[$day])) {
                $days[$day][$series] += $count;
            }
        };

        $emailRows = EmailLog::query()
            ->selectRaw('DATE(COALESCE(sent_at, created_at)) as day, status, COUNT(*) as total')
            ->whereIn('email_type', $keys)
            ->whereRaw('COALESCE(sent_at, created_at) BETWEEN ? AND ?', [$start, $end])
            ->groupBy('day', 'status')
            ->get();

        foreach ($emailRows as $row) {
            $day = (string) $row->day;
            $count = (int) $row->total;
            if (in_array($row->status, self::ACTIVE_SEND_STATUSES, true)) {
                $bump($day, 'emailsSent', $count);
            }
            if ($row->status === EmailLog::STATUS_OPENED) {
                $bump($day, 'opened', $count);
            }
            if (in_array($row->status, [EmailLog::STATUS_FAILED, EmailLog::STATUS_BOUNCED], true)) {
                $bump($day, 'failed', $count);
            }
        }

        $automationRows = ReachAutomationLog::query()
            ->selectRaw('DATE(COALESCE(sent_at, created_at)) as day, status, channel, COUNT(*) as total')
            ->whereIn('automation_key', $keys)
            ->whereRaw('COALESCE(sent_at, created_at) BETWEEN ? AND ?', [$start, $end])
            ->groupBy('day', 'status', 'channel')
            ->get();

        foreach ($automationRows as $row) {
            $day = (string) $row->day;
            $count = (int) $row->total;
            $isQueued = $row->status === ReachAutomationLog::STATUS_QUEUED;
            if ($row->channel === ReachAutomation::CHANNEL_EMAIL && ! $isQueued) {
                $bump($day, 'emailsSent', $count);
            }
            if ($row->channel === ReachAutomation::CHANNEL_SMS && ! $isQueued) {
                $bump($day, 'smsSent', $count);
            }
            if ($row->channel === ReachAutomation::CHANNEL_EMAIL && $row->status === ReachAutomationLog::STATUS_OPENED) {
                $bump($day, 'opened', $count);
            }
            if (in_array($row->status, [ReachAutomationLog::STATUS_FAILED, ReachAutomationLog::STATUS_BOUNCED], true)) {
                $bump($day, 'failed', $count);
            }
        }

        if (Schema::hasTable('sms_messages')) {
            $smsRows = SmsMessage::query()
                ->selectRaw('DATE(created_at) as day, COUNT(*) as total')
                ->where('direction', 'outbound')
                ->whereBetween('created_at', [$start, $end])
                ->groupBy('day')
                ->get();

            foreach ($smsRows as $row) {
                $bump((string) $row->day, 'smsSent', (int) $row->total);
            }
        }

        $dayList = array_values($days);

        return [
            'days' => $dayList,
            'totals' => [
                'emailsSent' => array_sum(array_column($dayList, 'emailsSent')),
                'opened' => array_sum(array_column($dayList, 'opened')),
                'failed' => array_sum(array_column($dayList, 'failed')),
                'smsSent' => array_sum(array_column($dayList, 'smsSent')),
            ],
            'dateRange' => [
                'from' => $start->toDateString(),
                'to' => $end->toDateString(),
            ],
        ];
    }

    /**
     * @param  Collection<int, ReachAutomation>  $automations
     */
    private function statusBreakdownPayload(Collection $automations): array
    {
        $total = $automations->count();
        $statuses = [
            ReachAutomation::STATUS_ACTIVE => 'Active',
            ReachAutomation::STATUS_PAUSED => 'Paused',
            ReachAutomation::STATUS_DRAFT => 'Draft',
        ];

        $segments = [];
        foreach ($statuses as $status => $label) {
            $count = $automations->where('status', $status)->count();
            $segments[] = [
                'key' => $status,
                'label' => $label,
                'count' => $count,
                'pct' => $total > 0 ? (int) round(($count / $total) * 100) : 0,
            ];
        }

        return [
            'total' => $total,
            'segments' => $segments,
        ];
    }

    /**
     * @return array{0: Carbon, 1: Carbon, 2: Carbon, 3: Carbon}
     */
    private function metricWindows(Request $request): array
    {
        $end = $this->scalarDateInput($request, 'date_to')?->endOfDay() ?? now()->endOfDay();
        $start = $this->scalarDateInput($request, 'date_from')?->startOfDay() ?? $end->copy()->subDays(29)->startOfDay();
        $days = max(1, $start->diffInDays($end) + 1);

        return [
            $start,
            $end,
            $start->copy()->subDays($days),
            $start->copy()->subSecond(),
        ];
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function emailSendCount(array $keys, Carbon $start, Carbon $end): int
    {
        $emailLogCount = EmailLog::query()
            ->whereIn('email_type', $keys)
            ->whereIn('status', self::ACTIVE_SEND_STATUSES)
            ->where(fn (Builder $query) => $this->applyEmailDateWindow($query, $start, $end))
            ->count();

        $automationLogCount = ReachAutomationLog::query()
            ->whereIn('automation_key', $keys)
            ->where('channel', ReachAutomation::CHANNEL_EMAIL)
            ->whereNotIn('status', [ReachAutomationLog::STATUS_QUEUED])
            ->where(fn (Builder $query) => $this->applyAutomationLogDateWindow($query, $start, $end))
            ->count();

        return (int) $emailLogCount + (int) $automationLogCount;
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function smsSendCount(array $keys, Carbon $start, Carbon $end): int
    {
        $automationLogCount = ReachAutomationLog::query()
            ->whereIn('automation_key', $keys)
            ->where('channel', ReachAutomation::CHANNEL_SMS)
            ->whereNotIn('status', [ReachAutomationLog::STATUS_QUEUED])
            ->where(fn (Builder $query) => $this->applyAutomationLogDateWindow($query, $start, $end))
            ->count();

        $smsMessageCount = 0;
        if (Schema::hasTable('sms_messages')) {
            $smsMessageCount = SmsMessage::query()
                ->where('direction', 'outbound')
                ->whereBetween('created_at', [$start, $end])
                ->count();
        }

        return (int) $automationLogCount + (int) $smsMessageCount;
    }

    /**
     * @param  array<int, string>  $keys
     */
    private function openedEmailCount(array $keys, Carbon $start, Carbon $end): int
    {
        $emailLogCount = EmailLog::query()
            ->whereIn('email_type', $keys)
            ->where('status', EmailLog::STATUS_OPENED)
            ->where(fn (Builder $query) => $this->applyEmailDateWindow($query, $start, $end))
            ->count();

        $automationLogCount = ReachAutomationLog::query()
            ->whereIn('automation_key', $keys)
            ->where('channel', ReachAutomation::CHANNEL_EMAIL)
            ->where('status', ReachAutomationLog::STATUS_OPENED)
            ->where(fn (Builder $query) => $this->applyAutomationLogDateWindow($query, $start, $end))
            ->count();

        return (int) $emailLogCount + (int) $automationLogCount;
    }

    private function applyEmailDateWindow(Builder $query, Carbon $start, Carbon $end): void
    {
        $query->whereBetween('sent_at', [$start, $end])
            ->orWhere(fn (Builder $fallback) => $fallback
                ->whereNull('sent_at')
                ->whereBetween('created_at', [$start, $end]));
    }

    private function applyAutomationLogDateWindow(Builder $query, Carbon $start, Carbon $end): void
    {
        $query->whereBetween('sent_at', [$start, $end])
            ->orWhere(fn (Builder $fallback) => $fallback
                ->whereNull('sent_at')
                ->whereBetween('created_at', [$start, $end]));
    }

    private function trendPayload(float|int $current, float|int $previous, string $unit = 'percent'): array
    {
        if ((float) $previous === 0.0) {
            return [
                'value' => (float) $current === 0.0 ? 0.0 : 100.0,
                'label' => (float) $current === 0.0 ? 'No prior data' : 'New vs last month',
                'direction' => (float) $current === 0.0 ? 'flat' : 'up',
            ];
        }

        $difference = $unit === 'pp'
            ? round((float) $current - (float) $previous, 1)
            : round((((float) $current - (float) $previous) / (float) $previous) * 100, 1);

        return [
            'value' => $difference,
            'label' => ($difference > 0 ? '+' : '') . $difference . ($unit === 'pp' ? ' pts' : '%') . ' vs last month',
            'direction' => $difference > 0 ? 'up' : ($difference < 0 ? 'down' : 'flat'),
        ];
    }

    private function performanceForAutomation(ReachAutomation $automation): array
    {
        $rows = $this->analyticsRows($automation);
        $sendRows = $rows->filter(fn (array $row): bool => ! in_array($row['status'], ['queued', 'pending'], true));
        $total = $sendRows->count();

        if ($total === 0) {
            return [
                'value' => '-',
                'label' => 'No data',
                'note' => 'No automation logs yet',
                'sent' => 0,
                'openRate' => null,
                'deliveredRate' => null,
            ];
        }

        $opened = $sendRows->where('status', 'opened')->count();
        $failed = $sendRows->filter(fn (array $row): bool => in_array($row['status'], ['failed', 'bounced'], true))->count();
        $delivered = $sendRows->filter(fn (array $row): bool => in_array($row['status'], ['sent', 'delivered', 'opened'], true))->count();
        $openRate = round(($opened / $total) * 100, 1);
        $deliveredRate = round(($delivered / $total) * 100, 1);

        $summary = [
            'sent' => $total,
            'openRate' => $openRate,
            'deliveredRate' => $deliveredRate,
        ];

        if ($opened > 0) {
            return $summary + [
                'value' => number_format($openRate, 1) . '%',
                'label' => 'Open Rate',
            ];
        }

        if ($failed > 0 && $failed === $total) {
            return $summary + [
                'value' => number_format(($failed / $total) * 100, 1) . '%',
                'label' => 'Failed Rate',
            ];
        }

        return $summary + [
            'value' => number_format($deliveredRate, 1) . '%',
            'label' => 'Delivery Rate',
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function analyticsRows(ReachAutomation $automation): Collection
    {
        $reachRows = ReachAutomationLog::query()
            ->with(['gym', 'user'])
            ->where(function (Builder $query) use ($automation): void {
                $query->where('reach_automation_id', $automation->id)
                    ->orWhere('automation_key', $automation->key);
            })
            ->orderByDesc('created_at')
            ->limit(250)
            ->get()
            ->map(fn (ReachAutomationLog $log): array => $this->mapReachLog($log, $automation));

        $emailRows = collect();
        if (in_array(ReachAutomation::CHANNEL_EMAIL, $automation->channelList(), true)) {
            $emailRows = EmailLog::query()
                ->with(['gym', 'user'])
                ->where('email_type', $automation->key)
                ->orderByDesc('created_at')
                ->limit(250)
                ->get()
                ->map(fn (EmailLog $log): array => $this->mapEmailLog($log, $automation));
        }

        return $reachRows
            ->concat($emailRows)
            ->sortByDesc('sort_time')
            ->values();
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function activityRows(Request $request, ?int $limit = null): Collection
    {
        $automations = $this->automationQuery()->get();
        $automationByKey = $automations->keyBy('key');
        $keys = $automations->pluck('key')->all();
        $status = trim($this->scalarInput($request, 'status', ''));
        $channel = trim($this->scalarInput($request, 'channel', ''));
        $automationKey = trim($this->scalarInput($request, 'automation', ''));
        $search = trim($this->scalarInput($request, 'search', ''));

        $reachQuery = ReachAutomationLog::query()
            ->with(['automation', 'gym', 'user'])
            ->where(function (Builder $query) use ($keys): void {
                $query->whereIn('automation_key', $keys)
                    ->orWhereHas('automation', fn (Builder $automationQuery) => $automationQuery->whereIn('key', $keys));
            });

        if ($status !== '' && $status !== 'all') {
            $reachQuery->where('status', $status);
        }
        if ($channel !== '' && $channel !== 'all') {
            $reachQuery->where('channel', $channel);
        }
        if ($automationKey !== '' && $automationKey !== 'all') {
            $reachQuery->where('automation_key', $automationKey);
        }
        if ($search !== '') {
            $reachQuery->where(function (Builder $query) use ($search): void {
                $query->where('recipient_email', 'like', "%{$search}%")
                    ->orWhere('recipient_phone', 'like', "%{$search}%")
                    ->orWhere('recipient_name', 'like', "%{$search}%")
                    ->orWhere('subject', 'like', "%{$search}%")
                    ->orWhere('preview', 'like', "%{$search}%")
                    ->orWhere('failure_reason', 'like', "%{$search}%")
                    ->orWhere('provider_message_id', 'like', "%{$search}%");
            });
        }

        $reachRows = $reachQuery
            ->orderByDesc('created_at')
            ->limit($limit ? max(50, $limit) : 500)
            ->get()
            ->map(fn (ReachAutomationLog $log): array => $this->mapReachLog($log, $automationByKey->get((string) $log->automation_key)));

        $emailRows = collect();
        if ($channel === '' || $channel === 'all' || $channel === ReachAutomation::CHANNEL_EMAIL) {
            $emailQuery = EmailLog::query()
                ->with(['gym', 'user'])
                ->whereIn('email_type', $keys);

            if ($status !== '' && $status !== 'all') {
                $emailQuery->where('status', $status);
            }
            if ($automationKey !== '' && $automationKey !== 'all') {
                $emailQuery->where('email_type', $automationKey);
            }
            if ($search !== '') {
                $emailQuery->where(function (Builder $query) use ($search): void {
                    $query->where('recipient_email', 'like', "%{$search}%")
                        ->orWhere('recipient_name', 'like', "%{$search}%")
                        ->orWhere('subject', 'like', "%{$search}%")
                        ->orWhere('error_message', 'like', "%{$search}%")
                        ->orWhere('message_id', 'like', "%{$search}%");
                });
            }

            $emailRows = $emailQuery
                ->orderByDesc('created_at')
                ->limit($limit ? max(50, $limit) : 500)
                ->get()
                ->map(fn (EmailLog $log): array => $this->mapEmailLog($log, $automationByKey->get((string) $log->email_type)));
        }

        $rows = $reachRows
            ->concat($emailRows)
            ->sortByDesc('sort_time')
            ->values();

        return $limit ? $rows->take($limit)->values() : $rows;
    }

    private function mapReachLog(ReachAutomationLog $log, ?ReachAutomation $automation = null): array
    {
        $when = $log->sent_at ?? $log->created_at;
        $automationKey = (string) ($log->automation_key ?: $automation?->key);
        $recipient = (string) ($log->recipient_name ?: $log->recipient_email ?: $log->recipient_phone ?: 'Unknown recipient');

        return [
            'id' => 'reach-log-' . $log->id,
            'source' => 'reach_automation_logs',
            'automation_id' => $automation?->id ?? $log->reach_automation_id,
            'automation_key' => $automationKey,
            'automationName' => (string) ($automation?->name ?? $log->automation?->name ?? $this->labelFromKey($automationKey)),
            'title' => (string) ($automation?->name ?? $log->automation?->name ?? $this->labelFromKey($automationKey)),
            'channel' => (string) $log->channel,
            'recipient' => $recipient,
            'recipient_email' => (string) ($log->recipient_email ?? ''),
            'recipient_phone' => (string) ($log->recipient_phone ?? ''),
            'gym' => (string) ($log->gym?->name ?? ''),
            'subject' => (string) ($log->subject ?? ''),
            'preview' => (string) ($log->preview ?? ''),
            'detail' => strtoupper((string) $log->channel) . ' sent to ' . $recipient,
            'status' => (string) $log->status,
            'statusLabel' => $this->statusText((string) $log->status),
            'tone' => $this->statusTone((string) $log->status),
            'provider' => (string) ($log->provider ?? ''),
            'provider_message_id' => (string) ($log->provider_message_id ?? ''),
            'failure_reason' => (string) ($log->failure_reason ?? ''),
            'occurred_at' => $when?->toIso8601String(),
            'time' => $when?->diffForHumans() ?? '',
            'sort_time' => $when?->timestamp ?? 0,
        ];
    }

    private function mapEmailLog(EmailLog $log, ?ReachAutomation $automation = null): array
    {
        $when = $log->sent_at ?? $log->created_at;
        $recipient = (string) ($log->recipient_name ?: $log->recipient_email ?: 'Unknown recipient');

        return [
            'id' => 'email-log-' . $log->id,
            'source' => 'email_logs',
            'automation_id' => $automation?->id,
            'automation_key' => (string) $log->email_type,
            'automationName' => (string) ($automation?->name ?? $this->labelFromKey((string) $log->email_type)),
            'title' => (string) ($automation?->name ?? $this->labelFromKey((string) $log->email_type)),
            'channel' => 'email',
            'recipient' => $recipient,
            'recipient_email' => (string) $log->recipient_email,
            'recipient_phone' => '',
            'gym' => (string) ($log->gym?->name ?? ''),
            'subject' => (string) ($log->subject ?? ''),
            'preview' => (string) ($log->subject ?? ''),
            'detail' => 'Email sent to ' . $recipient,
            'status' => (string) $log->status,
            'statusLabel' => (string) $log->status_label,
            'tone' => $this->statusTone((string) $log->status),
            'provider' => (string) ($log->mailer ?? ''),
            'provider_message_id' => (string) ($log->message_id ?? ''),
            'failure_reason' => (string) ($log->error_message ?? ''),
            'occurred_at' => $when?->toIso8601String(),
            'time' => $when?->diffForHumans() ?? '',
            'sort_time' => $when?->timestamp ?? 0,
        ];
    }

    private function automationResponse(ReachAutomation $automation, int $status = 200): JsonResponse
    {
        return response()->json([
            'automation' => $this->automationPayload($automation),
            'message' => 'Automation saved.',
        ], $status);
    }

    private function storeLegacySettings(Request $request): RedirectResponse
    {
        $this->defaults->ensureSystemAutomations($request->user()?->id);

        $data = $request->input('automations', []);
        if (! is_array($data)) {
            $data = [];
        }

        foreach ($this->defaults->definitions() as $key => $definition) {
            $enabled = (bool) data_get($data, "{$key}.enabled", false);
            $templateUuid = data_get($data, "{$key}.template_uuid");
            $templateUuid = is_string($templateUuid) ? trim($templateUuid) : '';
            $templateId = null;

            if ($templateUuid !== '') {
                $template = ReachEmailTemplate::query()
                    ->withoutGlobalScope('gym')
                    ->whereNull('gym_id')
                    ->where('uuid', $templateUuid)
                    ->first();

                if (! $template) {
                    throw ValidationException::withMessages([
                        "automations.{$key}.template_uuid" => 'Selected template was not found.',
                    ]);
                }

                $templateId = $template->id;
            }

            ReachAutomationSetting::query()
                ->withoutGlobalScope('gym')
                ->updateOrCreate(
                    ['gym_id' => null, 'automation_key' => $key],
                    [
                        'enabled' => $enabled,
                        'reach_email_template_id' => $templateId,
                    ],
                );

            $automation = ReachAutomation::query()->where('key', $key)->first();
            if ($automation) {
                $automation->update([
                    'enabled' => $enabled,
                    'status' => $enabled ? ReachAutomation::STATUS_ACTIVE : ReachAutomation::STATUS_PAUSED,
                    'email_template_id' => $templateId,
                    'updated_by_user_id' => $request->user()?->id,
                ]);
            }
        }

        return back()->with('success', 'Automation settings saved.');
    }

    private function validatedAutomation(Request $request, ?ReachAutomation $automation = null): array
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:160'],
            'key' => [
                'required',
                'string',
                'max:120',
                'regex:/^[a-z0-9]+(?:[_-][a-z0-9]+)*$/',
                Rule::unique('reach_automations', 'key')
                    ->ignore($automation?->id)
                    ->whereNull('deleted_at'),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'channel' => ['required', Rule::in([ReachAutomation::CHANNEL_EMAIL, ReachAutomation::CHANNEL_SMS, ReachAutomation::CHANNEL_BOTH])],
            'trigger_event' => ['required', 'string', 'max:160'],
            'email_template_id' => [
                'nullable',
                'integer',
                Rule::exists('reach_email_templates', 'id')->where(fn ($query) => $query
                    ->whereNull('gym_id')
                    ->whereNull('deleted_at')),
            ],
            'sms_template_id' => [
                'nullable',
                'integer',
                Rule::exists('reach_sms_templates', 'id')->where(fn ($query) => $query->whereNull('deleted_at')),
            ],
            'enabled' => ['sometimes', 'boolean'],
            'status' => ['required', Rule::in([ReachAutomation::STATUS_ACTIVE, ReachAutomation::STATUS_PAUSED, ReachAutomation::STATUS_DRAFT])],
            'delay_amount' => ['nullable', 'integer', 'min:0', 'max:525600'],
            'delay_unit' => ['nullable', Rule::in(['minutes', 'hours', 'days'])],
            'audience_rules' => ['nullable', 'array'],
        ]);

        $this->assertAutomationHasRequiredTemplates((string) $validated['channel'], $validated);

        return $validated;
    }

    /**
     * @param  array<string, mixed>  $validated
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function automationAttributes(array $validated, array $overrides = []): array
    {
        $enabled = array_key_exists('enabled', $validated)
            ? (bool) $validated['enabled']
            : (($validated['status'] ?? ReachAutomation::STATUS_DRAFT) === ReachAutomation::STATUS_ACTIVE);

        $status = (string) $validated['status'];
        if ($enabled && $status === ReachAutomation::STATUS_PAUSED) {
            $status = ReachAutomation::STATUS_ACTIVE;
        }
        if (! $enabled && $status === ReachAutomation::STATUS_ACTIVE) {
            $status = ReachAutomation::STATUS_PAUSED;
        }

        return array_merge([
            'name' => $validated['name'],
            'key' => $validated['key'],
            'description' => $validated['description'] ?? null,
            'channel' => $validated['channel'],
            'trigger_event' => $validated['trigger_event'],
            'email_template_id' => $validated['email_template_id'] ?? null,
            'sms_template_id' => $validated['sms_template_id'] ?? null,
            'enabled' => $enabled,
            'status' => $status,
            'delay_amount' => $validated['delay_amount'] ?? null,
            'delay_unit' => $validated['delay_unit'] ?? null,
            'audience_rules' => $validated['audience_rules'] ?? null,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function assertAutomationHasRequiredTemplates(string $channel, array $attributes): void
    {
        $status = (string) ($attributes['status'] ?? ReachAutomation::STATUS_DRAFT);
        if ($status === ReachAutomation::STATUS_DRAFT) {
            return;
        }

        if (in_array($channel, [ReachAutomation::CHANNEL_EMAIL, ReachAutomation::CHANNEL_BOTH], true)
            && empty($attributes['email_template_id'])) {
            throw ValidationException::withMessages([
                'email_template_id' => 'Select an email template before activating this automation.',
            ]);
        }

        if (in_array($channel, [ReachAutomation::CHANNEL_SMS, ReachAutomation::CHANNEL_BOTH], true)
            && empty($attributes['sms_template_id'])) {
            throw ValidationException::withMessages([
                'sms_template_id' => 'Select an SMS template before activating this automation.',
            ]);
        }
    }

    private function copyName(string $name): string
    {
        $base = str($name)->limit(145, '')->toString();

        return "{$base} Copy";
    }

    private function copyKey(string $key): string
    {
        $base = "{$key}_copy";
        $candidate = $base;
        $index = 2;

        while (ReachAutomation::query()->withTrashed()->where('key', $candidate)->exists()) {
            $candidate = "{$base}_{$index}";
            $index++;
        }

        return $candidate;
    }

    private function statusLabel(ReachAutomation $automation): string
    {
        if (! $automation->is_wired) {
            return 'Not wired yet';
        }

        return match ($automation->status) {
            ReachAutomation::STATUS_ACTIVE => 'Active',
            ReachAutomation::STATUS_PAUSED => 'Paused',
            ReachAutomation::STATUS_DRAFT => 'Draft',
            default => $this->statusText((string) $automation->status),
        };
    }

    private function statusText(string $status): string
    {
        return str($status)->replace('_', ' ')->title()->toString();
    }

    private function statusTone(string $status): string
    {
        return match ($status) {
            ReachAutomationLog::STATUS_DELIVERED, ReachAutomationLog::STATUS_SENT, EmailLog::STATUS_SENT => 'green',
            ReachAutomationLog::STATUS_OPENED, EmailLog::STATUS_OPENED => 'blue',
            ReachAutomationLog::STATUS_FAILED, ReachAutomationLog::STATUS_BOUNCED, EmailLog::STATUS_FAILED, EmailLog::STATUS_BOUNCED => 'red',
            default => 'neutral',
        };
    }

    private function labelFromKey(string $key): string
    {
        return str($key)->replace(['_', '-'], ' ')->title()->toString();
    }
}
