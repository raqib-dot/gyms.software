<?php

namespace App\Http\Controllers\Reach;

use App\Http\Controllers\Concerns\ResolvesReachEditorContent;
use App\Http\Controllers\Controller;
use App\Jobs\SendReachEmailCampaignRecipientJob;
use App\Models\Gym;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use App\Models\ReachEmailTemplate;
use App\Services\ReachAudienceResolver;
use App\Services\ReachEmailTemplateLibrary;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

class CampaignController extends Controller
{
    use ResolvesReachEditorContent;

    public function index(Request $request): View
    {
        $campaigns = ReachEmailCampaign::query()
            ->orderByDesc('created_at')
            ->paginate(20);

        return view('reach.campaigns.index', [
            'campaigns' => $campaigns,
            'audiences' => self::audienceOptions(),
        ]);
    }

    public function create(Request $request): View
    {
        $templateUuid = $request->query('template');

        $templates = ReachEmailTemplate::query()
            ->orderBy('name')
            ->get(['uuid', 'name']);

        $selectedTemplate = null;
        if (is_string($templateUuid) && $templateUuid !== '') {
            $selectedTemplate = ReachEmailTemplate::query()
                ->where('uuid', $templateUuid)
                ->first();
        }

        $initialDesign = $selectedTemplate
            ? $this->designFromState($selectedTemplate->editor_state_json)
                ?? $this->importDesign((string) $selectedTemplate->html)
            : $this->importDesign(self::starterEmailHtml());

        return view('reach.campaigns.create', [
            'campaign' => new ReachEmailCampaign([
                'name' => 'New campaign',
                'segment_key' => 'all_members',
                'subject' => 'Your subject line',
                'replies_enabled' => true,
                'is_marketing' => false,
            ]),
            'audiences' => self::audienceOptions(),
            'templates' => $templates,
            'selectedTemplateUuid' => $selectedTemplate?->uuid,
            'editorProps' => $this->editorProps($initialDesign, 'New campaign', 'Your subject line'),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $audienceKeys = array_keys(self::audienceOptions());

        $validated = $request->validate([
            'name' => ['nullable', 'string', 'max:200'],
            'segment_key' => ['required', 'string', Rule::in($audienceKeys)],
            'subject' => ['required', 'string', 'max:255'],
            'editor_state_json' => ['nullable', 'string'],
            'html' => ['nullable', 'string'],
            'replies_enabled' => ['nullable'],
            'is_marketing' => ['nullable'],
            'source_template_uuid' => ['nullable', 'string', 'max:64'],
        ]);

        [$editorState, $html] = $this->resolveEditorContent($validated);

        // Remember the template the design came from so the Templates page can
        // say how many campaigns each template has been used for.
        $sourceTemplateId = null;
        $sourceTemplateUuid = trim((string) ($validated['source_template_uuid'] ?? ''));
        if ($sourceTemplateUuid !== '') {
            $sourceTemplateId = ReachEmailTemplate::query()
                ->where('uuid', $sourceTemplateUuid)
                ->value('id');
        }

        $campaign = ReachEmailCampaign::create([
            'name' => $validated['name'] ?? null,
            'segment_key' => $validated['segment_key'],
            'subject' => $validated['subject'],
            'editor_state_json' => $editorState,
            'html' => $html,
            'source_template_id' => $sourceTemplateId,
            'replies_enabled' => $request->boolean('replies_enabled'),
            'is_marketing' => $request->boolean('is_marketing'),
            'status' => 'draft',
            'created_by_user_id' => $request->user()?->id,
        ]);

        return redirect()
            ->route('reach.campaigns.edit', $campaign)
            ->with('success', 'Campaign draft created.');
    }

    public function edit(Request $request, ReachEmailCampaign $campaign): View
    {
        $recipientStats = ReachEmailCampaignRecipient::query()
            ->where('reach_email_campaign_id', $campaign->id)
            ->selectRaw('status, COUNT(*) as cnt')
            ->groupBy('status')
            ->pluck('cnt', 'status')
            ->all();

        $recentRecipients = ReachEmailCampaignRecipient::query()
            ->where('reach_email_campaign_id', $campaign->id)
            ->orderByDesc('id')
            ->limit(25)
            ->get();

        $initialDesign = $this->designFromState($campaign->editor_state_json)
            ?? $this->importDesign((string) $campaign->html)
            ?? $this->importDesign(self::starterEmailHtml());

        return view('reach.campaigns.edit', [
            'campaign' => $campaign,
            'audiences' => self::audienceOptions(),
            'recipientStats' => $recipientStats,
            'recentRecipients' => $recentRecipients,
            'editorProps' => $this->editorProps($initialDesign, (string) $campaign->name, (string) $campaign->subject),
        ]);
    }

    public function update(Request $request, ReachEmailCampaign $campaign, ReachAudienceResolver $audiences): RedirectResponse
    {
        $audienceKeys = array_keys(self::audienceOptions());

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
            return $this->queue($request, $campaign, $audiences);
        }

        return redirect()
            ->route('reach.campaigns.edit', $campaign)
            ->with('success', 'Campaign saved.');
    }

    public function queue(Request $request, ReachEmailCampaign $campaign, ReachAudienceResolver $audiences): RedirectResponse
    {
        $gym = Gym::query()->find((int) $campaign->gym_id);
        if (!$gym || !$gym->hasFeature('reach')) {
            return back()->withErrors([
                'campaign' => 'Reach is disabled for this gym.',
            ]);
        }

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

        $campaign->update([
            'status' => 'queued',
            'queued_at' => now(),
        ]);

        // A big audience takes longer than the normal time limit. Cut off
        // part-way, the campaign stays "queued" with only some of its
        // recipients, cannot be queued again, and the rest never get it.
        ignore_user_abort(true);
        @set_time_limit(0);

        $dispatched = 0;

        // A campaign ticked "Marketing message" only goes to members who said
        // yes to marketing email; the resolver keeps just them when told it is
        // marketing. The send job checks again before each email goes out.
        $audiences->chunkMembers($campaign->segment_key, function ($users) use ($campaign, &$dispatched) {
            $emails = [];
            foreach ($users as $user) {
                $email = is_string($user->email) ? trim($user->email) : '';
                if ($email !== '') {
                    $emails[(int) $user->id] = $email;
                }
            }

            if ($emails === []) {
                return;
            }

            // One statement for the whole chunk, not two per member. A member
            // already on the campaign is left as they are.
            $now = now();
            $rows = [];
            foreach ($emails as $userId => $email) {
                $rows[] = [
                    'gym_id' => $campaign->gym_id,
                    'reach_email_campaign_id' => $campaign->id,
                    'user_id' => $userId,
                    'email' => $email,
                    'status' => 'pending',
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            ReachEmailCampaignRecipient::query()->insertOrIgnore($rows);

            $recipients = ReachEmailCampaignRecipient::query()
                ->where('reach_email_campaign_id', $campaign->id)
                ->whereIn('user_id', array_keys($emails))
                ->orderBy('id')
                ->get();

            $jobs = [];
            foreach ($recipients as $recipient) {
                $email = $emails[(int) $recipient->user_id];

                // Keep email in sync (members may update their email after recipient creation)
                if ($recipient->email !== $email) {
                    $recipient->update(['email' => $email]);
                }

                if ($recipient->status === 'pending') {
                    $jobs[] = new SendReachEmailCampaignRecipientJob($campaign->gym_id, (int) $recipient->id);
                }
            }

            if ($jobs !== []) {
                // The whole chunk goes onto the queue in one insert as well.
                Queue::bulk($jobs, '', $jobs[0]->queue);
                $dispatched += count($jobs);
            }
        }, marketing: (bool) $campaign->is_marketing);

        if ($dispatched === 0) {
            $campaign->update([
                'status' => 'draft',
                'queued_at' => null,
            ]);

            // Only members who said yes to marketing email get a marketing
            // campaign, so say that rather than leave the owner guessing.
            return back()->withErrors([
                'campaign' => $campaign->is_marketing
                    ? 'No members in this audience can get this email. A marketing message only goes to members who said yes to marketing emails.'
                    : 'No recipients matched this segment (or all recipients were already sent).',
            ]);
        }

        return back()->with('success', "Campaign queued. Dispatched {$dispatched} email jobs.");
    }

    /**
     * Audience segments shown in the composer.
     *
     * NOTE: sending logic comes later; these keys become the contract for segment queries.
     */
    private static function audienceOptions(): array
    {
        return [
            'all_members' => 'All Members',
            'all_male' => 'All Male',
            'student' => 'Student',
            // No plan is marked as a trial, so the plan's name says it.
            'trial_membership' => 'Trial Membership (plan name includes "Trial")',
            'visited_last_7_days' => 'Visits within last 7 days',
            'no_visits_14_days' => 'No visits in last 14+ days',
            'no_visits_30_days' => 'No visits in last 30+ days',
        ];
    }

    private static function starterEmailHtml(): string
    {
        return ReachEmailTemplateLibrary::starterEmailHtml();
    }

    /**
     * Island props for the self-hosted editor in embedded (host-form) mode.
     */
    private function editorProps(?array $initialDesign, string $name, string $subject): array
    {
        return [
            'apiBase' => url('reach/editor'),
            'mode' => 'embedded',
            'template' => [
                'uuid' => null,
                'name' => $name,
                'subject' => $subject,
            ],
            'backUrl' => route('reach.campaigns.index'),
            'logoUrl' => '/images/logo-black.png',
            'initialDesign' => $initialDesign,
        ];
    }
}
