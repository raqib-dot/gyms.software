<?php

namespace App\Http\Controllers\Reach;

use App\Http\Controllers\Concerns\ResolvesReachEditorContent;
use App\Http\Controllers\Controller;
use App\Mail\ReachCampaignMail;
use App\Models\ReachEmailTemplate;
use App\Services\MailcastService;
use App\Services\ReachEditor\DarkModePreviewService;
use App\Services\ReachEditor\EditorBootstrap;
use App\Services\ReachEditor\HtmlImportService;
use App\Services\ReachEditor\HtmlRendererService;
use App\Services\ReachEditor\TemplateAuditService;
use App\Services\ReachEmailPersonalization;
use App\Services\ReachEmailTemplateLibrary;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;

/**
 * EditorController (gym-owner Reach)
 *
 * JSON endpoints for the self-hosted email editor on gym-owner Reach
 * template and campaign pages. Templates resolve through the gym global
 * scope, so owners only ever see their own gym's rows.
 */
class EditorController extends Controller
{
    use ResolvesReachEditorContent;

    public function __construct(
        protected EditorBootstrap $bootstrap,
        protected HtmlRendererService $renderer,
        protected HtmlImportService $importer,
    ) {
    }

    public function workspace(): JsonResponse
    {
        return response()->json($this->bootstrap->workspacePayload());
    }

    public function mergeTags(Request $request): JsonResponse
    {
        return response()->json(
            $this->bootstrap->mergeTagsFromTokens($this->previewTokens($request))
        );
    }

    public function savedRows(): JsonResponse
    {
        return response()->json([]);
    }

    public function show(ReachEmailTemplate $template): JsonResponse
    {
        $design = $this->designFromState($template->editor_state_json);

        if ($design === null && trim((string) $template->html) !== '') {
            $design = $this->importDesign((string) $template->html);

            if ($design !== null) {
                $template->update([
                    'editor_state_json' => $this->buildLocalEditorState($design),
                ]);
            }
        }

        return response()->json([
            'id' => $template->uuid,
            'name' => (string) $template->name,
            'subject' => (string) $template->subject,
            'design' => $design,
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'design' => ['required', 'array'],
            'name' => ['required', 'string', 'max:200'],
            'subject' => ['nullable', 'string', 'max:255'],
        ]);

        $template = ReachEmailTemplate::create([
            'name' => $validated['name'],
            'subject' => (string) ($validated['subject'] ?? ''),
            'editor_state_json' => $this->buildLocalEditorState($validated['design']),
            'html' => $this->renderer->render($validated['design']),
            'created_by_user_id' => $request->user()?->id,
        ]);

        return response()->json([
            'id' => $template->uuid,
            'name' => $template->name,
            'edit_url' => route('reach.templates.edit', $template),
        ], 201);
    }

    public function update(Request $request, ReachEmailTemplate $template): JsonResponse
    {
        $validated = $request->validate([
            'design' => ['required', 'array'],
            'name' => ['required', 'string', 'max:200'],
            'subject' => ['nullable', 'string', 'max:255'],
        ]);

        $template->update([
            'name' => $validated['name'],
            'subject' => (string) ($validated['subject'] ?? $template->subject),
            'editor_state_json' => $this->buildLocalEditorState($validated['design']),
            'html' => $this->renderer->render($validated['design']),
            'updated_by_user_id' => $request->user()?->id,
        ]);

        return response()->json([
            'id' => $template->uuid,
            'name' => $template->name,
        ]);
    }

    public function exportHtml(ReachEmailTemplate $template): JsonResponse
    {
        $design = $this->designFromState($template->editor_state_json);
        $html = $design !== null
            ? $this->renderer->render($design)
            : (string) $template->html;

        return response()->json(['html' => $html]);
    }

    public function importHtml(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'html' => ['required', 'string'],
            'name' => ['nullable', 'string', 'max:200'],
            'source_url' => ['nullable', 'string', 'max:2048'],
        ]);

        $result = $this->importer->importWithDiagnostics(
            $validated['html'],
            $validated['source_url'] ?? null,
        );

        return response()->json([
            'name' => $validated['name'] ?? null,
            'design' => $result['design'] ?? null,
            'diagnostics' => $result['diagnostics'] ?? ['warnings' => []],
        ]);
    }

    public function render(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'design' => ['required', 'array'],
        ]);

        return response()->json([
            'html' => $this->renderer->render($validated['design']),
        ]);
    }

    public function darkPreview(Request $request, DarkModePreviewService $darkPreview): JsonResponse
    {
        $validated = $request->validate([
            'design' => ['required', 'array'],
        ]);

        return response()->json([
            'mode' => 'dark',
            'html' => $darkPreview->render($validated['design']),
        ]);
    }

    public function audit(Request $request, TemplateAuditService $auditService): JsonResponse
    {
        $validated = $request->validate([
            'design' => ['required', 'array'],
            'subject' => ['nullable', 'string'],
        ]);

        return response()->json(
            $auditService->audit($validated['design'], $validated['subject'] ?? null)
        );
    }

    public function sendTest(Request $request, ReachEmailTemplate $template): JsonResponse
    {
        $validated = $request->validate([
            'to' => ['required', 'email', 'max:255'],
            'subject' => ['required', 'string', 'max:255'],
        ]);

        $tokens = $this->previewTokens($request);
        $html = ReachEmailPersonalization::renderHtml((string) $template->html, $tokens);
        $subject = ReachEmailPersonalization::renderSubject(
            subject: $validated['subject'],
            tokens: $tokens,
            fallback: ReachEmailTemplateLibrary::fallbackSubjectForTemplate($template->gym_id, $template->name),
            default: 'Test Email',
        );

        try {
            Mail::to($validated['to'])->send(new ReachCampaignMail($subject, $html));
        } catch (\Throwable $e) {
            return response()->json([
                'message' => 'Failed to send test email: ' . $e->getMessage(),
            ], 500);
        }

        return response()->json([
            'message' => "Test email sent to {$validated['to']}.",
        ]);
    }

    /**
     * Sample merge-tag values built from the current gym's real branding.
     * (Token assembly only — no MailCast HTTP involved.)
     */
    private function previewTokens(Request $request): array
    {
        $gym = $request->user()?->gym;
        if (!$gym) {
            return [];
        }

        return app(MailcastService::class)->gymPreviewTokens($gym);
    }
}
