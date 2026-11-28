<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\ReachCampaignMail;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailTemplate;
use App\Services\ReachEditor\HtmlImportService;
use App\Services\ReachEmailPersonalization;
use App\Services\ReachEmailTemplateLibrary;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

/**
 * AdminReachTemplateController
 *
 * Manages email templates for admin Reach (software admin -> gym owners).
 * Templates created here have gym_id = NULL (platform-level).
 */
class AdminReachTemplateController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', ReachEmailTemplate::class);

        foreach (ReachEmailTemplateLibrary::adminStarterTemplates() as $def) {
            $this->syncPlatformTemplateDefinition($request, $def, false);
        }

        // Ensure default automation templates exist (so they show up under Templates immediately).
        // If the template is still in the untouched default state (editor_state_json is null),
        // we keep it in sync with the latest default styling.
        foreach (ReachEmailTemplateLibrary::adminAutomationTemplates() as $def) {
            $this->syncPlatformTemplateDefinition($request, $def, true);
        }

        $automationUsage = ReachAutomationSetting::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->whereNotNull('reach_email_template_id')
            ->get(['automation_key', 'reach_email_template_id'])
            ->groupBy('reach_email_template_id')
            ->map(fn ($rows) => $rows->pluck('automation_key')->values()->all())
            ->all();

        $templates = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id') // Platform-level templates only
            ->orderByDesc('updated_at')
            ->get();

        // Which templates are library-synced defaults (any known name variant)?
        $systemMeta = $this->libraryTemplateMeta();

        $rows = $templates->map(function (ReachEmailTemplate $template) use ($automationUsage, $systemMeta) {
            $name = trim((string) $template->name);
            $meta = $systemMeta[$name] ?? null;

            return [
                'uuid' => $template->uuid,
                'name' => $name,
                'subject' => (string) $template->subject,
                'type' => $meta !== null ? 'system' : 'custom',
                'category' => $meta['category'] ?? 'custom',
                'automations' => $automationUsage[$template->id] ?? [],
                'updatedAt' => $template->updated_at?->toIso8601String(),
                'createdAt' => $template->created_at?->toIso8601String(),
                'routes' => [
                    'edit' => route('admin.reach.templates.edit', $template),
                    'preview' => route('admin.reach.templates.preview', $template),
                ],
            ];
        })->values();

        $lastUpdated = $rows->sortByDesc('updatedAt')->first();

        $payload = [
            'templates' => $rows->all(),
            'stats' => [
                'total' => $rows->count(),
                'system' => $rows->where('type', 'system')->count(),
                'custom' => $rows->where('type', 'custom')->count(),
                'usedInAutomations' => $rows->filter(fn (array $row) => $row['automations'] !== [])->count(),
                'lastUpdatedAt' => $lastUpdated['updatedAt'] ?? null,
                'lastUpdatedName' => $lastUpdated['name'] ?? null,
            ],
            'routes' => [
                'create' => route('admin.reach.templates.create'),
                'updateStarters' => route('admin.reach.templates.update-starters'),
                'installStarters' => route('admin.reach.templates.install-starters'),
            ],
        ];

        return view('admin.reach.templates.index', [
            'reachTemplatesPayload' => $payload,
        ]);
    }

    /**
     * Map of every library template name variant to display metadata, so
     * DB rows can be recognised as synced defaults regardless of which
     * historical name variant they carry.
     *
     * @return array<string, array{category: string}>
     */
    private function libraryTemplateMeta(): array
    {
        $categoryByAutomationKey = [
            'gym_welcome' => 'onboarding',
            'signup_form' => 'onboarding',
            'onboarding_reminder' => 'onboarding',
            'registration_otp' => 'verification',
            'registration_callback_success' => 'verification',
            'registration_callback_failure' => 'verification',
            'membership_activated' => 'membership',
            'cluster_heartbeat_alert' => 'system',
        ];

        $categoryByStarterName = [
            'Platform Announcement' => 'announcement',
            'Feature Announcement' => 'announcement',
            'Welcome — New Gym Owner' => 'onboarding',
            'Subscription Reminder' => 'membership',
            'Automation — Staff invitation' => 'onboarding',
        ];

        $meta = [];
        $definitions = array_merge(
            ReachEmailTemplateLibrary::adminStarterTemplates(),
            ReachEmailTemplateLibrary::adminAutomationTemplates(),
        );

        foreach ($definitions as $definition) {
            $name = (string) $definition['name'];
            $category = $categoryByAutomationKey[$definition['automation_key'] ?? '']
                ?? $categoryByStarterName[ReachEmailTemplateLibrary::canonicalTemplateName($name)]
                ?? $categoryByStarterName[$name]
                ?? 'announcement';

            foreach (ReachEmailTemplateLibrary::templateNameVariants($name) as $variant) {
                $meta[$variant] = ['category' => $category];
            }
        }

        return $meta;
    }

    public function create(Request $request): View
    {
        $this->authorize('create', ReachEmailTemplate::class);

        $initialDesign = null;
        try {
            $initialDesign = app(HtmlImportService::class)->import(self::starterEmailHtml());
        } catch (\Throwable) {
            // Fall back to a blank canvas if the starter HTML cannot be parsed.
        }

        return view('admin.reach.templates.create', [
            'editorProps' => [
                'apiBase' => url('admin/reach/editor'),
                'template' => [
                    'uuid' => null,
                    'name' => 'New template',
                    'subject' => 'Your subject line',
                ],
                'backUrl' => route('admin.reach.templates.index'),
                'logoUrl' => '/images/logo-black.png',
                'initialDesign' => $initialDesign,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', ReachEmailTemplate::class);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'subject' => ['required', 'string', 'max:255'],
            'editor_state_json' => ['nullable', 'string'],
            'html' => ['required', 'string'],
        ]);

        $editorState = null;
        if (!empty($validated['editor_state_json'])) {
            $decoded = json_decode($validated['editor_state_json'], true);
            if (is_array($decoded)) {
                $editorState = $decoded;
            }
        }

        $template = ReachEmailTemplate::create([
            'gym_id' => null, // Platform-level template
            'name' => $validated['name'],
            'subject' => $validated['subject'],
            'editor_state_json' => $editorState,
            'html' => $validated['html'],
            'created_by_user_id' => $request->user()?->id,
        ]);

        return redirect()
            ->route('admin.reach.templates.edit', $template)
            ->with('success', 'Template created.');
    }

    public function installStarters(Request $request): RedirectResponse
    {
        $this->authorize('create', ReachEmailTemplate::class);

        $definitions = self::adminStarterTemplates();

        $count = 0;
        foreach ($definitions as $def) {
            ReachEmailTemplate::withoutGlobalScope('gym')->updateOrCreate(
                [
                    'gym_id' => null,
                    'name' => $def['name'],
                ],
                [
                    'subject' => $def['subject'],
                    'editor_state_json' => null,
                    'html' => $def['html'],
                    'created_by_user_id' => $request->user()?->id,
                ]
            );

            $count++;
        }

        return redirect()
            ->route('admin.reach.templates.index')
            ->with('success', "Installed {$count} starter templates.");
    }

    /**
     * Reset all admin starter templates to their default content/styles.
     *
     * Mirrors the gym-owner Reach behavior: only updates templates that already
     * exist (by name), and clears editor_state_json so they reload from fresh HTML.
     */
    public function updateStarters(Request $request): RedirectResponse
    {
        $this->authorize('create', ReachEmailTemplate::class);

        $definitions = self::adminStarterTemplates();
        $starterNames = collect($definitions)->pluck('name')->toArray();

        $existingCount = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->whereIn('name', $starterNames)
            ->count();

        if ($existingCount === 0) {
            return redirect()
                ->route('admin.reach.templates.index')
                ->with('info', 'No starter templates found to update. Use "Install starter templates" first.');
        }

        $updated = 0;
        foreach ($definitions as $def) {
            $affected = ReachEmailTemplate::withoutGlobalScope('gym')
                ->whereNull('gym_id')
                ->where('name', $def['name'])
                ->update([
                    'subject' => $def['subject'],
                    'editor_state_json' => null,
                    'html' => $def['html'],
                ]);

            if ($affected > 0) {
                $updated++;
            }
        }

        return redirect()
            ->route('admin.reach.templates.index')
            ->with('success', "Updated {$updated} starter template(s) to latest defaults.");
    }

    public function edit(Request $request, string $uuid): View
    {
        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->authorize('update', $template);

        return view('admin.reach.templates.edit', [
            'template' => $template,
            'editorProps' => [
                'apiBase' => url('admin/reach/editor'),
                'template' => [
                    'uuid' => $template->uuid,
                    'name' => (string) $template->name,
                    'subject' => (string) $template->subject,
                ],
                'backUrl' => route('admin.reach.templates.index'),
                'logoUrl' => '/images/logo-black.png',
            ],
        ]);
    }

    /**
     * Render the template HTML with preview-only tokens substituted.
     *
     * Returns a full HTML document response so the admin can view the final
     * email output (not the raw tokenized template/source).
     */
    public function preview(Request $request, string $uuid): Response
    {
        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->authorize('update', $template);

        $html = ReachEmailPersonalization::renderHtml((string) ($template->html ?? ''), $this->buildPreviewTokens());

        return response($html, 200)
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    public function update(Request $request, string $uuid): RedirectResponse
    {
        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->authorize('update', $template);

        $validated = $request->validate([
            'name' => ['required', 'string', 'max:200'],
            'subject' => ['required', 'string', 'max:255'],
            'editor_state_json' => ['nullable', 'string'],
            'html' => ['required', 'string'],
        ]);

        $editorState = null;
        if (!empty($validated['editor_state_json'])) {
            $decoded = json_decode($validated['editor_state_json'], true);
            if (is_array($decoded)) {
                $editorState = $decoded;
            }
        }

        $template->update([
            'name' => $validated['name'],
            'subject' => $validated['subject'],
            'editor_state_json' => $editorState,
            'html' => $validated['html'],
        ]);

        return redirect()
            ->route('admin.reach.templates.edit', $template->uuid)
            ->with('success', 'Template saved.');
    }

    public function sendTest(Request $request, string $uuid): RedirectResponse
    {
        $template = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('uuid', $uuid)
            ->firstOrFail();

        $this->authorize('update', $template);

        $validated = $request->validate([
            'test_email' => ['required', 'email', 'max:255'],
        ]);

        // Build personalization tokens for admin reach (targeting gym owners)
        $tokens = [
            'owner_first_name' => 'Test',
            'owner_full_name' => 'Test Owner',
            'gym_name' => 'Demo Gym',
            'platform_name' => config('app.name', 'Gyms Software'),
            'feature_name' => 'Attendance Insights',
            'trial_end_date' => now()->addDays(14)->format('F j, Y'),
            'trial_end_line' => 'Trial ends: ' . now()->addDays(14)->format('F j, Y'),
            'year' => date('Y'),
            'signup_form_url' => rtrim((string) config('app.url'), '/') . '/settings/gym',
            'billing_url' => rtrim((string) config('app.url'), '/') . '/settings/billing',
            'gym_logo_url' => rtrim((string) config('app.url'), '/') . '/images/logo-black.png',
            'gym_email' => 'owner@example.com',
            'action_url' => rtrim((string) config('app.url'), '/') . '/admin',
            'accent_color' => '#2563eb',
        ] + self::buildPreviewTokens();

        // Render the template HTML with tokens replaced
        $htmlContent = self::renderTokens($template->html ?? '', $tokens);
        $fallbackSubject = ReachEmailTemplateLibrary::fallbackSubjectForTemplate($template->gym_id, $template->name);
        $subject = ReachEmailPersonalization::renderSubject(
            subject: $template->subject,
            tokens: $tokens,
            fallback: $fallbackSubject,
            default: 'Test Email',
        );

        try {
            Mail::to($validated['test_email'])
                ->send(new ReachCampaignMail($subject, $htmlContent));

            return redirect()
                ->route('admin.reach.templates.edit', $template->uuid)
                ->with('success', "Test email sent to {$validated['test_email']}");
        } catch (\Throwable $e) {
            return redirect()
                ->route('admin.reach.templates.edit', $template->uuid)
                ->with('error', 'Failed to send test email: ' . $e->getMessage());
        }
    }

    private static function starterEmailHtml(): string
    {
        return ReachEmailTemplateLibrary::starterEmailHtml();
    }

    public static function buildPreviewTokens(): array
    {
        return [
            'owner_first_name' => 'Test',
            'owner_full_name' => 'Test Owner',
            'gym_name' => 'Demo Gym',
            'platform_name' => config('app.name', 'Gyms Software'),
            'feature_name' => 'Attendance Insights',
            'registration_otp_code' => '482913',
            'registration_otp_expires_in_minutes' => '15',
            'package_name' => 'Launch Plan',
            'callback_occurred_at' => now()->format('F j, Y g:i A'),
            'callback_user_message' => 'The payment provider returned an incomplete callback response.',
            'trial_days' => '30',
            'trial_end_date' => now()->addDays(14)->format('F j, Y'),
            'trial_end_line' => 'Trial ends: ' . now()->addDays(14)->format('F j, Y'),
            'membership_activated_at' => now()->subHour()->format('F j, Y g:i A'),
            'cluster_alert_subject_suffix' => 'Heartbeat missing for eu-west-2 node',
            'cluster_node_name' => 'eu-west-2-app-01',
            'cluster_node_region' => 'eu-west-2',
            'cluster_health_status' => 'Heartbeat overdue',
            'cluster_outage_started_at' => now()->subMinutes(12)->format('F j, Y g:i A'),
            'cluster_alert_summary' => 'Heartbeat telemetry has not been received for the last 12 minutes. Investigate queue backlog and node connectivity.',
            'year' => date('Y'),
            'signup_form_url' => rtrim((string) config('app.url'), '/') . '/settings/gym',
            'billing_url' => rtrim((string) config('app.url'), '/') . '/settings/billing',
            'gym_logo_url' => rtrim((string) config('app.url'), '/') . '/images/logo-black.png',
            'gym_email' => 'owner@example.com',
            'action_url' => rtrim((string) config('app.url'), '/') . '/admin',
            'accent_color' => '#2563eb',
            // Filled by Admin → Gyms → Invite gym.
            'platform_logo_light_url' => rtrim((string) config('app.url'), '/').'/images/logo-white.png',
            'platform_logo_dark_url' => rtrim((string) config('app.url'), '/').'/images/logo-black.png',
            'invite_url' => rtrim((string) config('app.url'), '/') . '/register/invite/sample',
            'invite_email' => 'owner@example.com',
            'invite_expires_at' => now()->addDays(14)->format('F j, Y'),
            'invited_by_name' => 'Alex at ' . config('app.name', 'Gyms Software'),
        ];
    }

    /**
     * Admin-specific starter templates for reaching gym owners.
     */
    private static function adminStarterTemplates(): array
    {
        return ReachEmailTemplateLibrary::adminStarterTemplates();
    }

    private static function buildAdminEmail(
        string $eyebrow,
        string $headline,
        string $greeting,
        string $lead,
        array $bullets,
        string $ctaText,
        string $ctaUrl
    ): string {
        $bulletsHtml = '';
        foreach ($bullets as $bullet) {
            $bulletEsc = htmlspecialchars($bullet, ENT_QUOTES, 'UTF-8');
            $bulletsHtml .= "<li style=\"margin-bottom:8px;\">{$bulletEsc}</li>";
        }

        $eyebrowEsc = htmlspecialchars($eyebrow, ENT_QUOTES, 'UTF-8');
        $headlineEsc = htmlspecialchars($headline, ENT_QUOTES, 'UTF-8');
        $greetingEsc = htmlspecialchars($greeting, ENT_QUOTES, 'UTF-8');
        $leadEsc = htmlspecialchars($lead, ENT_QUOTES, 'UTF-8');
        $ctaTextEsc = htmlspecialchars($ctaText, ENT_QUOTES, 'UTF-8');
        $ctaUrlEsc = htmlspecialchars($ctaUrl, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Email</title>
  <style>
    body { margin: 0; padding: 0; background: #f5f7fb; font-family: -apple-system, BlinkMacSystemFont, 'Segoe UI', Roboto, Helvetica, Arial, sans-serif; }
    .container { width: 100%; background: #f5f7fb; padding: 24px 0; }
    .card { width: 600px; max-width: 600px; margin: 0 auto; background: #ffffff; border-radius: 16px; overflow: hidden; border: 1px solid #e5e7eb; }
    .header { padding: 24px 28px; background: #111827; color: #ffffff; }
    .eyebrow { letter-spacing: .12em; font-size: 12px; text-transform: uppercase; opacity: .8; }
    .headline { font-size: 22px; font-weight: 800; margin-top: 8px; }
    .content { padding: 28px; color: #111827; }
    .greeting { font-size: 15px; margin-bottom: 12px; }
    .lead { font-size: 15px; line-height: 1.7; color: #374151; margin-bottom: 18px; }
    .bullets { margin: 0 0 18px 0; padding-left: 20px; color: #374151; font-size: 15px; line-height: 1.7; }
    .btn { display: inline-block; background: #111827; color: #ffffff !important; text-decoration: none; padding: 14px 18px; border-radius: 12px; font-weight: 700; font-size: 15px; }
    .footer { padding: 18px 28px; background: #f9fafb; color: #6b7280; font-size: 12px; }
    @media (max-width: 640px) {
      .card { width: 100% !important; border-radius: 0 !important; }
      .header, .content, .footer { padding-left: 18px !important; padding-right: 18px !important; }
    }
  </style>
</head>
<body>
  <table class="container" role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">
    <tr>
      <td align="center">
        <table class="card" role="presentation" cellspacing="0" cellpadding="0" border="0">
          <tr>
            <td class="header">
              <div class="eyebrow">{$eyebrowEsc}</div>
              <div class="headline">{$headlineEsc}</div>
            </td>
          </tr>
          <tr>
            <td class="content">
              <div class="greeting">{$greetingEsc}</div>
              <p class="lead">{$leadEsc}</p>
              <ul class="bullets">{$bulletsHtml}</ul>
              <a href="{$ctaUrlEsc}" class="btn">{$ctaTextEsc}</a>
            </td>
          </tr>
          <tr>
            <td class="footer">
              {{platform_name}}<br>
              <span style="color:#9ca3af;">&copy; {{year}} {{platform_name}}</span>
            </td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }

    private static function renderTokens(string $content, array $tokens): string
    {
        foreach ($tokens as $key => $value) {
            $content = str_replace('{{' . $key . '}}', $value, $content);
        }
        return $content;
    }

    /**
     * @param  array{name:string,subject:string,html:string}  $definition
     */
    private function syncPlatformTemplateDefinition(
        Request $request,
        array $definition,
        bool $createWhenMissing
    ): ?ReachEmailTemplate {
        $matchingTemplates = ReachEmailTemplate::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->whereIn('name', ReachEmailTemplateLibrary::templateNameVariants((string) $definition['name']))
            ->orderBy('id')
            ->get();

        $template = $matchingTemplates->firstWhere('name', $definition['name']) ?? $matchingTemplates->first();
        $needsBlockUpgrade = $template instanceof ReachEmailTemplate
            && ReachEmailTemplateLibrary::defaultTemplateNeedsBlockUpgrade(
                $template->gym_id,
                trim((string) ($template->name ?? '')),
                (string) ($template->html ?? ''),
            );

        if (!$template) {
            if (!$createWhenMissing) {
                return null;
            }

            return ReachEmailTemplate::create([
                'gym_id' => null,
                'name' => $definition['name'],
                'subject' => $definition['subject'],
                'editor_state_json' => null,
                'html' => $definition['html'],
                'created_by_user_id' => $request->user()?->id,
            ]);
        }

        $updates = [];

        if ((string) $template->name !== (string) $definition['name']) {
            $updates['name'] = $definition['name'];
        }

        if (trim((string) ($template->subject ?? '')) === '') {
            $updates['subject'] = $definition['subject'];
        }

        if ($template->editor_state_json === null || $needsBlockUpgrade) {
            $updates['subject'] = $definition['subject'];
            $updates['html'] = $definition['html'];

            if ($needsBlockUpgrade) {
                $updates['editor_state_json'] = null;
            }
        }

        if ($updates !== []) {
            $template->update($updates);
        }

        return $template;
    }
}
