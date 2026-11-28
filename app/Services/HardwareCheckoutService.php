<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\ShopOrder;
use App\Models\ShopOrderItem;
use App\Support\Payments\StripeMinorUnits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\Stripe;

/**
 * Takes card payment for a hardware order through Stripe Checkout on the
 * platform account.
 *
 * Orders live on the admin node, and so does this: a client node asks the
 * admin for the Checkout link and, when the owner comes back, asks it to
 * confirm the payment. The admin reads the session back from Stripe itself
 * rather than taking a client node's word that it was paid.
 */
class HardwareCheckoutService
{
    /**
     * Countries Stripe Checkout offers in its shipping address form.
     */
    public const SHIPPING_COUNTRIES = [
        'GB', 'IE', 'US', 'CA', 'AU', 'NZ',
        'DE', 'FR', 'NL', 'BE', 'ES', 'IT', 'PT', 'AT', 'DK', 'SE', 'NO', 'FI', 'PL',
    ];

    public function __construct(
        private readonly StripeBillingConfigService $stripeBillingConfig,
    ) {
    }

    /**
     * A Checkout link for this order. Any earlier link that is still open is
     * closed first, so the owner cannot pay the same order twice from two
     * tabs.
     */
    public function createCheckoutSession(ShopOrder $order, string $successUrl, string $cancelUrl): string
    {
        if ($order->isPaid()) {
            throw new \RuntimeException('This order has already been paid.');
        }

        if ((string) $order->status === ShopOrder::STATUS_CANCELLED) {
            throw new \RuntimeException('This order was cancelled and cannot be paid.');
        }

        $config = $this->stripeBillingConfig->resolveConfig();
        if (!$config['billing_enabled'] || $config['secret'] === '') {
            throw new \RuntimeException('Stripe billing is not configured.');
        }

        $order->loadMissing('items');
        if ($order->items->isEmpty()) {
            throw new \RuntimeException('This order has no items to pay for.');
        }

        Stripe::setApiKey($config['secret']);

        $this->expireOpenSession($order);

        $currency = strtolower((string) ($order->currency ?: 'GBP'));
        $gym = $order->gym_uuid ? Gym::query()->where('uuid', $order->gym_uuid)->first() : null;
        $customerId = trim((string) ($gym?->stripe_customer_id ?? ''));

        $params = [
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'line_items' => $order->items
                ->map(fn (ShopOrderItem $item): array => [
                    'quantity' => (int) $item->quantity,
                    'price_data' => [
                        'currency' => $currency,
                        'unit_amount' => StripeMinorUnits::fromAmount($item->unit_price, $currency),
                        'product_data' => array_filter([
                            'name' => (string) $item->product_name,
                            'description' => $item->sku ? 'SKU '.$item->sku : null,
                        ]),
                    ],
                ])
                ->values()
                ->all(),
            'shipping_address_collection' => [
                'allowed_countries' => self::SHIPPING_COUNTRIES,
            ],
            'client_reference_id' => (string) $order->order_number,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => [
                'hardware_order_uuid' => (string) $order->uuid,
                'hardware_order_number' => (string) $order->order_number,
                'gym_uuid' => (string) $order->gym_uuid,
            ],
            'payment_intent_data' => [
                'description' => 'Hardware order '.$order->order_number,
                'metadata' => [
                    'hardware_order_uuid' => (string) $order->uuid,
                    'hardware_order_number' => (string) $order->order_number,
                ],
            ],
        ];

        if ($customerId !== '') {
            $params['customer'] = $customerId;
        } elseif (trim((string) $order->owner_email) !== '') {
            $params['customer_email'] = trim((string) $order->owner_email);
        }

        $session = StripeCheckoutSession::create($params);

        $url = trim((string) ($session->url ?? ''));
        if ($url === '') {
            throw new \RuntimeException('Stripe did not return a Checkout link.');
        }

        $order->stripe_checkout_session_id = (string) $session->id;
        $order->save();

        return $url;
    }

    /**
     * The owner came back from Stripe. Read the session back and, if it is
     * paid, record the payment.
     */
    public function confirmPayment(ShopOrder $order, string $stripeSessionId): ShopOrder
    {
        $stripeSessionId = trim($stripeSessionId);
        if ($stripeSessionId === '') {
            throw new \RuntimeException('Missing Stripe session reference.');
        }

        if ($order->isPaid()) {
            return $order;
        }

        $config = $this->stripeBillingConfig->resolveConfig();
        if ($config['secret'] === '') {
            throw new \RuntimeException('Stripe billing is not configured.');
        }

        Stripe::setApiKey($config['secret']);
        $session = StripeCheckoutSession::retrieve($stripeSessionId);

        if (!$this->sessionBelongsTo($session, $order)) {
            throw new \RuntimeException('This Stripe session is not for this order.');
        }

        if ((string) data_get($session, 'payment_status', '') !== 'paid') {
            throw new \RuntimeException('Stripe has not confirmed this payment yet.');
        }

        return $this->markPaid($order, $session);
    }

    /**
     * Record a paid Checkout session against its order. The owner's return
     * and Stripe's webhook both land here; whichever is second finds the
     * order already paid and changes nothing.
     */
    public function markPaid(ShopOrder $order, object $session): ShopOrder
    {
        return DB::transaction(function () use ($order, $session): ShopOrder {
            /** @var ShopOrder $locked */
            $locked = ShopOrder::query()->whereKey($order->id)->lockForUpdate()->firstOrFail();

            if ($locked->isPaid()) {
                return $locked->load('items');
            }

            $paymentIntent = data_get($session, 'payment_intent');
            $paymentIntentId = is_object($paymentIntent) ? data_get($paymentIntent, 'id') : $paymentIntent;

            $locked->payment_status = ShopOrder::PAYMENT_PAID;
            $locked->paid_at = now();
            $locked->stripe_checkout_session_id = (string) (data_get($session, 'id') ?: $locked->stripe_checkout_session_id);
            $locked->stripe_payment_intent_id = $paymentIntentId ? (string) $paymentIntentId : null;

            $shipping = $this->shippingFromSession($session);
            if ($shipping !== null) {
                $locked->shipping_address = $shipping;
            }

            $locked->save();

            Log::info('Hardware order paid through Stripe Checkout', [
                'order_number' => $locked->order_number,
                'session_id' => $locked->stripe_checkout_session_id,
            ]);

            return $locked->load('items');
        });
    }

    public function sessionBelongsTo(object $session, ShopOrder $order): bool
    {
        $uuid = trim((string) data_get($session, 'metadata.hardware_order_uuid', ''));

        return $uuid !== '' && hash_equals((string) $order->uuid, $uuid);
    }

    private function expireOpenSession(ShopOrder $order): void
    {
        $previous = trim((string) $order->stripe_checkout_session_id);
        if ($previous === '') {
            return;
        }

        try {
            $session = StripeCheckoutSession::retrieve($previous);
            if ((string) data_get($session, 'status', '') === 'open') {
                $session->expire();
            }
        } catch (\Throwable $e) {
            // A link that cannot be read or closed is left to run out on its
            // own; the order is locked once the first payment lands.
            Log::info('Could not expire earlier hardware Checkout session', [
                'order_number' => $order->order_number,
                'session_id' => $previous,
                'message' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @return array{name: string|null, address: array<string, string|null>}|null
     */
    private function shippingFromSession(object $session): ?array
    {
        // Newer API versions put it under collected_information; older ones
        // report shipping_details at the top level.
        $details = data_get($session, 'collected_information.shipping_details')
            ?? data_get($session, 'shipping_details');

        if ($details === null) {
            return null;
        }

        $address = data_get($details, 'address');
        $toArray = static fn ($value): array => is_object($value) && method_exists($value, 'toArray')
            ? $value->toArray()
            : (is_array($value) ? $value : (array) $value);

        $addressArray = $toArray($address);

        return [
            'name' => data_get($details, 'name') !== null ? (string) data_get($details, 'name') : null,
            'address' => [
                'line1' => isset($addressArray['line1']) ? (string) $addressArray['line1'] : null,
                'line2' => isset($addressArray['line2']) ? (string) $addressArray['line2'] : null,
                'city' => isset($addressArray['city']) ? (string) $addressArray['city'] : null,
                'state' => isset($addressArray['state']) ? (string) $addressArray['state'] : null,
                'postal_code' => isset($addressArray['postal_code']) ? (string) $addressArray['postal_code'] : null,
                'country' => isset($addressArray['country']) ? (string) $addressArray['country'] : null,
            ],
        ];
    }
}
