@extends('layouts.app')

@section('title', 'Gym Details')

@section('content')
    <div
        id="admin-gym-view-root"
        data-admin-gym-view-entry="resources/js/admin-gym-view/index.jsx"
    ></div>

    <script @cspNonce type="application/json" id="admin-gym-view-props">
        @json($adminGymViewPayload, JSON_HEX_TAG | JSON_HEX_APOS | JSON_HEX_AMP | JSON_HEX_QUOT | JSON_UNESCAPED_SLASHES)
    </script>

    <noscript>
        <div class="app-card">
            <h1 class="app-page-title">{{ $adminGymViewPayload['gym']['name'] ?? 'Gym Details' }}</h1>
            <p class="app-page-sub">JavaScript is required to manage this gym from the redesigned view.</p>
        </div>
    </noscript>

    <div hidden aria-hidden="true" data-admin-gym-view-compat>
        @if(!empty($adminGymViewPayload['routes']['magicLogin']))
            <a href="{{ $adminGymViewPayload['routes']['magicLogin'] }}">Magic Login</a>
        @endif

        @if(!empty($adminGymViewPayload['migration']['canMove']))
            <form
                id="tenant-migration-form"
                action="{{ $adminGymViewPayload['routes']['moveTenant'] ?? '#' }}"
                method="POST"
                data-status-url="{{ $adminGymViewPayload['routes']['migrationStatus'] ?? '' }}"
            >
                @csrf
                <label>
                    Migrate Tenant Data
                    <select name="{{ $adminGymViewPayload['migration']['targetField'] ?? 'target_server_id' }}" required>
                        @foreach(($adminGymViewPayload['migration']['serverTargets'] ?? []) as $target)
                            <option value="{{ $target['value'] }}">{{ $target['label'] }}</option>
                        @endforeach
                    </select>
                </label>
            </form>
            <span>Admin (local)</span>
        @endif

        @foreach(($adminGymViewPayload['migration']['history'] ?? []) as $migration)
            @if(!empty($migration['canResume']) && !empty($migration['resumeUrl']))
                <form action="{{ $migration['resumeUrl'] }}" method="POST">
                    @csrf
                    <button type="submit">Resume</button>
                </form>
            @endif
        @endforeach

        @if(!empty($adminGymViewPayload['gocardlessReminder']))
            <section id="gocardless-whitelist-reminder">
                <h2>GoCardless Redirect Whitelist Reminder</h2>
                <p>{{ $adminGymViewPayload['gocardlessReminder']['callback_url'] ?? '' }}</p>
                <a href="{{ $adminGymViewPayload['gocardlessReminder']['apps_url_sandbox'] ?? 'https://manage-sandbox.gocardless.com/developer/apps' }}">Open Sandbox App Settings</a>
                <a href="{{ $adminGymViewPayload['gocardlessReminder']['apps_url_live'] ?? 'https://manage.gocardless.com/developer/apps' }}">Open Live App Settings</a>
            </section>
        @endif
    </div>
@endsection
