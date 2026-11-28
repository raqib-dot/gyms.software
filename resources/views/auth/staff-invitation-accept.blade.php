@extends('layouts.app')

@section('title', 'Accept Staff Invitation')

@php
    $roleLabels = \App\Models\User::ownerAssignableStaffRoles();
@endphp

@section('content')
<div class="auth-simple-shell">
    <div class="auth-simple-card">
        <div class="auth-simple-head">
            <div class="auth-simple-icon" aria-hidden="true">
                <svg width="24" height="24" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                    <path d="M16 21v-2a4 4 0 0 0-4-4H6a4 4 0 0 0-4 4v2" />
                    <circle cx="9" cy="7" r="4" />
                    <path d="M19 8v6" />
                    <path d="M22 11h-6" />
                </svg>
            </div>
            <p class="auth-simple-eyebrow">Staff Invitation</p>
            <h1 class="auth-simple-title">Join {{ $invitation->gym?->name ?? 'your gym' }}</h1>
            <p class="auth-simple-subtitle">
                Role: {{ $roleLabels[$invitation->role] ?? ucfirst(str_replace('_', ' ', (string) $invitation->role)) }}.
                Link expires {{ optional($invitation->expires_at)->format('M j, Y g:i A') }}.
            </p>
        </div>

        <div class="auth-simple-body">
            <form method="POST" action="{{ route('staff.invitations.accept.store', ['token' => $token], false) }}" class="auth-simple-form">
                @csrf

                <div>
                    <label for="email" class="auth-simple-label">Invited email</label>
                    <input
                        id="email"
                        type="email"
                        name="email"
                        value="{{ is_string(old('email')) ? old('email') : $invitation->email }}"
                        class="auth-simple-input @error('email') border-rose-400 @enderror"
                        required
                        autocomplete="email"
                        autofocus
                    >
                    @error('email')<p class="auth-simple-error">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label for="password" class="auth-simple-label">Choose password</label>
                    <input
                        id="password"
                        type="password"
                        name="password"
                        class="auth-simple-input @error('password') border-rose-400 @enderror"
                        required
                        autocomplete="new-password"
                    >
                    @error('password')<p class="auth-simple-error">{{ $message }}</p>@enderror
                </div>

                <div>
                    <label for="password_confirmation" class="auth-simple-label">Confirm password</label>
                    <input
                        id="password_confirmation"
                        type="password"
                        name="password_confirmation"
                        class="auth-simple-input"
                        required
                        autocomplete="new-password"
                    >
                </div>

                <label class="auth-check" style="align-items:flex-start; gap:10px;">
                    <input type="checkbox" name="transactional_consent" id="transactional_consent" value="1" @checked(old('transactional_consent')) required style="margin-top:2px; flex-shrink:0;">
                    <span style="display:grid; gap:3px;">
                        <span style="font-weight:700;">Send essential account emails *</span>
                        <span style="font-size:12px; color:#6b7280;">Required for account security, password resets, staff notifications, and support.</span>
                        @error('transactional_consent')<span class="auth-simple-error">{{ $message }}</span>@enderror
                    </span>
                </label>

                <label class="auth-check" style="align-items:flex-start; gap:10px;">
                    <input type="checkbox" name="marketing_consent" id="marketing_consent" value="1" @checked(old('marketing_consent')) style="margin-top:2px; flex-shrink:0;">
                    <span style="display:grid; gap:3px;">
                        <span style="font-weight:700;">Send product and marketing updates</span>
                        <span style="font-size:12px; color:#6b7280;">Optional platform news, offers, and product guidance.</span>
                    </span>
                </label>

                <button type="submit" class="auth-simple-action w-full">
                    Accept Invitation
                </button>
            </form>
        </div>
    </div>
</div>
@endsection
