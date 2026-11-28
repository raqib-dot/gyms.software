<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymSmsAddon;
use App\Models\SmsTopupProduct;
use App\Support\Billing\PlatformGymLocator;
use Illuminate\Support\Facades\DB;
use Stripe\Stripe;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\SubscriptionItem as StripeSubscriptionItem;

class SmsBillingService
{
    public function __construct(
        protected StripeBillingConfigService $stripeBillingConfig,
        protected SmsAddonService $smsAddonService,
    ) {
    }

    public function addNumberSubscriptionItem(Gym $gym, string $stripePriceId): string
    {
        $config = $this->stripeBillingConfig->resolveConfig();
        if (!$config['billing_enabled'] || $config['secret'] === '') {
            throw new \RuntimeException('Stripe billing is not configured.');
        }

        if (!is_string($gym->stripe_subscription_id) || trim($gym->stripe_subscription_id) === '') {
            throw new \RuntimeException('Gym does not have an active Stripe subscription.');
        }

        Stripe::setApiKey($config['secret']);

        $item = StripeSubscriptionItem::create([
            'subscription' => (string) $gym->stripe_subscription_id,
            'price' => $stripePriceId,
            'quantity' => 1,
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'addon' => 'sms_number',
            ],
        ]);

        return (string) ($item->id ?? '');
    }

    /**
     * Take the monthly number charge off the gym's subscription. Stripe
     * credits the unused part of the current period. The caller clears the
     * item id on the add-on once this returns.
     */
    public function removeNumberSubscriptionItem(GymSmsAddon $addon): void
    {
        $itemId = trim((string) $addon->stripe_subscription_item_id);
        if ($itemId === '') {
            return;
        }

        $config = $this->stripeBillingConfig->resolveConfig();
        if ($config['secret'] === '') {
            throw new \RuntimeException('Stripe billing is not configured.');
        }

        Stripe::setApiKey($config['secret']);

        try {
            StripeSubscriptionItem::retrieve($itemId)->delete();
        } catch (\Stripe\Exception\InvalidRequestException $e) {
            // Already deleted in Stripe, so there is nothing left to bill.
            if ($e->getStripeCode() !== 'resource_missing') {
                throw $e;
            }
        }
    }

    public function createTopUpCheckoutSession(Gym $gym, SmsTopupProduct $product): string
    {
        $config = $this->stripeBillingConfig->resolveConfig();
        if (!$config['billing_enabled'] || $config['secret'] === '') {
            throw new \RuntimeException('Stripe billing is not configured.');
        }

        if (trim((string) $product->stripe_price_id) === '') {
            throw new \RuntimeException('SMS top-up product is not connected to Stripe.');
        }

        Stripe::setApiKey($config['secret']);

        $session = StripeCheckoutSession::create([
            'customer' => $gym->stripe_customer_id ?: null,
            'payment_method_types' => ['card'],
            'line_items' => [[
                'price' => (string) $product->stripe_price_id,
                'quantity' => 1,
            ]],
            'mode' => 'payment',
            'success_url' => route('addons.sms.topup.success') . '?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('addons.sms.topup.show'),
            'metadata' => [
                'gym_id' => (string) $gym->id,
                // Gym ids differ between nodes; the uuid is the same on all of
                // them. The webhook uses it to credit only this exact gym.
                'gym_uuid' => (string) $gym->uuid,
                'sms_topup_product_id' => (string) $product->id,
            ],
        ]);

        return (string) ($session->url ?? '');
    }

    /**
     * The gym a paid top-up session should be credited to by Stripe's
     * webhook on this node, or null when this node must not credit it.
     *
     * The session names the gym by its id on the node that sold the credit,
     * and the webhook can land on a different node, where the same id may be
     * another gym. So credit only a gym this node hosts whose uuid matches.
     * When null, the admin node passes the event to the node that hosts the
     * gym, and the success page there adds the credit if the owner comes back.
     *
     * $forwardedGymUuid is set when the admin node passed the event here: the
     * gym it matched the event to, which it says this node hosts.
     */
    public function gymForTopUpWebhook(object $session, ?string $forwardedGymUuid = null): ?Gym
    {
        $gymId = (int) data_get($session, 'metadata.gym_id', 0);
        $gym = $gymId > 0 ? Gym::query()->find($gymId) : null;
        if (!$gym instanceof Gym) {
            return null;
        }

        // A gym that moved to its own node leaves a copy here. Its SMS
        // balance lives on that node.
        if (!Gym::query()->hostedOnThisNode()->whereKey($gym->id)->exists()
            && !$this->isPlacedHereByAdmin($gym, $session, $forwardedGymUuid)) {
            return null;
        }

        $gymUuid = trim((string) data_get($session, 'metadata.gym_uuid', ''));
        if ($gymUuid !== '') {
            return hash_equals((string) $gym->uuid, $gymUuid) ? $gym : null;
        }

        // Sessions sold before the uuid was added carry only the id. Trust it
        // when the session's Stripe customer is this gym's, or when there is
        // no other node whose gym ids could clash with ours.
        $customer = data_get($session, 'customer');
        $customerId = trim((string) (is_object($customer) ? data_get($customer, 'id', '') : $customer));
        if ($customerId !== '' && $customerId === trim((string) $gym->stripe_customer_id)) {
            return $gym;
        }

        return PlatformGymLocator::isOnlyNode() ? $gym : null;
    }

    /**
     * Whether the admin node passed this top-up here for this exact gym, and
     * the gym's own row places it on this node. A client node only counts a
     * gym as its own once the admin's next heartbeat lists it, so a gym just
     * placed here was skipped: the event was answered, the admin never sent
     * it again, and the owner paid for credit that was never added.
     */
    private function isPlacedHereByAdmin(Gym $gym, object $session, ?string $forwardedGymUuid): bool
    {
        $forwardedGymUuid = trim((string) $forwardedGymUuid);
        $sessionGymUuid = trim((string) data_get($session, 'metadata.gym_uuid', ''));
        if ($forwardedGymUuid === '' || $sessionGymUuid === '' || !hash_equals($sessionGymUuid, $forwardedGymUuid)) {
            return false;
        }

        $placed = PlatformGymLocator::gymPlacedHereByUuid($forwardedGymUuid);

        return $placed instanceof Gym && (int) $placed->id === (int) $gym->id;
    }

    public function handleTopUpSuccess(string $stripeSessionId): GymSmsAddon
    {
        $config = $this->stripeBillingConfig->resolveConfig();
        if ($config['secret'] === '') {
            throw new \RuntimeException('Stripe billing is not configured.');
        }

        Stripe::setApiKey($config['secret']);
        $session = StripeCheckoutSession::retrieve($stripeSessionId);

        return $this->creditPaidTopUpSession($session, $stripeSessionId);
    }

    /**
     * Add the credit a paid top-up Checkout session bought.
     *
     * Two things call this: the owner's browser coming back to the success
     * page, and Stripe's checkout.session.completed webhook. The webhook is
     * there for owners who pay and never come back (closed tab, lost signal),
     * who would otherwise be charged for credit they never get. Whichever
     * arrives second finds the session id already in the ledger and adds
     * nothing.
     */
    public function creditPaidTopUpSession(object $session, ?string $stripeSessionId = null): GymSmsAddon
    {
        $stripeSessionId = trim((string) ($stripeSessionId ?? data_get($session, 'id', '')));
        if ($stripeSessionId === '') {
            throw new \RuntimeException('Stripe top-up session has no id.');
        }

        if (data_get($session, 'payment_status') !== 'paid') {
            throw new \RuntimeException('Stripe top-up session is not paid.');
        }

        $gymId = (int) data_get($session, 'metadata.gym_id', 0);
        $productId = (int) data_get($session, 'metadata.sms_topup_product_id', 0);

        $gym = Gym::query()->findOrFail($gymId);
        // Not limited to active products: this session is already paid for,
        // and switching a product off afterwards must not keep the credit
        // from the gym that bought it. Checkout only sells active products.
        $product = SmsTopupProduct::query()->findOrFail($productId);

        $addon = GymSmsAddon::query()->firstOrCreate(
            ['gym_id' => $gym->id],
            [
                'status' => 'inactive',
                'provisioning_status' => 'none',
                'credit_balance_pence' => 0,
            ]
        );

        // The webhook and the owner's return can land at the same moment.
        // Holding the gym's SMS row while applyTopUp checks the ledger makes
        // the second one wait, then find the first one's ledger row.
        DB::connection($addon->getConnectionName())->transaction(function () use ($addon, $product, $stripeSessionId): void {
            GymSmsAddon::query()->whereKey($addon->id)->lockForUpdate()->first();

            $this->smsAddonService->applyTopUp($addon, (int) $product->credit_amount_pence, $stripeSessionId);
        });

        return $addon->fresh();
    }
}
