<?php

namespace App\Services;

use App\Models\SmsDestinationRate;
use App\Models\SmsNumberChargeConfig;
use App\Models\SmsTopupProduct;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * SMS rates, top-up products and number prices are edited on the admin node
 * only. Gyms on client nodes read their own node's tables, so each client
 * node keeps a copy and refreshes it from the admin node.
 */
class SmsCatalogueService
{
    /**
     * Set while a client node's copy of the catalogue is recent.
     */
    public const REFRESHED_MARKER_KEY = 'sms.catalogue.refreshed';

    public const REFRESH_SECONDS = 300;

    /**
     * How soon to ask again when the admin node did not answer.
     */
    private const RETRY_SECONDS = 60;

    /**
     * Kept short: a text being sent, or an inbound text from Twilio, waits
     * on it.
     */
    private const REFRESH_TIMEOUT_SECONDS = 5;

    private const NUMBER_TYPES = ['local', 'mobile', 'toll_free'];

    public function __construct(
        private readonly ServerConnector $serverConnector,
    ) {
    }

    /**
     * What the admin node sends to client nodes.
     *
     * @return array{destination_rates: array<int, array<string, mixed>>, topup_products: array<int, array<string, mixed>>, number_charge_configs: array<int, array<string, mixed>>}
     */
    public function snapshot(): array
    {
        return [
            'destination_rates' => SmsDestinationRate::query()
                ->orderBy('iso_code')
                ->get(['iso_code', 'country_name', 'rate_pence_per_segment', 'source_price_gbp', 'is_active', 'imported_at'])
                ->toArray(),
            'topup_products' => SmsTopupProduct::query()
                ->orderBy('id')
                ->get(['id', 'name', 'credit_amount_pence', 'price_pence', 'stripe_price_id', 'is_active', 'display_order'])
                ->toArray(),
            'number_charge_configs' => SmsNumberChargeConfig::query()
                ->orderBy('country_iso')
                ->orderBy('number_type')
                ->get(['country_iso', 'number_type', 'monthly_charge_pence', 'stripe_price_id', 'is_visible'])
                ->toArray(),
        ];
    }

    /**
     * On a client node, copy the admin's catalogue when this node's copy is
     * more than five minutes old. When the admin node cannot be reached, the
     * last copy stays in force.
     */
    public function refreshFromAdminNode(): void
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            return;
        }

        try {
            // add() only sets the marker when it is missing, so one request
            // every five minutes asks the admin node, not every text in a
            // bulk send.
            if (! Cache::add(self::REFRESHED_MARKER_KEY, true, self::REFRESH_SECONDS)) {
                return;
            }

            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(self::REFRESH_TIMEOUT_SECONDS)
                ->get('/api/internal/config/sms-catalogue');

            $catalogue = $response->json('sms_catalogue');
            if (! $response->successful() || ! (bool) $response->json('success') || ! is_array($catalogue)) {
                throw new \RuntimeException('Admin node answered '.$response->status().' without an SMS catalogue.');
            }

            $this->applySnapshot($catalogue);
        } catch (\Throwable $e) {
            Log::warning('Could not refresh the SMS catalogue from the admin node', [
                'error' => $e->getMessage(),
            ]);

            try {
                Cache::put(self::REFRESHED_MARKER_KEY, true, self::RETRY_SECONDS);
            } catch (\Throwable) {
                // Without a cache the next read asks again.
            }
        }
    }

    /**
     * Make this node's tables match the admin's. Rows the admin no longer
     * lists are switched off, not deleted. A list that arrives empty is left
     * alone: it switches nothing off.
     *
     * @param  array<string, mixed>  $snapshot
     */
    public function applySnapshot(array $snapshot): void
    {
        $this->applyDestinationRates($this->rows($snapshot['destination_rates'] ?? null));
        $this->applyTopupProducts($this->rows($snapshot['topup_products'] ?? null));
        $this->applyNumberChargeConfigs($this->rows($snapshot['number_charge_configs'] ?? null));
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function applyDestinationRates(array $rows): void
    {
        $existing = SmsDestinationRate::query()->get()->keyBy(
            fn (SmsDestinationRate $rate): string => strtoupper((string) $rate->iso_code)
        );
        $listed = [];

        foreach ($rows as $row) {
            $isoCode = strtoupper(trim((string) ($row['iso_code'] ?? '')));
            if (strlen($isoCode) !== 2) {
                continue;
            }

            $rate = $existing->get($isoCode) ?? new SmsDestinationRate(['iso_code' => $isoCode]);
            $rate->fill([
                'country_name' => (string) ($row['country_name'] ?? $isoCode),
                'rate_pence_per_segment' => max(0, (int) ($row['rate_pence_per_segment'] ?? 0)),
                'source_price_gbp' => number_format((float) ($row['source_price_gbp'] ?? 0), 6, '.', ''),
                'is_active' => (bool) ($row['is_active'] ?? false),
                'imported_at' => $row['imported_at'] ?? null,
            ])->save();

            $listed[] = $isoCode;
        }

        if ($listed !== []) {
            SmsDestinationRate::query()
                ->whereNotIn('iso_code', $listed)
                ->where('is_active', true)
                ->update(['is_active' => false]);
        }
    }

    /**
     * Products keep the admin node's id. A top-up session names its product
     * by id, so the id has to mean the same product on every node.
     *
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function applyTopupProducts(array $rows): void
    {
        $existing = SmsTopupProduct::query()->get()->keyBy('id');
        $listed = [];

        foreach ($rows as $row) {
            $id = (int) ($row['id'] ?? 0);
            if ($id <= 0) {
                continue;
            }

            $product = $existing->get($id) ?? (new SmsTopupProduct)->forceFill(['id' => $id]);
            $stripePriceId = trim((string) ($row['stripe_price_id'] ?? ''));
            $product->fill([
                'name' => (string) ($row['name'] ?? ''),
                'credit_amount_pence' => max(0, (int) ($row['credit_amount_pence'] ?? 0)),
                'price_pence' => max(0, (int) ($row['price_pence'] ?? 0)),
                'stripe_price_id' => $stripePriceId !== '' ? $stripePriceId : null,
                'is_active' => (bool) ($row['is_active'] ?? false),
                'display_order' => max(0, (int) ($row['display_order'] ?? 0)),
            ])->save();

            $listed[] = $id;
        }

        if ($listed !== []) {
            // Switched off, not deleted: a session that is already paid for
            // still has to find its product to add the credit.
            SmsTopupProduct::query()
                ->whereNotIn('id', $listed)
                ->where('is_active', true)
                ->update(['is_active' => false]);
        }
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     */
    private function applyNumberChargeConfigs(array $rows): void
    {
        $existing = SmsNumberChargeConfig::query()->get()->keyBy(
            fn (SmsNumberChargeConfig $config): string => strtoupper((string) $config->country_iso).':'.$config->number_type
        );
        $listed = [];

        foreach ($rows as $row) {
            $countryIso = strtoupper(trim((string) ($row['country_iso'] ?? '')));
            $numberType = (string) ($row['number_type'] ?? '');
            if (strlen($countryIso) !== 2 || ! in_array($numberType, self::NUMBER_TYPES, true)) {
                continue;
            }

            $key = $countryIso.':'.$numberType;
            $config = $existing->get($key) ?? new SmsNumberChargeConfig([
                'country_iso' => $countryIso,
                'number_type' => $numberType,
            ]);
            $stripePriceId = trim((string) ($row['stripe_price_id'] ?? ''));
            $config->fill([
                'monthly_charge_pence' => max(0, (int) ($row['monthly_charge_pence'] ?? 0)),
                'stripe_price_id' => $stripePriceId !== '' ? $stripePriceId : null,
                'is_visible' => (bool) ($row['is_visible'] ?? false),
            ])->save();

            $listed[] = $key;
        }

        if ($listed !== []) {
            $existing
                ->reject(fn (SmsNumberChargeConfig $config, string $key): bool => in_array($key, $listed, true) || ! $config->is_visible)
                ->each(fn (SmsNumberChargeConfig $config) => $config->forceFill(['is_visible' => false])->save());
        }
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function rows(mixed $rows): array
    {
        return is_array($rows) ? array_values(array_filter($rows, 'is_array')) : [];
    }
}
