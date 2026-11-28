<?php

namespace App\Support\MemberPortal;

use App\Models\ClassBooking;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use App\Notifications\MemberSupportCaseRepliedNotification;
use App\Notifications\MemberSupportCaseStatusChangedNotification;
use App\Services\MembershipBillingStateService;
use App\Services\QrCodeService;
use App\Services\StripeMemberBillingService;
use App\Support\Payments\PaymentMethodAvailabilityService;
use App\Support\Payments\PaymentSurface;
use App\Support\MemberQrPayload;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class MemberPortalViewModelBuilder
{
    public function __construct(
        private readonly QrCodeService $qrCodeService,
        private readonly PaymentMethodAvailabilityService $paymentAvailability,
    ) {}

    public function dashboard(User $member): array
    {
        $payload = $this->base($member);
        $payload['page'] = [
            'heading' => 'Member Area',
        ];

        return $payload;
    }

    public function visits(User $member): array
    {
        $payload = $this->base($member);
        $payload['page'] = [
            'heading' => 'Visit history',
        ];

        return $payload;
    }

    public function billing(User $member): array
    {
        $payload = $this->base($member);
        $payload['page'] = [
            'heading' => 'Billing & membership',
        ];
        $payload['payment_history'] = $member->payments()
            ->orderByDesc('processed_at')
            ->orderByDesc('scheduled_date')
            ->orderByDesc('id')
            ->paginate(12, ['*'], 'payments_page')
            ->through(fn (Payment $payment) => $this->mapPayment($payment));
        $payload['billing'] = $this->buildBillingSummary($member, $payload);

        return $payload;
    }

    /**
     * The charge for the missed period that is already with the bank or
     * card provider (the nightly retry of a failed Direct Debit, or a card
     * payment still processing), or null.
     *
     * The membership stays past due until that charge clears, which takes a
     * few working days. Pay now in that time charged the member a second
     * time: withdrawing a Direct Debit does nothing once GoCardless has sent
     * it to the bank, so both were collected. A failed payment still open
     * wins over a later period's charge on its way, as it does for Pay now.
     */
    public function paymentOnItsWay(Membership $membership): ?Payment
    {
        $open = app(MembershipBillingStateService::class)->latestOpenRecurringPayment($membership);

        if (!$open instanceof Payment
            || !in_array($open->status, ['pending', 'processing'], true)
            || trim((string) $open->provider_payment_id) === '') {
            return null;
        }

        return $open;
    }

    public function profile(User $member): array
    {
        $payload = $this->base($member);
        $payload['page'] = [
            'heading' => 'Profile details',
        ];
        $payload['profile'] = [
            'name' => $member->name,
            'email' => $member->email,
            'phone' => $member->phone,
            'address_line_1' => $member->address_line_1,
            'address_line_2' => $member->address_line_2,
            'city' => $member->city,
            'county' => $member->county,
            'postcode' => $member->postcode,
            'country' => $member->country,
            'emergency_contact_name' => $member->emergency_contact_name,
            'emergency_contact_phone' => $member->emergency_contact_phone,
            'emergency_contact_relationship' => $member->emergency_contact_relationship,
            'member_number' => $member->member_number,
        ];

        return $payload;
    }

    public function bookings(User $member): array
    {
        // Booking data for this page lives in MemberBookingsPayload; the
        // builder only supplies the shared base payload.
        $payload = $this->base($member);
        $payload['page'] = [
            'heading' => 'Class bookings',
        ];

        return $payload;
    }

    public function classes(User $member): array
    {
        // Session data for this page now lives in MemberClassesPayload; the
        // builder only supplies the shared base payload.
        $payload = $this->base($member);
        $payload['page'] = [
            'heading' => 'Book a class',
        ];

        return $payload;
    }

    public function card(User $member): array
    {
        $payload = $this->base($member);
        $payload['page'] = [
            'heading' => 'Membership card',
        ];

        return $payload;
    }

    public function support(User $member): array
    {
        $payload = $this->base($member);
        $payload['page'] = [
            'heading' => 'Support cases',
        ];

        return $payload;
    }

    /**
     * @return array<string, mixed>
     */
    private function base(User $member): array
    {
        $member->loadMissing('gym');

        $gym = $member->gym;
        $membership = $member->activeMembership()
            ->with('membershipPlan')
            ->first();
        $billingProfile = MemberBillingProfile::findForGymMember($member->gym_id, $member->id);
        // A recurring plan bought on the gym's website is billed by a Stripe
        // subscription. The Direct Debit profile above knows nothing of it.
        $cardSubscriptionLive = app(StripeMemberBillingService::class)
            ->liveSubscriptionProfile((int) $member->gym_id, (int) $member->id) !== null;
        $gocardlessConnection = GymPaymentConnection::findForGym($member->gym_id, 'gocardless', 'connected');
        $gocardlessAvailable = $gym !== null
            ? $this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::MEMBER_PORTAL, 'gocardless')
            : false;
        $memberPortalPaymentMethods = $this->memberPortalPaymentMethods($gym instanceof Gym ? $gym : null);

        $hasActiveMembership = $membership instanceof Membership;

        if (!$membership instanceof Membership) {
            $membership = $member->latestMembership()
                ->with('membershipPlan')
                ->first();
        }

        $recentVisits = $member->checkIns()
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(fn (CheckIn $checkIn) => $this->mapVisit($checkIn))
            ->values();

        $recentPayments = $member->payments()
            ->orderByDesc('processed_at')
            ->orderByDesc('scheduled_date')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(fn (Payment $payment) => $this->mapPayment($payment))
            ->values();

        $classesEnabled = (bool) ($gym?->hasFeature('classes') ?? false);
        $upcomingBookings = $classesEnabled
            ? $this->upcomingBookings($member)
            : collect();
        $memberSupportUnreadCount = $member->unreadNotifications()
            ->whereIn('type', [
                MemberSupportCaseRepliedNotification::class,
                MemberSupportCaseStatusChangedNotification::class,
            ])
            ->count();

        $qrPayload = MemberQrPayload::build((int) $member->id, (int) $member->gym_id);
        $revealedPin = $member->revealed_pin;
        $appleWalletPassUrl = $this->configuredWalletUrl('services.member_wallet.apple.pass_url');
        $googleWalletPassUrl = $this->configuredWalletUrl('services.member_wallet.google.pass_url');
        $walletSettingsPath = $this->configuredWalletPath('services.member_wallet.settings.path');

        return [
            'gym' => [
                'id' => $gym?->id,
                'name' => $gym?->name ?? 'Gym',
            ],
            'member' => [
                'id' => $member->id,
                'name' => $member->name,
                'first_name' => $member->first_name,
                'email' => $member->email,
                'member_number' => $member->member_number,
            ],
            'membership' => [
                'id' => $membership?->id,
                'status' => $membership?->status,
                'plan_id' => $membership?->membershipPlan?->id,
                'plan_name' => $membership?->membershipPlan?->name,
                'plan_price' => $membership?->membershipPlan?->price,
                'plan_currency' => $membership?->membershipPlan?->currency,
                'plan_formatted_price' => $membership?->membershipPlan?->formatted_price,
                'plan_billing_description' => $membership?->membershipPlan?->billing_description,
                'start_date' => $membership?->start_date,
                'end_date' => $membership?->end_date,
                'next_billing_date' => $this->nextDueDate($membership),
                'auto_renew' => (bool) ($membership?->auto_renew ?? false),
                'payment_method' => $membership?->payment_method,
                'direct_debit_switch_block' => $membership?->directDebitSwitchBlock(),
            ],
            'qr' => [
                'payload' => $qrPayload,
                'svg' => $this->qrCodeService->svg($qrPayload, 192, 1),
            ],
            'pin' => [
                'is_set' => filled($member->pin_code),
                'display' => filled($member->pin_code) ? '•••••' : 'Not set',
                'can_reveal' => is_string($revealedPin) && $revealedPin !== '',
                'value' => $revealedPin,
            ],
            'wallet' => [
                'apple' => [
                    'label' => 'Add to Apple Wallet',
                    'is_available' => (bool) config('services.member_wallet.apple.enabled', false) && $appleWalletPassUrl !== null,
                    'pass_url' => $appleWalletPassUrl,
                ],
                'google' => [
                    'label' => 'Add to Google Wallet',
                    'is_available' => (bool) config('services.member_wallet.google.enabled', false) && $googleWalletPassUrl !== null,
                    'pass_url' => $googleWalletPassUrl,
                ],
                'settings' => [
                    'label' => 'Wallet settings',
                    'is_available' => (bool) config('services.member_wallet.settings.enabled', false) && $walletSettingsPath !== null,
                    'path' => $walletSettingsPath,
                    'placeholder_copy' => 'Wallet setup coming soon',
                ],
            ],
            'recent_visits' => $recentVisits->all(),
            'recent_payments' => $recentPayments->all(),
            'upcoming_bookings' => $upcomingBookings->all(),
            'flags' => [
                'has_active_membership' => $hasActiveMembership,
                'classes_enabled' => $classesEnabled,
                'show_bookings_nav' => $classesEnabled,
                'has_visits' => $recentVisits->isNotEmpty(),
                'has_payments' => $recentPayments->isNotEmpty(),
                'has_bookings' => $upcomingBookings->isNotEmpty(),
            ],
            'gocardless' => [
                'is_connected' => $gocardlessConnection !== null,
                'is_available' => $gocardlessAvailable,
            ],
            'payment_methods' => $memberPortalPaymentMethods,
            'billing_profile' => [
                'payment_mode' => $billingProfile?->payment_mode,
                'mandate_status' => $billingProfile?->mandate_status,
                'mandate_reference' => $billingProfile?->provider_mandate_id,
                'subscription_status' => $billingProfile?->subscription_status,
                'next_billing_date' => $billingProfile?->next_billing_date,
                'action_required' => (bool) ($billingProfile?->action_required ?? false),
                'action_reason' => $billingProfile?->action_reason,
            ],
            'card_subscription' => [
                'is_live' => $cardSubscriptionLive,
            ],
            'support' => [
                'unread_count' => $memberSupportUnreadCount,
            ],
        ];
    }

    private function configuredWalletUrl(string $configKey): ?string
    {
        $value = trim((string) config($configKey, ''));

        return $value !== '' ? $value : null;
    }

    private function configuredWalletPath(string $configKey): ?string
    {
        $value = trim((string) config($configKey, ''));

        if ($value === '') {
            return null;
        }

        if (str_starts_with($value, 'http://') || str_starts_with($value, 'https://')) {
            return $value;
        }

        return '/' . ltrim($value, '/');
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function buildBillingSummary(User $member, array $payload): array
    {
        $membershipStatus = strtolower(trim((string) data_get($payload, 'membership.status', '')));
        $hasMembership = (int) data_get($payload, 'membership.id', 0) > 0;
        $paymentMethod = strtolower(trim((string) data_get($payload, 'membership.payment_method', '')));
        $profileNextBillingDate = data_get($payload, 'billing_profile.next_billing_date');
        $membershipNextBillingDate = data_get($payload, 'membership.next_billing_date');
        $mandateStatus = trim((string) data_get($payload, 'billing_profile.mandate_status', ''));
        $subscriptionStatus = trim((string) data_get($payload, 'billing_profile.subscription_status', ''));
        $subscriptionStatusNormalized = strtolower($subscriptionStatus);
        // With no Direct Debit subscription collecting, the profile's date
        // is a copy of the membership's next billing date, which is the
        // stale one for a member who pays at the gym.
        $profileDateIsStale = $hasMembership
            && !(bool) data_get($payload, 'membership.auto_renew', false)
            && in_array($subscriptionStatusNormalized, ['', 'cancelled', 'expired', 'finished'], true);
        $nextBillingDate = $this->normalizeBillingDate(
            ($profileDateIsStale ? null : $profileNextBillingDate) ?: $membershipNextBillingDate
        );
        $actionRequired = (bool) data_get($payload, 'billing_profile.action_required', false);
        $gocardlessAvailable = (bool) data_get($payload, 'gocardless.is_available', false);
        $cardSubscriptionLive = (bool) data_get($payload, 'card_subscription.is_live', false);
        $switchBlock = data_get($payload, 'membership.direct_debit_switch_block');

        // Nothing is due while a membership is paused. Its due date is left
        // where it was when the pause started, so once that passed the page
        // called a member on a freeze overdue and pushed them to pay, which
        // charged them and ended the freeze.
        $isPaused = $membershipStatus === strtolower(Membership::STATUS_PAUSED);
        if ($isPaused) {
            $nextBillingDate = null;
        }

        $isOverdue = $nextBillingDate instanceof Carbon
            ? $nextBillingDate->copy()->startOfDay()->lt(today())
            : false;
        // A Stripe subscription collects by itself too, so a member on one
        // is not asked to pay here as if nothing were scheduled.
        $subscriptionIsScheduled = $cardSubscriptionLive || ($subscriptionStatusNormalized !== ''
            && !in_array($subscriptionStatusNormalized, ['cancelled', 'expired', 'finished'], true));
        $isOverdueWithoutSchedule = $isOverdue && !$subscriptionIsScheduled;
        $needsRenewalPayment = in_array($membershipStatus, [
            strtolower(Membership::STATUS_EXPIRED),
            strtolower(Membership::STATUS_PENDING),
        ], true) || $isOverdueWithoutSchedule;
        $needsMandateSetup = $paymentMethod !== 'direct_debit'
            || $mandateStatus === ''
            || $actionRequired;
        $actionRequiredForDisplay = $actionRequired || $isOverdueWithoutSchedule;
        $showSetupCta = $gocardlessAvailable && $hasMembership;
        $setupButtonLabel = 'Manage billing setup';

        if (!$gocardlessAvailable) {
            $setupState = 'unavailable';
            $setupCopy = 'Direct Debit setup is not available right now.';
            $setupButtonLabel = '';
            $showSetupCta = false;
        } elseif (!$hasMembership) {
            $setupState = 'no_membership';
            $setupCopy = 'We could not find a membership package on this account yet.';
            $setupButtonLabel = '';
            $showSetupCta = false;
        } elseif ($isPaused) {
            // Restarting a paused membership is for the gym to do: it
            // records the pause days used and restarts billing properly.
            $setupState = 'paused';
            $setupCopy = 'Your membership is paused.';
            $setupButtonLabel = '';
            $showSetupCta = false;
        } elseif ($cardSubscriptionLive) {
            // Stripe keeps charging the card. A Direct Debit set up on top
            // would charge the member a second time every period.
            $setupState = 'card_subscription';
            $setupCopy = 'Your membership renews automatically by card.';
            $setupButtonLabel = '';
            $showSetupCta = false;
        } elseif ($switchBlock === 'unpaid') {
            // Setting up Direct Debit takes nothing today, so it is not how
            // a membership waiting to be paid for at reception starts.
            $setupState = 'unpaid';
            $setupCopy = 'Your membership has not been paid for yet. Pay at reception to start it.';
            $setupButtonLabel = '';
            $showSetupCta = false;
        } elseif ($switchBlock !== null) {
            // Cancelled by the gym, now or at the end of the period. The
            // switch would bring it back, so the member asks at reception.
            $setupState = 'cancelled';
            $setupCopy = 'Your membership has been cancelled. Ask at reception if you want to keep it.';
            $setupButtonLabel = '';
            $showSetupCta = false;
        } elseif ($needsRenewalPayment) {
            $setupState = 'renewal_payment';
            $setupCopy = 'Complete secure payment to reactivate your membership package.';
            $setupButtonLabel = 'Make payment';
        } elseif ($needsMandateSetup) {
            $setupState = 'mandate_setup';
            $setupCopy = 'Set up your GoCardless Direct Debit mandate';
            $setupButtonLabel = 'Switch to Direct Debit';
        } else {
            $setupState = 'healthy';
            $setupCopy = 'Your GoCardless billing setup is active.';
            $setupButtonLabel = 'Manage billing setup';
        }

        return [
            'setup_state' => $setupState,
            'payment_method_label' => match ($paymentMethod) {
                'direct_debit' => 'Direct Debit',
                'bank_transfer' => 'Bank transfer',
                'cash' => 'Cash',
                default => 'Card / manual billing',
            },
            'next_billing_date' => $nextBillingDate,
            'mandate_status' => $mandateStatus !== '' ? ucfirst(str_replace('_', ' ', $mandateStatus)) : 'Not set',
            'subscription_status' => $subscriptionStatus !== '' ? ucfirst(str_replace('_', ' ', $subscriptionStatus)) : 'Not scheduled',
            'action_required' => $actionRequiredForDisplay,
            'action_reason' => data_get($payload, 'billing_profile.action_reason'),
            'show_setup_cta' => $showSetupCta,
            'gocardless_available' => $gocardlessAvailable,
            'available_payment_methods' => data_get($payload, 'payment_methods', []),
            'setup_path' => route('member.billing.setup.show', absolute: false),
            'setup_copy' => $setupCopy,
            'setup_button_label' => $setupButtonLabel,
        ];
    }

    /**
     * The day the next payment is due. A membership paid at the gym is paid
     * up to its end date: its next billing date stays where it was on the
     * day it was sold, so from the second period on it told a member who
     * had paid at the till that they were overdue.
     *
     * The end date is only a due date while the membership is running and
     * staying. Cancelled at the end of the period, cancelled or expired, the
     * end date is the day it stops: nothing more is due, and an expired one
     * is asked to pay by its status.
     */
    private function nextDueDate(?Membership $membership): ?Carbon
    {
        if (!$membership instanceof Membership) {
            return null;
        }

        if ($membership->auto_renew) {
            return $membership->next_billing_date;
        }

        if (!$membership->isActive() || $membership->hasScheduledCancellation()) {
            return null;
        }

        return $membership->end_date;
    }

    private function normalizeBillingDate(mixed $value): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value;
        }

        $normalized = trim((string) $value);
        if ($normalized === '') {
            return null;
        }

        try {
            return Carbon::parse($normalized)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function memberPortalPaymentMethods(?Gym $gym): array
    {
        if (!$gym) {
            return [];
        }

        $methods = [];

        if ($this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::MEMBER_PORTAL, 'gocardless')) {
            $methods[] = [
                'key' => 'gocardless',
                'label' => 'GoCardless',
                'description' => 'Direct Debit mandate setup and recurring billing.',
                'checkout_supported' => true,
                'path_hint' => route('member.billing.setup.show', absolute: false),
            ];
        }

        if ($this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::MEMBER_PORTAL, 'stripe')) {
            $methods[] = [
                'key' => 'stripe',
                'label' => 'Card (Stripe)',
                'description' => 'Card payments through Stripe checkout.',
                'checkout_supported' => false,
                'path_hint' => '/member/billing',
            ];
        }

        if ($this->paymentAvailability->methodIsAvailable($gym, PaymentSurface::MEMBER_PORTAL, 'paypal')) {
            $methods[] = [
                'key' => 'paypal',
                'label' => 'PayPal',
                'description' => 'PayPal is enabled for this gym on remote member surfaces.',
                'checkout_supported' => false,
                'path_hint' => '/member/billing',
            ];
        }

        return $methods;
    }

    private function mapVisit(CheckIn $checkIn): array
    {
        return [
            'checked_in_at' => $checkIn->checked_in_at,
            'location' => $checkIn->location,
            'method' => $checkIn->check_in_method,
            'status' => $checkIn->status,
        ];
    }

    private function mapPayment(Payment $payment): array
    {
        return [
            'amount' => $payment->amount,
            'currency' => $payment->currency,
            'status' => $payment->status,
            'processed_at' => $payment->processed_at,
            'scheduled_date' => $payment->scheduled_date,
        ];
    }

    /**
     * @return Collection<int, array<string, mixed>>
     */
    private function upcomingBookings(User $member, int $limit = 3): Collection
    {
        return $member->classBookings()
            ->whereNotIn('status', ['cancelled'])
            ->with(['classSchedule.gymClass'])
            ->get()
            ->filter(function (ClassBooking $booking) {
                return $booking->classSchedule !== null
                    && $booking->classSchedule->starts_at !== null
                    && $booking->classSchedule->starts_at->greaterThanOrEqualTo(now());
            })
            ->sortBy(fn (ClassBooking $booking) => $booking->classSchedule?->starts_at?->timestamp ?? PHP_INT_MAX)
            ->take($limit)
            ->values()
            ->map(fn (ClassBooking $booking) => $this->mapBooking($booking));
    }

    private function mapBooking(ClassBooking $booking): array
    {
        return [
            'id' => $booking->id,
            'status' => $booking->status,
            'class_name' => $booking->classSchedule?->gymClass?->name ?? 'Class',
            'starts_at' => $booking->classSchedule?->starts_at,
            'location' => $booking->classSchedule?->location,
            'can_cancel' => $booking->classSchedule !== null && $booking->canCancel(),
        ];
    }

}
