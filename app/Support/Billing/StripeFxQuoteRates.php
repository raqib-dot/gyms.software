<?php

namespace App\Support\Billing;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Stripe's own exchange rates, read from an informational FX quote
 * (lock_duration none, which Stripe does not charge for). The older
 * /v1/exchange_rates endpoint is gone, and the FX Quotes API is still in
 * preview, so the request names a preview API version.
 *
 * The rate used is `base_rate`: Stripe's rate before its FX fee, so a gym
 * pays what its GBP price is worth, not that plus Stripe's conversion fee.
 */
class StripeFxQuoteRates implements PlatformFxRates
{
    public const API_VERSION = '2025-07-30.preview';

    public function __construct(
        private readonly string $secret,
    ) {}

    public function gbpPerUnit(array $currencies): array
    {
        $from = array_values(array_unique(array_filter(
            array_map(fn ($code): string => strtolower(trim((string) $code)), $currencies),
            fn (string $code): bool => $code !== '' && $code !== 'gbp',
        )));

        if ($from === []) {
            return [];
        }

        $response = Http::withBasicAuth($this->secret, '')
            ->withHeaders(['Stripe-Version' => self::API_VERSION])
            ->asForm()
            ->timeout(20)
            ->post('https://api.stripe.com/v1/fx_quotes', [
                'to_currency' => 'gbp',
                'from_currencies' => $from,
                'lock_duration' => 'none',
            ]);

        if (! $response->successful()) {
            throw new RuntimeException(sprintf(
                'Stripe FX quote failed (%d): %s',
                $response->status(),
                (string) ($response->json('error.message') ?? $response->body())
            ));
        }

        $rates = [];
        foreach ((array) $response->json('rates', []) as $code => $entry) {
            $rate = data_get($entry, 'rate_details.base_rate', data_get($entry, 'exchange_rate'));
            if (is_numeric($rate) && (float) $rate > 0) {
                $rates[strtoupper((string) $code)] = (float) $rate;
            }
        }

        return $rates;
    }
}
