<?php

namespace App\Support\Billing;

/**
 * The Stripe operations the platform:sync-stripe-catalogue command needs,
 * behind a thin interface so the command (and its tests) never have to touch
 * the Stripe SDK directly. The production implementation is
 * {@see StripePlatformCatalogueGateway}.
 */
interface PlatformCatalogueStripeGateway
{
    /**
     * The active price carrying this lookup key, or null when the platform
     * account has none. Lookup keys are how re-runs after a partial failure
     * reuse the price a previous run already created; the amount, currency
     * and interval let the caller check the price still matches the catalogue
     * before reusing it.
     *
     * `unit_amount` is in minor units (0 when Stripe holds no flat amount for
     * the price), `currency` is the ISO code in whatever case Stripe returns,
     * and `interval` is 'month' or 'year' ('' for a one-off price).
     *
     * @return array{id: string, unit_amount: int, currency: string, interval: string}|null
     */
    public function findPriceByLookupKey(string $lookupKey): ?array;

    /**
     * The id of the active Stripe product tagged for this catalogue entry
     * (metadata platform=gyms.software, catalogue=package|addon and
     * platform_code / platform_key = $code), or null when absent.
     *
     * @param  string  $catalogue  'package' or 'addon'
     */
    public function findProductId(string $catalogue, string $code): ?string;

    /**
     * Create the Stripe product for a catalogue entry and return its id.
     *
     * @param  string  $catalogue  'package' or 'addon'
     */
    public function createProduct(string $name, string $catalogue, string $code): string;

    /**
     * Create a recurring price and return its id.
     *
     * @param  string  $currency  ISO code, any case (sent to Stripe lowercase)
     * @param  int  $unitAmountMinor  amount in the currency's minor units
     * @param  string  $interval  'month' or 'year'
     * @param  array<string, string>  $metadata
     * @param  bool  $transferLookupKey  take the lookup key from the price that
     *                                   holds it now, whether that price is
     *                                   active or archived. That price is
     *                                   otherwise left as it is, so
     *                                   subscriptions on it keep billing. Has
     *                                   no effect when no price holds the key.
     */
    public function createPrice(
        string $productId,
        string $currency,
        int $unitAmountMinor,
        string $interval,
        string $lookupKey,
        array $metadata,
        bool $transferLookupKey = false
    ): string;
}
