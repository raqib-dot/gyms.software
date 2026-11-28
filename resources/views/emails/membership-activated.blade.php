@extends('emails.layouts.platform')

@php
    $isAdminRecipient = ($recipientType ?? 'owner') === 'admin';
    $ownerName = trim((string) ($owner->first_name ?? $owner->name ?? 'there'));
    $gymName = trim((string) ($gym->name ?? 'your gym'));
    $supportEmail = (string) config('mail.from.address', 'support@gyms.software');

    $packageName = (string) ($details['package_name'] ?? 'Selected package');
    $trialDays = (int) ($details['trial_days'] ?? 14);
    if ($trialDays <= 0) {
        $trialDays = 14;
    }

    $trialEndsAt = (string) ($details['trial_ends_at'] ?? '');
    // Off when the gym finished onboarding after its trial had ended.
    $onTrial = (bool) ($details['on_trial'] ?? true);
    $planStatus = (string) ($details['plan_status'] ?? '');
    $dashboardUrl = (string) ($details['dashboard_url'] ?? '');
    $billingUrl = (string) ($details['billing_url'] ?? '');
    $activatedAt = (string) ($details['activated_at'] ?? now()->toIso8601String());

    $headline = $isAdminRecipient ? 'Membership activation confirmed' : 'Your membership is now active';
    if ($onTrial) {
        $lead = $isAdminRecipient
            ? 'A gym owner has completed onboarding and entered active trial status.'
            : 'Great news ' . $ownerName . '. Your onboarding is complete and your trial has started.';
    } else {
        $lead = $isAdminRecipient
            ? 'A gym owner has completed onboarding. The gym is not on a trial.'
            : 'Great news ' . $ownerName . '. Your onboarding is complete.';
    }
@endphp

@section('title')
{{ $headline }}
@endsection

@section('preheader')
{{ $lead }}
@endsection

@section('eyebrow')
Membership Status Update
@endsection

@section('heading')
{{ $headline }}
@endsection

@section('intro')
{{ $lead }}
@endsection

@section('content')
@if(!$isAdminRecipient)
    <p style="margin:0 0 14px;font-size:15px;line-height:1.7;color:#1e293b;">
        @if($onTrial)
            <strong>{{ $trialDays }}-day trial</strong> is now live for <strong>{{ $gymName }}</strong>.
        @else
            <strong>{{ $gymName }}</strong> is set up and ready to use.
        @endif
    </p>
    <div style="margin:0 0 18px;padding:14px 16px;border-radius:12px;background:#eff6ff;border:1px solid #bfdbfe;font-size:13px;line-height:1.7;color:#1664cb;">
        Package: <strong>{{ $packageName }}</strong>
        @if($onTrial)
            <br>Trial end date: <strong>{{ $trialEndsAt !== '' ? $trialEndsAt : 'Pending sync' }}</strong>
        @endif
    </div>
@else
    <div style="margin:0 0 18px;padding:14px 16px;border-radius:12px;background:#eff6ff;border:1px solid #bfdbfe;font-size:13px;line-height:1.7;color:#1664cb;">
        Gym: <strong>{{ $gymName }}</strong><br>
        Owner: <strong>{{ $ownerName }}</strong> ({{ $owner->email }})<br>
        Package: <strong>{{ $packageName }}</strong><br>
        @if($onTrial)
            Trial: <strong>{{ $trialDays }} days</strong><br>
            Trial end date: <strong>{{ $trialEndsAt !== '' ? $trialEndsAt : 'Pending sync' }}</strong>
        @else
            Plan status: <strong>{{ $planStatus }}</strong>
        @endif
    </div>
@endif

@if(!$isAdminRecipient)
    <p style="margin:0 0 12px;font-size:14px;line-height:1.7;color:#475569;">
        You can now access your dashboard and continue setup anytime.
    </p>
    @if($dashboardUrl !== '' || $billingUrl !== '')
        <p style="margin:0;font-size:13px;line-height:1.7;color:#334155;">
            @if($dashboardUrl !== '')
                Dashboard: <a href="{{ $dashboardUrl }}" style="color:#1664cb;text-decoration:none;">{{ $dashboardUrl }}</a><br>
            @endif
            @if($billingUrl !== '')
                Billing: <a href="{{ $billingUrl }}" style="color:#1664cb;text-decoration:none;">{{ $billingUrl }}</a>
            @endif
        </p>
    @endif
@else
    <p style="margin:0;font-size:13px;line-height:1.7;color:#334155;">
        Activated at: <strong>{{ $activatedAt }}</strong>
    </p>
@endif
@endsection

@section('reason')
Need help? <a href="mailto:{{ $supportEmail }}" style="color:#285d9b;text-decoration:underline;">{{ $supportEmail }}</a>
@endsection
