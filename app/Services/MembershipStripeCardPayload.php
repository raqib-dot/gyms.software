<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\Payment;
use App\Support\Geo\CountryLocales;
use App\Support\Payments\StripeMinorUnits;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * The card and Stripe auto-renewal details on the membership page.
 *
 * stored() only reads our own tables, so it can go in the page payload.
 * live() asks Stripe (card expiry, whether the card can be charged again,
 * the subscription and its latest invoice) and is loaded after the page.
 */
class MembershipStripeCardPayload
{
    /** @var array<int, Payment|null> */
    private array $latestPayments = [];

    public function __construct(private readonly StripeMemberBillingService $stripe)
    {
    }

    /**
     * The card we already know about: the one saved for renewals, else the
     * last card used on a Stripe payment for this membership.
     *
     * @return array{brand: string, last4: string, source: string, sourceLabel: string}|null
     */
    public function stored(Membership $membership): ?array
    {
        $profile = $this->profile($membership);
        $last4 = trim((string) data_get($profile?->metadata, 'card_last4', ''));
        if ($last4 !== '') {
            return [
                'brand' => $this->brandLabel((string) data_get($profile->metadata, 'card_brand', '')),
                'last4' => $last4,
                'source' => 'saved',
                'sourceLabel' => 'Saved for automatic renewals',
            ];
        }

        $payment = $this->latestStripePayment($membership);
        $last4 = trim((string) ($payment?->card_last_four ?: data_get($payment?->metadata, 'stripe_card_last4', '')));
        if ($payment && $last4 !== '') {
            return [
                'brand' => $this->brandLabel((string) ($payment->card_brand ?: data_get($payment->metadata, 'stripe_card_brand', ''))),
                'last4' => $last4,
                'source' => 'last_payment',
                'sourceLabel' => 'Used on '.optional($payment->processed_at ?? $payment->created_at)->format('M j, Y'),
            ];
        }

        return null;
    }

    /**
     * Whether there is anything at Stripe worth looking up for this membership.
     */
    public function hasStripeRecord(Membership $membership): bool
    {
        $profile = $this->profile($membership);

        return filled($profile?->provider_customer_id)
            || filled($profile?->provider_subscription_id)
            || $this->latestStripePayment($membership) !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function live(Membership $membership): array
    {
        $profile = $this->profile($membership);
        $cacheKey = implode(':', [
            'membership-stripe-card',
            $membership->id,
            $profile?->updated_at?->timestamp ?? 0,
            $this->latestStripePayment($membership)?->id ?? 0,
        ]);

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return $cached;
        }

        $result = $this->fetchLive($membership, $profile);
        // Only a clean answer is kept, so a Stripe outage is retried next load.
        if ($result['error'] === null) {
            Cache::put($cacheKey, $result, now()->addMinutes(5));
        }

        return $result;
    }

    /**
     * @return array<string, mixed>
     */
    private function fetchLive(Membership $membership, ?MemberBillingProfile $profile): array
    {
        $result = [
            'card' => null,
            'chargeable' => null,
            'subscription' => null,
            'notes' => [],
            'error' => null,
        ];

        $gym = $membership->gym;
        if (! $gym instanceof Gym || ! $this->stripe->isAvailableForGym($gym)) {
            $result['error'] = 'Stripe is not connected for this gym.';

            return $result;
        }

        try {
            $customerId = trim((string) ($profile?->provider_customer_id ?? ''));
            $subscriptionId = trim((string) ($profile?->provider_subscription_id ?? ''));
            $paymentMethod = null;

            if ($subscriptionId !== '') {
                $subscription = $this->stripe->retrieveForDisplay($gym, 'subscriptions', $subscriptionId, ['default_payment_method', 'latest_invoice']);
                $result['subscription'] = $this->subscriptionDetails($subscription, $membership);
                $customerId = $customerId !== '' ? $customerId : $this->idOf(data_get($subscription, 'customer'));
                $paymentMethod = $this->asObject(data_get($subscription, 'default_payment_method'));
            }

            $savedMethodId = trim((string) data_get($profile?->metadata, 'payment_method_id', ''));
            if (! $paymentMethod && $savedMethodId !== '') {
                $paymentMethod = $this->stripe->retrieveForDisplay($gym, 'paymentMethods', $savedMethodId);
            }

            if (! $paymentMethod && $customerId !== '') {
                $customer = $this->stripe->retrieveForDisplay($gym, 'customers', $customerId, ['invoice_settings.default_payment_method']);
                $paymentMethod = $this->asObject(data_get($customer, 'invoice_settings.default_payment_method'));
            }

            if ($paymentMethod) {
                $result['card'] = $this->cardDetails(data_get($paymentMethod, 'card'), data_get($paymentMethod, 'billing_details.name'));
                // A card Stripe can charge again must be attached to a customer.
                $result['chargeable'] = filled($this->idOf(data_get($paymentMethod, 'customer')));
            } else {
                $this->fillFromLastPayment($gym, $membership, $result);
            }
        } catch (\Throwable $e) {
            Log::warning('Could not read Stripe card details for the membership page', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
            $result['error'] = 'Stripe could not be reached: '.$e->getMessage();
        }

        if ($membership->auto_renew && $result['chargeable'] === false && $result['subscription'] === null) {
            $result['notes'][] = 'This card was not saved at Stripe, so it cannot be charged when the membership renews. '
                .'The member needs to save a card or set up Direct Debit.';
        }
        if (($result['card']['expired'] ?? false) && $membership->auto_renew) {
            $result['notes'][] = 'The card has expired. The next automatic renewal will fail unless the member updates it.';
        }

        return $result;
    }

    /**
     * No saved card or subscription: show the card from the last Stripe
     * payment, and whether Stripe kept it for later charges.
     *
     * @param  array<string, mixed>  $result
     */
    private function fillFromLastPayment(Gym $gym, Membership $membership, array &$result): void
    {
        $payment = $this->latestStripePayment($membership);
        if (! $payment) {
            return;
        }

        $intentId = trim((string) data_get($payment->metadata, 'stripe_payment_intent_id', ''));
        $providerId = trim((string) $payment->provider_payment_id);
        if ($intentId === '' && str_starts_with($providerId, 'pi_')) {
            $intentId = $providerId;
        }

        $intent = null;
        if ($intentId !== '') {
            $intent = $this->stripe->retrieveForDisplay($gym, 'paymentIntents', $intentId, ['payment_method', 'latest_charge']);
        } elseif (str_starts_with($providerId, 'cs_')) {
            $session = $this->stripe->retrieveForDisplay($gym, 'checkout.sessions', $providerId, ['payment_intent.payment_method', 'payment_intent.latest_charge']);
            $intent = $this->asObject(data_get($session, 'payment_intent'));
        }

        if (! $intent) {
            return;
        }

        $paymentMethod = $this->asObject(data_get($intent, 'payment_method'));
        $card = data_get($paymentMethod, 'card') ?: data_get($intent, 'latest_charge.payment_method_details.card');
        $result['card'] = $this->cardDetails($card, data_get($paymentMethod, 'billing_details.name'));
        $result['chargeable'] = filled($this->idOf(data_get($paymentMethod, 'customer')))
            && (string) data_get($intent, 'setup_future_usage', '') === 'off_session';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function cardDetails(mixed $card, mixed $holder): ?array
    {
        $last4 = trim((string) data_get($card, 'last4', ''));
        if ($last4 === '') {
            return null;
        }

        $expMonth = (int) data_get($card, 'exp_month', 0);
        $expYear = (int) data_get($card, 'exp_year', 0);
        $expired = $expMonth > 0 && $expYear > 0
            && Carbon::create($expYear, $expMonth, 1)->endOfMonth()->isPast();
        $wallet = (string) data_get($card, 'wallet.type', '');

        return [
            'brand' => $this->brandLabel((string) data_get($card, 'brand', '')),
            'last4' => $last4,
            'expiryLabel' => $expMonth > 0 && $expYear > 0 ? sprintf('%02d/%d', $expMonth, $expYear) : null,
            'expired' => $expired,
            'fundingLabel' => ucfirst((string) data_get($card, 'funding', '')) ?: null,
            'country' => strtoupper((string) data_get($card, 'country', '')) ?: null,
            'walletLabel' => $wallet !== '' ? ucwords(str_replace('_', ' ', $wallet)) : null,
            'holder' => trim((string) $holder) ?: null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function subscriptionDetails(object $subscription, Membership $membership): array
    {
        $status = (string) data_get($subscription, 'status', '');
        $item = data_get($subscription, 'items.data.0');
        // Newer Stripe API versions keep the period on the item.
        $periodEnd = data_get($item, 'current_period_end') ?? data_get($subscription, 'current_period_end');
        $cancelAt = data_get($subscription, 'cancel_at');
        $currency = (string) (data_get($item, 'price.currency') ?: $membership->currency ?: 'GBP');
        $unitAmount = data_get($item, 'price.unit_amount');
        $interval = (string) data_get($item, 'price.recurring.interval', '');
        $intervalCount = (int) data_get($item, 'price.recurring.interval_count', 1);

        $invoice = $this->asObject(data_get($subscription, 'latest_invoice'));
        $invoiceStatus = (string) data_get($invoice, 'status', '');
        $nextAttempt = data_get($invoice, 'next_payment_attempt');

        return [
            'status' => $status,
            'statusLabel' => ucwords(str_replace('_', ' ', $status)),
            'statusTone' => match ($status) {
                'active', 'trialing' => 'green',
                'past_due', 'incomplete', 'unpaid' => 'red',
                'paused' => 'amber',
                default => 'gray',
            },
            'renewsLabel' => $this->dateLabel($periodEnd),
            'cancelAtPeriodEnd' => (bool) data_get($subscription, 'cancel_at_period_end', false),
            'cancelAtLabel' => $this->dateLabel($cancelAt),
            'startedLabel' => $this->dateLabel(data_get($subscription, 'start_date')),
            'amountLabel' => $unitAmount !== null
                ? $this->stripeAmountLabel($unitAmount, $currency)
                    .($interval !== '' ? ' every '.($intervalCount > 1 ? $intervalCount.' '.$interval.'s' : $interval) : '')
                : null,
            'latestInvoice' => $invoice ? [
                'statusLabel' => ucfirst($invoiceStatus),
                'statusTone' => match ($invoiceStatus) {
                    'paid' => 'green',
                    'open' => 'amber',
                    'uncollectible' => 'red',
                    default => 'gray',
                },
                'amountLabel' => $this->stripeAmountLabel(
                    data_get($invoice, 'amount_due', 0),
                    (string) (data_get($invoice, 'currency') ?: $currency)
                ),
                'dateLabel' => $this->dateLabel(data_get($invoice, 'created')),
                'nextAttemptLabel' => $this->dateLabel($nextAttempt),
                'attempts' => (int) data_get($invoice, 'attempt_count', 0),
            ] : null,
        ];
    }

    /**
     * A Stripe amount as the member page shows it: 5,000 yen stays 5,000,
     * not 50.00.
     */
    private function stripeAmountLabel(mixed $minor, string $currency): string
    {
        return CountryLocales::currencySymbol($currency)
            .number_format(
                StripeMinorUnits::toAmount(is_numeric($minor) ? $minor : 0, $currency),
                StripeMinorUnits::isZeroDecimal($currency) ? 0 : 2
            );
    }

    private function profile(Membership $membership): ?MemberBillingProfile
    {
        return MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'stripe');
    }

    private function latestStripePayment(Membership $membership): ?Payment
    {
        if (! array_key_exists($membership->id, $this->latestPayments)) {
            $this->latestPayments[$membership->id] = Payment::query()
                ->where('membership_id', $membership->id)
                ->where('payment_provider', 'stripe')
                ->whereIn('status', ['succeeded', 'completed', 'paid'])
                ->latest('id')
                ->first();
        }

        return $this->latestPayments[$membership->id];
    }

    private function brandLabel(string $brand): string
    {
        return match (strtolower(trim($brand))) {
            '' => 'Card',
            'amex', 'american_express' => 'American Express',
            'mastercard' => 'Mastercard',
            'visa' => 'Visa',
            'unionpay' => 'UnionPay',
            'jcb' => 'JCB',
            default => ucwords(str_replace('_', ' ', $brand)),
        };
    }

    private function dateLabel(mixed $timestamp): ?string
    {
        return is_numeric($timestamp) && (int) $timestamp > 0
            ? Carbon::createFromTimestamp((int) $timestamp)->format('M j, Y')
            : null;
    }

    /** An expanded Stripe object, or null when Stripe only sent its id. */
    private function asObject(mixed $value): ?object
    {
        return is_object($value) ? $value : null;
    }

    private function idOf(mixed $value): string
    {
        return is_string($value) ? trim($value) : trim((string) data_get($value, 'id', ''));
    }
}
