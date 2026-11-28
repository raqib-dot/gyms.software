{{-- Self-hosted email editor island in embedded mode. Expects $editorProps
     (from the controller) and $formId. On submit, the host form pulls the
     current design from window.reachEditorBridge into #editor_state_json;
     the server renders the html from that design. --}}

@php
    $oldEditorState = old('editor_state_json');
    $decodedEditorState = is_string($oldEditorState) ? json_decode($oldEditorState, true) : null;

    if (is_array($decodedEditorState) && is_array($decodedEditorState['design'] ?? null)) {
        $editorProps['initialDesign'] = $decodedEditorState['design'];
    }
@endphp

@push('head')
    @vite(['resources/js/reach-editor/main.ts'])
    <style>
        .reach-editor-shell {
            border: 1px solid #e5e7eb;
            border-radius: 16px;
            overflow: hidden;
            background: #fff;
            height: calc(100vh - 260px);
            min-height: 640px;
        }
        .reach-editor-shell #mc-editor-root {
            height: 100%;
        }
    </style>
@endpush

<div class="reach-editor-shell">
    <div id="mc-editor-root"></div>
</div>

<script @cspNonce type="application/json" id="reach-editor-props">@json($editorProps)</script>

@push('scripts')
    <script @cspNonce>
        (() => {
            const form = document.getElementById(@json($formId));
            const stateInput = document.getElementById('editor_state_json');

            if (!form || !stateInput) {
                return;
            }

            form.addEventListener('submit', () => {
                const bridge = window.reachEditorBridge;
                if (bridge && typeof bridge.getDesign === 'function') {
                    stateInput.value = JSON.stringify({
                        provider: 'local',
                        design: bridge.getDesign(),
                    });
                }
            });
        })();
    </script>
@endpush
