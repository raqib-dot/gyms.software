<?php

namespace App\Support\Billing;

use Stripe\StripeClient;

/**
 * Talks to the platform's own Stripe account (services.stripe.secret — the
 * account that bills gym owners, not a gym's connected account).
 */
class StripePlatformCatalogueGateway implements PlatformCatalogueStripeGateway
{
    protected StripeClient $client;

    public function __construct(string $secret)
    {
        $this->client = new StripeClient($secret);
    }

    public function findPriceByLookupKey(string $lookupKey): ?array
    {
        // Active prices only, so an archived price is never handed back for
        // reuse.
        $prices = $this->client->prices->all([
            'lookup_keys' => [$lookupKey],
            'active' => true,
            'limit' => 1,
        ]);

        $price = $prices->data[0] ?? null;
        if ($price === null) {
            return null;
        }

        return [
            'id' => (string) $price->id,
            // Tiered and customer-chosen prices have no flat amount; 0 never
            // matches a catalogue amount, so such a price is never reused.
            'unit_amount' => (int) ($price->unit_amount ?? 0),
            'currency' => (string) ($price->currency ?? ''),
            'interval' => (string) ($price->recurring->interval ?? ''),
        ];
    }

    public function findProductId(string $catalogue, string $code): ?string
    {
        // Products cannot be searched by metadata, so page the active list
        // and match the tags this gateway writes in createProduct().
        $startingAfter = null;

        while (true) {
            $params = ['active' => true, 'limit' => 100];
            if ($startingAfter !== null) {
                $params['starting_after'] = $startingAfter;
            }

            $page = $this->client->products->all($params);

            foreach ($page->data as $product) {
                $metadata = $product->metadata;
                $taggedCode = (string) ($metadata['platform_code'] ?? $metadata['platform_key'] ?? '');

                if ((string) ($metadata['platform'] ?? '') === 'gym.software'
                    && (string) ($metadata['catalogue'] ?? '') === $catalogue
                    && $taggedCode === $code) {
                    return (string) $product->id;
                }
            }

            $last = end($page->data);
            if (! $page->has_more || $last === false) {
                return null;
            }

            $startingAfter = (string) $last->id;
        }
    }

    public function createProduct(string $name, string $catalogue, string $code): string
    {
        $product = $this->client->products->create([
            'name' => $name,
            'active' => true,
            'metadata' => [
                'platform' => 'gym.software',
                'catalogue' => $catalogue,
                $catalogue === 'package' ? 'platform_code' : 'platform_key' => $code,
            ],
        ]);

        return (string) $product->id;
    }

    public function createPrice(
        string $productId,
        string $currency,
        int $unitAmountMinor,
        string $interval,
        string $lookupKey,
        array $metadata,
        bool $transferLookupKey = false
    ): string {
        $params = [
            'product' => $productId,
            'currency' => strtolower($currency),
            'unit_amount' => $unitAmountMinor,
            'recurring' => ['interval' => $interval],
            'lookup_key' => $lookupKey,
            'nickname' => $lookupKey,
            'metadata' => $metadata,
        ];

        if ($transferLookupKey) {
            // Stripe moves the key off the price that holds it (active or
            // archived) and onto this one in a single step. The old price is
            // not changed in any other way.
            $params['transfer_lookup_key'] = true;
        }

        $price = $this->client->prices->create($params);

        return (string) $price->id;
    }
}
