<?php

namespace App\Http\Controllers\Concerns;

use App\Services\ReachEditor\HtmlImportService;
use App\Services\ReachEditor\HtmlRendererService;
use Illuminate\Validation\ValidationException;

/**
 * Shared helpers for pages that persist self-hosted editor designs
 * (editor_state_json + server-rendered html).
 */
trait ResolvesReachEditorContent
{
    protected function designFromState(mixed $state): ?array
    {
        if (is_string($state)) {
            $decoded = json_decode($state, true);
            $state = is_array($decoded) ? $decoded : null;
        }

        if (!is_array($state)) {
            return null;
        }

        return is_array($state['design'] ?? null) ? $state['design'] : null;
    }

    protected function importDesign(string $html): ?array
    {
        if (trim($html) === '') {
            return null;
        }

        try {
            return app(HtmlImportService::class)->import($html);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function buildLocalEditorState(array $design): array
    {
        return [
            'provider' => 'local',
            'design' => $design,
            'synced_at' => now()->toIso8601String(),
        ];
    }

    /**
     * Resolve the stored editor state + rendered html from a submitted
     * form. A submitted design wins and is re-rendered server-side; the
     * hidden html field is the fallback for pages saved without the editor.
     *
     * @param  array<string, mixed>  $validated
     * @return array{0: ?array, 1: string}
     */
    protected function resolveEditorContent(array $validated): array
    {
        $editorState = null;
        if (!empty($validated['editor_state_json'])) {
            $decoded = json_decode((string) $validated['editor_state_json'], true);
            if (is_array($decoded)) {
                $editorState = $decoded;
            }
        }

        $design = is_array($editorState['design'] ?? null) ? $editorState['design'] : null;
        $html = trim((string) ($validated['html'] ?? ''));

        if ($design !== null) {
            $html = app(HtmlRendererService::class)->render($design);
            $editorState = $this->buildLocalEditorState($design);
        }

        if ($html === '') {
            throw ValidationException::withMessages([
                'html' => 'The campaign needs email content before it can be saved.',
            ]);
        }

        return [$editorState, $html];
    }
}
