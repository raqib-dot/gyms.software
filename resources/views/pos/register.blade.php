@extends('layouts.pos')

@section('content')
    {{--
        The whole till renders into this one node. Everything it needs to
        start is on the node itself as data-pos-* attributes, because the
        content security policy here has no unsafe-inline for scripts, so a
        Blade-written window.* global would never run. The attribute names
        are fixed by the client — resources/js/pos-register/bootstrap.js —
        and are built in App\Services\Pos\PosRegisterPagePayload.

        The id must stay pos-register-root: index.jsx mounts on that id and
        on nothing else.
    --}}
    <div
        id="pos-register-root"
        class="pos-react-root"
        @foreach ($posMountAttributes as $attribute => $value)
            {{ $attribute }}="{{ $value }}"
        @endforeach
    >
        <div class="pos-react-boot">Loading the till…</div>
    </div>

    <noscript>
        <div class="pos-react-boot pos-react-boot--error">
            <div>
                <strong>The till needs JavaScript.</strong>
                <p>Turn it on in this browser and reload the page.</p>
            </div>
        </div>
    </noscript>
@endsection
