<?php

namespace App\Http\Controllers\Reach;

use App\Http\Controllers\Controller;
use App\Mail\ReachCampaignMail;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailTemplate;
use App\Services\MailcastService;
use App\Services\ReachEditor\HtmlImportService;
use App\Services\ReachEmailPersonalization;
use App\Services\ReachEmailTemplateLibrary;
use App\Services\ReachTemplateBootstrapper;
use App\Services\ReachTemplatesPayload;
use App\Services\TenantContext;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\View\View;

class TemplateController extends Controller
{
    public function index(Request $request, ReachTemplatesPayload $payload): View
    {
        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);
        $this->bootstrapTemplates($request);

        return view('reach.templates.index', [
            'templatesPayload' => $payload->build($request->user(), $request->query()),
        ]);
    }

    /**
     * JSON slice behind the search box, the category tabs, the filters and the
     * pager.
     */
    public function data(Request $request, ReachTemplatesPayload $payload): JsonResponse
    {
        TenantContext::applyGymTimezoneByGymId((int) $request->user()->gym_id);

        return response()->json($payload->table($request->user(), $request->query()));
    }

    /**
     * Copy a template so a design can be changed without touching the original.
     */
    public function duplicate(Request $request, ReachEmailTemplate $template): JsonResponse
    {
        $copy = ReachEmailTemplate::create([
            'name' => $this->copyName($template),
            'subject' => $template->subject,
            'editor_state_json' => $template->editor_state_json,
            'html' => $template->html,
            'created_by_user_id' => $request->user()?->id,
        ]);

        return response()->json([
            'message' => 'Copied to “'.$copy->name.'”.',
            'edit_url' => route('reach.templates.edit', $copy),
        ]);
    }

    /**
     * Delete a template the gym made itself.
     *
     * Starter templates are left alone because the page re-creates them on the
     * next visit, and a template an automation is pointing at is left alone
     * because deleting it would stop that automation sending anything.
     */
    public function destroy(Request $request, ReachEmailTemplate $template): JsonResponse
    {
        if (ReachEmailTemplateLibrary::defaultDefinitionForTemplateScope((int) $template->gym_id, (string) $template->name) !== null) {
            return response()->json([
                'message' => 'This is one of the starter templates, so it cannot be deleted. Edit it instead.',
            ], 422);
        }

        $wiredTo = ReachAutomationSetting::query()
            ->where('reach_email_template_id', $template->id)
            ->count();

        if ($wiredTo > 0) {
            return response()->json([
                'message' => 'An automation is set to send this template. Point that automation at another template first.',
            ], 422);
        }

        $usedBy = ReachEmailCampaign::query()
            ->where('source_template_id', $template->id)
            ->count();

        if ($usedBy > 0) {
            return response()->json([
                'message' => 'A campaign was built from this template, so it is kept for the record.',
            ], 422);
        }

        $template->delete();

        return response()->json(['message' => 'Template deleted.']);
    }

    /**
     * Seed the gym's starter templates locally. The editor is self-hosted now,
     * so no MailCast provisioning happens here.
     */
    private function bootstrapTemplates(Request $request): void
    {
        $gym = $request->user()?->gym;

        if (! $gym) {
            return;
        }

        try {
            app(ReachTemplateBootstrapper::class)->ensureForGym($gym, $request->user()?->id);
        } catch (\Throwable $e) {
            Log::warning('Reach template bootstrap failed', [
                'gym_id' => $gym->id,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * "Welcome — New member" becomes "Welcome — New member (copy)", then
     * "(copy 2)" and so on, so a second copy does not clash with the first.
     */
    private function copyName(ReachEmailTemplate $template, string $label = 'copy'): string
    {
        $base = trim((string) $template->name).' ('.$label;
        $taken = ReachEmailTemplate::query()
            ->where('name', 'like', $base.'%')
            ->pluck('name')
            ->all();

        if (! in_array($base.')', $taken, true)) {
            return mb_substr($base.')', 0, 200);
        }

        $suffix = 2;
        while (in_array($base.' '.$suffix.')', $taken, true)) {
            $suffix++;
        }

        return mb_substr($base.' '.$suffix.')', 0, 200);
    }

    public function create(Request $request): View
    {
        $initialDesign = null;
        try {
            $initialDesign = app(HtmlImportService::class)->import(self::starterEmailHtml());
        } catch (\Throwable) {
            // Fall back to a blank canvas if the starter HTML cannot be parsed.
        }

        return view('reach.templates.create', [
            'editorProps' => [
                'apiBase' => url('reach/editor'),
                'template' => [
                    'uuid' => null,
                    'name' => 'New template',
                    'subject' => 'Your subject line',
                ],
                'backUrl' => route('reach.templates.index'),
                'logoUrl' => '/images/logo-black.png',
                'initialDesign' => $initialDesign,
            ],
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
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
            'name' => $validated['name'],
            'subject' => $validated['subject'],
            'editor_state_json' => $editorState,
            'html' => $validated['html'],
            'created_by_user_id' => $request->user()?->id,
        ]);

        return redirect()
            ->route('reach.templates.edit', $template)
            ->with('success', 'Template created.');
    }

    public function installStarters(Request $request): RedirectResponse
    {
        $definitions = self::starterTemplates();

        $count = 0;
        $copies = [];
        $movedAutomations = 0;
        foreach ($definitions as $def) {
            $existing = ReachEmailTemplate::query()->where('name', $def['name'])->get();

            if ($existing->isEmpty()) {
                ReachEmailTemplate::create([
                    'name' => $def['name'],
                    'subject' => $def['subject'],
                    'editor_state_json' => null,
                    'html' => $def['html'],
                    'created_by_user_id' => $request->user()?->id,
                ]);
            }

            // Installing over a starter the gym already has is a reset, so it
            // keeps the gym's version the same way "Update Defaults" does.
            foreach ($existing as $template) {
                $this->resetStarter($template, $def, $request, $copies, $movedAutomations);
            }

            $count++;
        }

        return redirect()
            ->route('reach.templates.index')
            ->with('success', "Installed {$count} starter templates.".$this->keptVersionsNote($copies, $movedAutomations));
    }

    /**
     * Put the starter templates back to their default design.
     *
     * This used to overwrite the gym's own designs in one click with no way
     * back, and automations sending those templates switched to the default
     * copy at once. Now a starter the gym changed is kept as a copy first,
     * and its automations move to that copy, so members keep getting the
     * same email and nothing is lost.
     */
    public function updateStarters(Request $request): RedirectResponse
    {
        $definitions = self::starterTemplates();
        $starterNames = collect($definitions)->pluck('name')->toArray();

        // Find all existing templates that match starter names
        $existingCount = ReachEmailTemplate::whereIn('name', $starterNames)->count();

        if ($existingCount === 0) {
            return redirect()
                ->route('reach.templates.index')
                ->with('info', 'No starter templates found to update. Use "Install starter templates" first.');
        }

        $updated = 0;
        $copies = [];
        $movedAutomations = 0;
        foreach ($definitions as $def) {
            $templates = ReachEmailTemplate::query()->where('name', $def['name'])->get();

            foreach ($templates as $template) {
                $this->resetStarter($template, $def, $request, $copies, $movedAutomations);
            }

            if ($templates->isNotEmpty()) {
                $updated++;
            }
        }

        return redirect()
            ->route('reach.templates.index')
            ->with('success', "Updated {$updated} starter template(s) to latest defaults.".$this->keptVersionsNote($copies, $movedAutomations));
    }

    /**
     * Reset one starter template to its default design. When it differs from
     * the default, save it as a copy first and point any automation that
     * sends it at that copy, so no design is lost and no email changes.
     *
     * The copy is "<name> (your version)" when the gym saved the template.
     * Otherwise it is "<name> (previous version)": it may be an older default
     * that was only opened in the editor, or an edit made before we recorded
     * who saved a template (August 2026), and we cannot tell which.
     *
     * @param  array{name:string,subject:string,html:string}  $definition
     * @param  list<string>  $copies  the names of the copies made so far
     * @param  int  $movedAutomations  how many automations now send a copy
     */
    private function resetStarter(
        ReachEmailTemplate $template,
        array $definition,
        Request $request,
        array &$copies,
        int &$movedAutomations,
    ): void {
        $changed = trim((string) $template->subject) !== trim((string) $definition['subject'])
            || (string) $template->html !== (string) $definition['html'];

        // On the template's own connection: a gym can have its own database.
        $template->getConnection()->transaction(function () use ($template, $definition, $request, $changed, &$copies, &$movedAutomations): void {
            if ($changed) {
                $savedByGym = $template->updated_by_user_id !== null;

                $copy = ReachEmailTemplate::create([
                    'name' => $this->copyName($template, $savedByGym ? 'your version' : 'previous version'),
                    'subject' => $template->subject,
                    'editor_state_json' => $template->editor_state_json,
                    'html' => $template->html,
                    'created_by_user_id' => $request->user()?->id,
                ]);

                $copies[] = (string) $copy->name;
                $movedAutomations += ReachAutomationSetting::query()
                    ->where('reach_email_template_id', $template->id)
                    ->update(['reach_email_template_id' => $copy->id]);
            }

            $template->update([
                'subject' => $definition['subject'],
                'editor_state_json' => null,
                'html' => $definition['html'],
            ]);
        });
    }

    /**
     * @param  list<string>  $copies
     */
    private function keptVersionsNote(array $copies, int $movedAutomations): string
    {
        if ($copies === []) {
            return '';
        }

        $names = implode(', ', array_map(
            static fn (string $name): string => '“'.$name.'”',
            $copies,
        ));

        $note = count($copies) === 1
            ? ' Your earlier version is kept as a copy: '.$names.'.'
            : ' Your earlier versions are kept as copies: '.$names.'.';

        if ($movedAutomations > 0) {
            $note .= ' Your automations now send '.(count($copies) === 1 ? 'this copy' : 'these copies')
                .', so members get the same email as before. To use the new design, choose it on the Automations page.';
        }

        return $note;
    }

    public function edit(Request $request, ReachEmailTemplate $template): View
    {
        return view('reach.templates.edit', [
            'template' => $template,
            'editorProps' => [
                'apiBase' => url('reach/editor'),
                'template' => [
                    'uuid' => $template->uuid,
                    'name' => (string) $template->name,
                    'subject' => (string) $template->subject,
                ],
                'backUrl' => route('reach.templates.index'),
                'logoUrl' => '/images/logo-black.png',
            ],
        ]);
    }

    public function update(Request $request, ReachEmailTemplate $template): RedirectResponse
    {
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
            'updated_by_user_id' => $request->user()?->id,
        ]);

        return redirect()
            ->route('reach.templates.edit', $template)
            ->with('success', 'Template saved.');
    }

    /**
     * Send a test email with the current template content to a specified address.
     * This sends the email immediately (sync, not queued) so the user sees instant feedback.
     */
    public function sendTest(Request $request, ReachEmailTemplate $template): RedirectResponse
    {
        $validated = $request->validate([
            'test_email' => ['required', 'email', 'max:255'],
        ]);

        $gym = $request->user()?->gym;
        if (!$gym) {
            return redirect()
                ->route('reach.templates.edit', $template)
                ->with('error', 'No gym context found.');
        }

        // The same tokens as the preview and the editor's test send (real gym
        // data, sample member), so all three show the same email.
        $tokens = $this->buildPreviewTokens($request);

        // Render the template HTML with tokens replaced
        $htmlContent = ReachEmailPersonalization::renderHtml($template->html ?? '', $tokens);
        $fallbackSubject = ReachEmailTemplateLibrary::fallbackSubjectForTemplate($template->gym_id, $template->name);
        $subject = ReachEmailPersonalization::renderSubject(
            subject: $template->subject,
            tokens: $tokens,
            fallback: $fallbackSubject,
            default: 'Test Email',
        );

        try {
            // Send the email immediately (not queued) so the user sees instant feedback
            Mail::to($validated['test_email'])
                ->send(new ReachCampaignMail($subject, $htmlContent));

            return redirect()
                ->route('reach.templates.edit', $template)
                ->with('success', "Test email sent to {$validated['test_email']}");
        } catch (\Throwable $e) {
            return redirect()
                ->route('reach.templates.edit', $template)
                ->with('error', 'Failed to send test email: ' . $e->getMessage());
        }
    }

    /**
     * Render the template HTML with preview-only tokens substituted.
     *
     * This returns a full HTML document response so the user can view the final
     * email output (not the raw tokenized template/source).
     */
    public function preview(Request $request, ReachEmailTemplate $template): Response
    {
        $tokens = $this->buildPreviewTokens($request);
        $html = ReachEmailPersonalization::renderHtml((string) ($template->html ?? ''), $tokens);

        return response($html, 200)
            ->header('Content-Type', 'text/html; charset=UTF-8');
    }

    private static function starterEmailHtml(): string
    {
        return ReachEmailTemplateLibrary::starterEmailHtml();
    }

    private function buildPreviewTokens(Request $request): array
    {
        $gym = $request->user()?->gym;
        if (!$gym) {
            return [];
        }

        // Use real gym branding + sample member fields.
        return app(MailcastService::class)->gymPreviewTokens($gym);
    }

    /**
     * Starter templates meant to look good immediately, even before we add a full template gallery UI.
     */
    private static function starterTemplates(): array
    {
        return ReachEmailTemplateLibrary::starterTemplates();
    }

    private static function buildBrandedEmail(
        string $accentHex,
        string $eyebrow,
        string $headline,
        string $body,
        string $ctaText,
        string $ctaUrl,
        string $footer
    ): string {
        $accentHex = trim($accentHex);

        $safeCtaUrl = is_string($ctaUrl) && $ctaUrl !== '' ? $ctaUrl : '#';
        $safeCtaUrlEsc = htmlspecialchars($safeCtaUrl, ENT_QUOTES, 'UTF-8');

        $bodyEsc = htmlspecialchars($body, ENT_QUOTES, 'UTF-8');
        $headlineEsc = htmlspecialchars($headline, ENT_QUOTES, 'UTF-8');
        $eyebrowEsc = htmlspecialchars($eyebrow, ENT_QUOTES, 'UTF-8');
        $ctaTextEsc = htmlspecialchars($ctaText, ENT_QUOTES, 'UTF-8');
        $footerEsc = htmlspecialchars($footer, ENT_QUOTES, 'UTF-8');

        return <<<HTML
<!doctype html>
<html>
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Email</title>
  <style>
    body { margin: 0; padding: 0; background: #f5f5f5; font-family: Arial, sans-serif; }
    .container { width: 100%; background: #f5f5f5; padding: 24px 0; }
    .card { width: 600px; max-width: 600px; background: #ffffff; border-radius: 16px; overflow: hidden; border: 1px solid #e5e7eb; }
    .header { padding: 28px 32px; background: {$accentHex}; color: #ffffff; }
    .eyebrow { letter-spacing: .12em; font-size: 12px; text-transform: uppercase; opacity: .9; }
    .content { padding: 28px 32px; color: #111827; }
    .muted { color: #6b7280; font-size: 14px; }
    .btn { display: inline-block; background: {$accentHex}; color: #ffffff !important; text-decoration: none; padding: 12px 16px; border-radius: 12px; font-weight: 700; }
    .footer { padding: 18px 32px; background: #f9fafb; color: #6b7280; font-size: 12px; }
    @media (max-width: 640px) {
      .card { width: 100% !important; border-radius: 0 !important; }
      .header, .content, .footer { padding-left: 18px !important; padding-right: 18px !important; }
    }
  </style>
</head>
<body>
  <table class="container" role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" align="center">
    <tr>
      <td align="center">
        <table class="card" role="presentation" cellspacing="0" cellpadding="0" border="0" align="center">
          <tr>
            <td class="header">
              <div class="eyebrow">{$eyebrowEsc}</div>
              <div style="font-size: 18px; font-weight: 800; margin-top: 6px;">Gym Update</div>
            </td>
          </tr>
          <tr>
            <td class="content">
              <h1 style="margin: 0 0 12px 0; font-size: 22px; line-height: 1.25;">{$headlineEsc}</h1>
              <p style="margin: 0 0 18px 0; font-size: 15px; line-height: 1.55;">{$bodyEsc}</p>
              <a href="{$safeCtaUrlEsc}" class="btn">{$ctaTextEsc}</a>
              <div style="height: 18px;"></div>
              <p class="muted" style="margin: 0;">If you have questions, reply to this email.</p>
            </td>
          </tr>
          <tr>
            <td class="footer">{$footerEsc}</td>
          </tr>
        </table>
      </td>
    </tr>
  </table>
</body>
</html>
HTML;
    }
}
