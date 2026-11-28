@extends('layouts.app')

@section('title', 'Gym Onboarding - ' . $gym->name)

@php
    $ownerStatus = (string) ($owner?->account_status ?? 'unassigned');
    $ownerApproved = (bool) ($owner?->approved_at);
    $ownerOnboardingCompleted = (bool) ($owner?->onboarding_completed_at);

    $statusLabels = [
        'pre_onboarding' => 'Pre-Onboarding',
        'onboarding' => 'Onboarding',
        'active_trial' => 'Active Trial',
        'active' => 'Active',
    ];

    $ownerStatusLabel = $statusLabels[$ownerStatus] ?? ucfirst(str_replace('_', ' ', $ownerStatus));
    $subscriptionLabel = ucfirst(str_replace('_', ' ', (string) ($gym->subscription_status ?? 'none')));

    $isActivationStepComplete = $ownerApproved && (
        $ownerStatus === \App\Models\User::ACCOUNT_STATUS_ONBOARDING
        || $ownerStatus === \App\Models\User::ACCOUNT_STATUS_ACTIVE_TRIAL
        || $ownerOnboardingCompleted
    );
    $canActivate = $owner && !$isActivationStepComplete;
    $canSendLiveWelcome = $isActivationStepComplete;

    $welcomeSentAt = null;
    $welcomeSentAtRaw = $gym->getSetting('onboarding.welcome_email_sent_at');
    if (is_string($welcomeSentAtRaw) && trim($welcomeSentAtRaw) !== '') {
        try {
            $welcomeSentAt = \Illuminate\Support\Carbon::parse($welcomeSentAtRaw);
        } catch (\Throwable) {
            $welcomeSentAt = null;
        }
    }

    $statusColors = [
        'active' => 'bg-emerald-100 text-emerald-800 dark:bg-emerald-900/50 dark:text-emerald-300',
        'trial' => 'bg-blue-100 text-blue-800 dark:bg-blue-900/50 dark:text-blue-300',
        'active_trial' => 'bg-neutral-100 text-neutral-800 dark:bg-neutral-800/50 dark:text-neutral-300',
        'past_due' => 'bg-amber-100 text-amber-800 dark:bg-amber-900/50 dark:text-amber-300',
        'cancelled' => 'bg-gray-200 text-gray-800 dark:bg-gray-700 dark:text-gray-200',
    ];
@endphp

@section('content')
<div class="space-y-6">
    <div class="flex flex-wrap items-center justify-between gap-3">
        <div>
            <p class="text-xs font-semibold uppercase tracking-[0.18em] text-neutral-600 dark:text-neutral-300">Gym Onboarding</p>
            <h1 class="mt-1 text-2xl font-bold text-gray-900 dark:text-white">{{ $gym->name }}</h1>
            <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Activate onboarding and send the final welcome email.</p>
        </div>
        <a href="{{ route('admin.gyms.awaiting-onboarding') }}" class="btn-secondary">
            Back to Awaiting Onboarding
        </a>
    </div>

    <div class="grid grid-cols-1 gap-6 xl:grid-cols-3">
        <div class="xl:col-span-2 space-y-6">
            <section class="rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div class="border-b border-gray-200 px-6 py-4 dark:border-gray-700">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Start Onboarding</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">Complete Step A and Step B in sequence.</p>
                </div>

                <div class="space-y-5 p-6">
                    <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-900/50">
                        <div class="flex items-start gap-4">
                            <div class="mt-0.5">
                                <span class="inline-flex h-8 w-8 items-center justify-center rounded-full {{ $isActivationStepComplete ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300' : 'bg-amber-100 text-amber-700 dark:bg-amber-900/50 dark:text-amber-300' }}">
                                    @if($isActivationStepComplete)
                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                        </svg>
                                    @else
                                        1
                                    @endif
                                </span>
                            </div>

                            <div class="flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <h3 class="text-base font-semibold text-gray-900 dark:text-white">Step A: Activate</h3>
                                    @if($isActivationStepComplete)
                                        <span class="rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-semibold text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300">Completed</span>
                                    @endif
                                </div>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                    Transition the owner account from pre-onboarding to onboarding.
                                </p>

                                @if($canActivate)
                                    <form method="POST" action="{{ route('admin.gyms.activate', $gym) }}" class="mt-3">
                                        @csrf
                                        <input type="hidden" name="owner_uuid" value="{{ $owner?->uuid ?? '' }}">
                                        <input type="hidden" name="owner_email" value="{{ $owner?->email ?? '' }}">
                                        <button type="submit" class="btn-primary text-sm">Activate Account</button>
                                    </form>
                                @elseif(!$owner)
                                    <p class="mt-3 rounded-lg border border-red-200 bg-red-50 px-3 py-2 text-sm text-red-700 dark:border-red-900/50 dark:bg-red-950/30 dark:text-red-200">
                                        No gym owner is assigned to this gym.
                                    </p>
                                @else
                                    <p class="mt-3 rounded-lg border border-slate-200 bg-slate-100 px-3 py-2 text-sm text-slate-600 dark:border-slate-700 dark:bg-slate-900/60 dark:text-slate-300">
                                        Current owner status: {{ $ownerStatusLabel }}.
                                    </p>
                                @endif
                            </div>
                        </div>
                    </div>

                    <div class="rounded-xl border border-gray-200 bg-gray-50 p-4 dark:border-gray-700 dark:bg-gray-900/50">
                        <div class="flex items-start gap-4">
                            <div class="mt-0.5">
                                <span class="inline-flex h-8 w-8 items-center justify-center rounded-full {{ $welcomeEmailSent ? 'bg-emerald-100 text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300' : 'bg-neutral-100 text-neutral-700 dark:bg-neutral-900/50 dark:text-neutral-300' }}">
                                    @if($welcomeEmailSent)
                                        <svg class="h-5 w-5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                                            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M5 13l4 4L19 7" />
                                        </svg>
                                    @else
                                        2
                                    @endif
                                </span>
                            </div>

                            <div class="flex-1">
                                <div class="flex flex-wrap items-center justify-between gap-2">
                                    <h3 class="text-base font-semibold text-gray-900 dark:text-white">Step B: Send Welcome Email</h3>
                                    @if($welcomeEmailSent)
                                        <span class="rounded-full bg-emerald-100 px-2.5 py-1 text-xs font-semibold text-emerald-700 dark:bg-emerald-900/50 dark:text-emerald-300">
                                            Sent
                                        </span>
                                    @endif
                                </div>
                                <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">
                                    Send the activation welcome email after onboarding has been activated.
                                </p>

                                @if($owner)
                                    <p class="mt-2 text-sm text-gray-600 dark:text-gray-300">
                                        Owner recipient: <span class="font-semibold">{{ $owner->email }}</span>
                                    </p>
                                @endif

                                @if($welcomeSentAt)
                                    <p class="mt-1 text-xs text-gray-500 dark:text-gray-400">
                                        Last sent: {{ $welcomeSentAt->format('M j, Y g:i A') }}
                                    </p>
                                @endif

                                <div class="mt-4 grid grid-cols-1 gap-3 lg:grid-cols-[1fr_auto]">
                                    <form method="POST" action="{{ route('admin.gyms.send-welcome', $gym) }}" class="space-y-2">
                                        @csrf
                                        <input type="hidden" name="send_mode" value="test">

                                        <label for="test_email" class="block text-xs font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Test Email</label>
                                        <div class="flex gap-2">
                                            <input
                                                id="test_email"
                                                name="test_email"
                                                type="email"
                                                value="{{ old('test_email', auth()->user()->email) }}"
                                                class="w-full rounded-lg border-gray-300 text-sm dark:border-gray-600 dark:bg-gray-700 dark:text-white"
                                                placeholder="your.email@example.com"
                                                required
                                            >
                                            <button type="submit" class="btn-secondary whitespace-nowrap text-sm">Send Test</button>
                                        </div>
                                    </form>

                                    <form method="POST" action="{{ route('admin.gyms.send-welcome', $gym) }}" class="self-end">
                                        @csrf
                                        <input type="hidden" name="send_mode" value="live">
                                        <button type="submit" class="btn-primary text-sm {{ $canSendLiveWelcome ? '' : 'opacity-60 cursor-not-allowed' }}" {{ $canSendLiveWelcome ? '' : 'disabled' }}>
                                            {{ $welcomeEmailSent ? 'Resend Welcome Email' : 'Send Welcome Email' }}
                                        </button>
                                    </form>
                                </div>

                                @if(!$canSendLiveWelcome && $owner)
                                    <p class="mt-3 rounded-lg border border-amber-200 bg-amber-50 px-3 py-2 text-sm text-amber-700 dark:border-amber-900/50 dark:bg-amber-950/30 dark:text-amber-200">
                                        Activate onboarding in Step A before sending the live welcome email.
                                    </p>
                                @endif
                            </div>
                        </div>
                    </div>
                </div>
            </section>

            <section class="rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div class="border-b border-gray-200 px-6 py-4 dark:border-gray-700">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Welcome Email Preview</h2>
                    <p class="mt-1 text-sm text-gray-500 dark:text-gray-400">This is the exact template sent to the gym owner.</p>
                </div>
                <div class="p-4">
                    @if($owner && trim($welcomePreviewHtml) !== '')
                        <iframe
                            title="Welcome email preview"
                            class="h-[620px] w-full rounded-xl border border-gray-200 bg-white dark:border-gray-700"
                            srcdoc="{{ $welcomePreviewHtml }}"
                        ></iframe>
                    @else
                        <div class="rounded-xl border border-dashed border-gray-300 p-10 text-center text-sm text-gray-500 dark:border-gray-600 dark:text-gray-400">
                            Assign an owner to preview the welcome email.
                        </div>
                    @endif
                </div>
            </section>
        </div>

        <div class="space-y-6">
            <section class="rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div class="border-b border-gray-200 px-6 py-4 dark:border-gray-700">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Account Snapshot</h2>
                </div>
                <dl class="space-y-4 p-6 text-sm">
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Gym status</dt>
                        <dd class="mt-1 font-medium text-gray-900 dark:text-white">{{ $gym->is_active ? 'Active' : 'Inactive' }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Owner status</dt>
                        <dd class="mt-1 font-medium text-gray-900 dark:text-white">{{ $ownerStatusLabel }}</dd>
                    </div>
                    <div>
                        <dt class="text-gray-500 dark:text-gray-400">Subscription</dt>
                        <dd class="mt-1">
                            <span class="rounded-full px-2.5 py-1 text-xs font-semibold {{ $statusColors[$gym->subscription_status] ?? 'bg-gray-100 text-gray-800 dark:bg-gray-700 dark:text-gray-200' }}">
                                {{ $subscriptionLabel }}
                            </span>
                        </dd>
                    </div>
                    @if($gym->trial_ends_at)
                        <div>
                            <dt class="text-gray-500 dark:text-gray-400">Trial ends</dt>
                            <dd class="mt-1 font-medium text-gray-900 dark:text-white">
                                {{ $gym->trial_ends_at->format('M j, Y') }}
                            </dd>
                        </div>
                    @endif
                </dl>
            </section>

            <section class="rounded-2xl border border-gray-200 bg-white shadow-sm dark:border-gray-700 dark:bg-gray-800">
                <div class="border-b border-gray-200 px-6 py-4 dark:border-gray-700">
                    <h2 class="text-lg font-semibold text-gray-900 dark:text-white">Recent Email Log</h2>
                </div>
                <div class="p-4">
                    @if($emailLogs->isEmpty())
                        <div class="rounded-xl border border-dashed border-gray-300 px-4 py-10 text-center text-sm text-gray-500 dark:border-gray-600 dark:text-gray-400">
                            No onboarding emails have been sent for this gym yet.
                        </div>
                    @else
                        <div class="overflow-x-auto">
                            <table class="min-w-full divide-y divide-gray-200 text-xs dark:divide-gray-700">
                                <thead class="bg-gray-50 dark:bg-gray-900/40">
                                    <tr>
                                        <th class="px-3 py-2 text-left font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Date</th>
                                        <th class="px-3 py-2 text-left font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Type</th>
                                        <th class="px-3 py-2 text-left font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Recipient</th>
                                        <th class="px-3 py-2 text-left font-semibold uppercase tracking-wide text-gray-500 dark:text-gray-400">Status</th>
                                    </tr>
                                </thead>
                                <tbody class="divide-y divide-gray-100 dark:divide-gray-700/70">
                                    @foreach($emailLogs as $log)
                                        <tr>
                                            <td class="px-3 py-2 text-gray-700 dark:text-gray-300">{{ $log->created_at->format('M j, H:i') }}</td>
                                            <td class="px-3 py-2 text-gray-700 dark:text-gray-300">{{ ucfirst(str_replace('_', ' ', (string) $log->email_type)) }}</td>
                                            <td class="px-3 py-2 text-gray-700 dark:text-gray-300">{{ $log->recipient_email }}</td>
                                            <td class="px-3 py-2">
                                                <span class="rounded-full px-2 py-0.5 text-[11px] font-semibold {{ $log->status_badge_class }}">
                                                    {{ $log->status_label }}
                                                </span>
                                            </td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    @endif
                </div>
            </section>
        </div>
    </div>
</div>
@endsection
