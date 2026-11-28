@php($workspacePayload = $workspacePayload ?? [])

<div class="app-inbox min-h-[calc(100vh-10rem)]" style="display:flex;flex-direction:column">
    <div id="reach-mail-root" style="min-height:calc(100vh - 10rem);width:100%">
        <div class="app-inbox-pane" style="min-height:20rem;display:grid;place-items:center">
            <div class="app-empty" style="padding:48px 16px;text-align:center">
                <p class="app-empty-title">Loading mail workspace...</p>
                <p class="app-empty-sub">Your conversations are initialising.</p>
            </div>
        </div>
    </div>

    <script @cspNonce id="reach-mail-payload" type="application/json">
        {!! json_encode($workspacePayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT) !!}
    </script>
</div>
