@extends('layouts.app')

@section('title', 'SMS')

@section('content')
<div class="app-sms-split">

    {{-- ── LEFT: COMPOSER ─────────────────────────────────────────────── --}}
    <div class="app-card" style="padding:22px">
        <div class="app-page-head" style="margin-bottom:18px">
            <div>
                <h1 class="app-page-title">SMS</h1>
                <p class="app-page-sub">One-off broadcast to a member segment.</p>
            </div>
        </div>

        <div class="app-sms-form">
            <div class="app-sms-row">
                <label class="app-sms-label">Status</label>
                <p class="app-sms-input" style="background:none;border:none;padding:0;color:#374151">
                    SMS provider integration is not included in the initial Reach release.
                    We'll keep member phone numbers and opt-in handling in mind as we build out Reach.
                </p>
            </div>
        </div>
    </div>

    {{-- ── RIGHT: PHONE PREVIEW ────────────────────────────────────────── --}}
    <div class="app-sms-preview">
        <div class="app-phone">
            <div class="app-phone-screen">
                <div class="app-phone-notch"></div>
                <div class="app-phone-header">
                    <div class="app-phone-header-avatar">GS</div>
                    <div class="app-phone-header-name">Gyms Software</div>
                </div>
                <div class="app-phone-msgs">
                    <div class="app-phone-msg-time">Coming soon</div>
                    <div class="app-phone-msg is-them">SMS messaging will be available in an upcoming Reach release.</div>
                </div>
            </div>
        </div>
    </div>

</div>
@endsection
