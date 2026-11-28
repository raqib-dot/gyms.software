<div
    id="kiosk-react-root"
    class="kiosk-react-stage h-full w-full overflow-y-auto overflow-x-hidden"
    data-kiosk-screen="{{ $kioskReactScreen ?? '' }}"
></div>
<script @cspNonce type="application/json" id="kiosk-react-payload">@json($kioskReactPayload ?? [])</script>
<noscript>
    <div class="rounded-3xl border border-white/15 bg-white/10 p-8 text-center text-white">
        JavaScript is required to use this kiosk terminal.
    </div>
</noscript>
