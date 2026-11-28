@extends('tenant.templates.layout')

@section('head')
<style>
    .checkout-return-shell {
        max-width: 920px;
        margin: 0 auto 2.5rem;
        display: grid;
        gap: 1rem;
    }

    .checkout-return-card {
        border: 1px solid var(--tenant-line);
        border-radius: 1.2rem;
        padding: clamp(1rem, 3vw, 2rem);
        background:
            radial-gradient(circle at 85% 12%, color-mix(in srgb, var(--brand-primary) 20%, transparent), transparent 42%),
            linear-gradient(155deg, color-mix(in srgb, var(--tenant-surface-2) 90%, white 4%), color-mix(in srgb, var(--tenant-surface-3) 92%, black 8%));
        box-shadow: 0 20px 44px rgba(2, 6, 23, 0.35);
    }

    .checkout-return-status {
        display: inline-flex;
        align-items: center;
        gap: 0.45rem;
        border-radius: 999px;
        border: 1px solid var(--tenant-line-strong);
        background: rgba(15, 23, 42, 0.3);
        color: var(--template-ink);
        font-size: 0.78rem;
        font-weight: 800;
        letter-spacing: 0.12em;
        text-transform: uppercase;
        padding: 0.45rem 0.8rem;
    }

    .checkout-return-dot {
        width: 0.55rem;
        height: 0.55rem;
        border-radius: 999px;
        background: var(--brand-primary);
    }

    .checkout-return-dot.is-success {
        background: #22c55e;
    }

    .checkout-return-dot.is-failed {
        background: #ef4444;
    }

    .checkout-return-title {
        margin: 0.8rem 0 0;
        color: var(--template-ink);
        font-family: var(--tenant-font-display, "Plus Jakarta Sans", sans-serif);
        font-size: clamp(1.6rem, 4vw, 2.5rem);
        line-height: 1.05;
        letter-spacing: -0.02em;
    }

    .checkout-return-copy {
        margin: 0.75rem 0 0;
        color: var(--tenant-muted-strong);
        font-size: clamp(1rem, 2.2vw, 1.1rem);
        line-height: 1.6;
        max-width: 54ch;
    }

    .checkout-return-grid {
        display: grid;
        grid-template-columns: repeat(2, minmax(0, 1fr));
        gap: 0.85rem;
    }

    .checkout-return-panel {
        border: 1px solid var(--tenant-line);
        border-radius: 1rem;
        background: color-mix(in srgb, var(--tenant-surface-1) 90%, black 10%);
        padding: 1rem;
    }

    .checkout-return-label {
        margin: 0;
        color: var(--tenant-muted);
        font-size: 0.72rem;
        letter-spacing: 0.12em;
        text-transform: uppercase;
        font-weight: 800;
    }

    .checkout-return-strong {
        margin: 0.35rem 0 0;
        color: var(--template-ink);
        font-size: 1.05rem;
        font-weight: 800;
    }

    .checkout-return-meta {
        margin: 0.35rem 0 0;
        color: var(--tenant-muted-strong);
        font-size: 0.92rem;
    }

    .checkout-return-list {
        margin: 0.8rem 0 0;
        padding: 0;
        list-style: none;
        display: grid;
        gap: 0.55rem;
    }

    .checkout-return-list li {
        display: flex;
        gap: 0.5rem;
        color: var(--tenant-muted-strong);
        line-height: 1.5;
    }

    .checkout-return-list li::before {
        content: "";
        width: 0.48rem;
        height: 0.48rem;
        border-radius: 999px;
        margin-top: 0.45rem;
        background: color-mix(in srgb, var(--brand-primary) 78%, white 10%);
        flex-shrink: 0;
    }

    .checkout-return-actions {
        display: flex;
        flex-wrap: wrap;
        gap: 0.65rem;
        margin-top: 1.1rem;
    }

    .checkout-return-btn {
        display: inline-flex;
        align-items: center;
        justify-content: center;
        min-height: 2.85rem;
        padding: 0.68rem 1.2rem;
        border-radius: 999px;
        text-decoration: none;
        border: 1px solid transparent;
        font-weight: 800;
        transition: transform 160ms ease, background-color 160ms ease, border-color 160ms ease;
    }

    .checkout-return-btn:hover {
        transform: translateY(-1px);
    }

    .checkout-return-btn-primary {
        color: #042f2e;
        border-color: color-mix(in srgb, var(--brand-primary) 68%, white 18%);
        background: linear-gradient(
            135deg,
            color-mix(in srgb, var(--brand-primary) 84%, white 12%),
            color-mix(in srgb, var(--brand-secondary) 80%, white 10%)
        );
        box-shadow: 0 12px 24px rgba(2, 6, 23, 0.34);
    }

    .checkout-return-btn-secondary {
        color: var(--template-ink);
        border-color: var(--tenant-line-strong);
        background: transparent;
    }

    .checkout-return-refresh {
        margin-top: 0.65rem;
        color: var(--tenant-muted);
        font-size: 0.9rem;
    }

    @media (max-width: 860px) {
        .checkout-return-grid {
            grid-template-columns: 1fr;
        }
    }

    @media (max-width: 640px) {
        .checkout-return-btn {
            width: 100%;
        }
    }
</style>
@endsection

@section('content')
    @php
        $intentStatus = strtolower((string) $intent->status);
        $provider = strtolower((string) $intent->provider);
        $providerLabel = match ($provider) {
            'stripe' => 'Stripe',
            'paypal' => 'PayPal',
            default => 'GoCardless',
        };
        $isCompleted = $intentStatus === 'completed';
        $isFailed = $intentStatus === 'failed';
        $isPending = !$isCompleted && !$isFailed;
        // A "pay at the gym counter" signup is completed as soon as it is
        // saved, but the membership waits for reception to take the money and
        // the door refuses it until then. Saying "active" sent people to the
        // door to be turned away.
        $awaitsReception = $isCompleted && (bool) ($awaitingReceptionPayment ?? false);

        $planName = $selectedPlan?->name ?: data_get($intent->membershipPlan, 'name', 'Selected membership plan');
        $memberName = trim((string) ($member?->name ?: 'New member'));
        $memberEmail = trim((string) ($member?->email ?: data_get($intent->metadata, 'pending_member_profile.email', '')));
        $retryQuery = array_filter([
            'plan' => $selectedPlan?->id ? (string) $selectedPlan->id : null,
            'retry_intent' => (string) $intent->uuid,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
        $retryUrl = '/memberships/checkout' . ($retryQuery !== [] ? ('?' . http_build_query($retryQuery)) : '');
        $refreshUrl = '/memberships/checkout/return?intent=' . urlencode((string) $intent->uuid);

        $statusLabel = $isCompleted
            ? 'Checkout complete'
            : ($isFailed ? 'Payment not completed' : 'Payment pending');

        $statusDotClass = $isCompleted
            ? 'is-success'
            : ($isFailed ? 'is-failed' : '');

        $headline = $isCompleted
            ? "You're all set"
            : ($isFailed ? 'Payment was not completed' : 'We are finalizing your payment');

        $lede = $isCompleted
            ? 'Your membership is active and ready to use.'
            : ($isFailed
                ? 'Your membership has not been activated yet. You can try again now or contact the gym for help.'
                : "No action is needed right now. We are confirming your payment with {$providerLabel}.");

        $nextSteps = $isCompleted
            ? [
                'Check your email for your confirmation and sign-in details.',
                'Use Member sign in below to access your member account.',
                'Need help? Contact the gym team and they can assist right away.',
            ]
            : ($isFailed
                ? [
                    'Restart checkout using the Try checkout again button.',
                    'If payment has already left your account, contact the gym so they can verify it.',
                    "Keep your confirmation email from {$providerLabel} for reference.",
                ]
                : [
                    'Keep this page open and refresh in a few seconds.',
                    'Most confirmations appear quickly once the bank flow completes.',
                    'If this still shows pending after a short wait, contact the gym for support.',
                ]);

        $summaryStatus = ucfirst($intentStatus);
        $completedLabel = 'Completed';

        if ($awaitsReception) {
            $statusLabel = 'Pay at reception';
            $statusDotClass = '';
            $headline = 'Pay at reception to start your membership';
            $lede = 'Your membership is saved but has not started yet. It starts when you pay at reception. Until then you will not be able to check in.';
            $nextSteps = [
                'Pay for your membership at reception on your first visit.',
                'Staff start your membership as soon as you have paid.',
                'Check your email for your sign-in details.',
            ];
            $summaryStatus = 'Waiting for payment at reception';
            $completedLabel = 'Signed up';
        }
    @endphp

    <section class="checkout-return-shell">
        <article class="checkout-return-card">
            <span class="checkout-return-status">
                <span class="checkout-return-dot {{ $statusDotClass }}"></span>
                {{ $statusLabel }}
            </span>

            <h1 class="checkout-return-title">{{ $headline }}</h1>
            <p class="checkout-return-copy">{{ $lede }}</p>

            <div class="checkout-return-actions">
                <a href="/memberships" class="checkout-return-btn checkout-return-btn-secondary">Back to plans</a>
                @if ($isCompleted)
                    <a href="/member/login" class="checkout-return-btn checkout-return-btn-primary">Member sign in</a>
                @elseif ($isFailed)
                    <a href="{{ $retryUrl }}" class="checkout-return-btn checkout-return-btn-primary">Try checkout again</a>
                @else
                    <a href="{{ $refreshUrl }}" class="checkout-return-btn checkout-return-btn-primary">Refresh status</a>
                @endif
            </div>

            @if ($isPending)
                <p id="checkout-return-refresh-note" class="checkout-return-refresh">
                    We will refresh this page in 12 seconds.
                </p>
            @endif
        </article>

        <section class="checkout-return-grid">
            <article class="checkout-return-panel">
                <p class="checkout-return-label">Membership summary</p>
                <p class="checkout-return-strong">{{ $planName }}</p>
                <p class="checkout-return-meta">Member: {{ $memberName }}</p>
                @if ($memberEmail !== '')
                    <p class="checkout-return-meta">Email: {{ $memberEmail }}</p>
                @endif
                <p class="checkout-return-meta">Status: {{ $summaryStatus }}</p>
                @if ($intent->completed_at)
                    <p class="checkout-return-meta">{{ $completedLabel }}: {{ $intent->completed_at->format('D j M Y, g:ia') }}</p>
                @endif
            </article>

            <article class="checkout-return-panel">
                <p class="checkout-return-label">What happens next</p>
                <ul class="checkout-return-list">
                    @foreach ($nextSteps as $step)
                        <li>{{ $step }}</li>
                    @endforeach
                </ul>
            </article>
        </section>
    </section>
@endsection

@section('scripts')
    @if ($isPending)
        <script @cspNonce>
            (() => {
                const note = document.getElementById('checkout-return-refresh-note');
                if (!note) return;

                let remaining = 12;
                const updateMessage = () => {
                    note.textContent = `We will refresh this page in ${remaining} second${remaining === 1 ? '' : 's'}.`;
                };

                updateMessage();

                const timer = window.setInterval(() => {
                    remaining -= 1;
                    if (remaining <= 0) {
                        window.clearInterval(timer);
                        window.location.reload();
                        return;
                    }

                    updateMessage();
                }, 1000);
            })();
        </script>
    @endif
@endsection
