<?php

namespace App\Models;

use App\Support\Billing\PlatformCurrency;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Schema;

/**
 * The platform add-on catalogue. One row per purchasable add-on; the per-gym
 * purchases live in {@see GymPackageAddon} keyed by the same `key` string.
 */
class PackageAddon extends Model
{
    use HasFactory;

    public const QUANTITY_FIXED = 'fixed';

    public const QUANTITY_VARIABLE = 'variable';

    /**
     * Eligibility rules with bespoke package logic in PackageAddonConfigService.
     * Anything else falls back to the generic paid-package rule.
     */
    public const RULE_EXTRA_KIOSK = 'extra_kiosk';

    public const RULE_POS = 'pos';

    public const RULE_ACCESS_QR = 'access_qr';

    public const RULE_ACCESS_FINGERPRINT = 'access_fingerprint';

    public const RULE_ACCESS_RFID = 'access_rfid';

    public const RULE_PAID_PACKAGE = 'paid_package';

    protected static ?string $resolvedStorageConnection = null;

    protected $fillable = [
        'key',
        'label',
        'description',
        'stripe_price_id',
        'annual_stripe_price_id',
        'unit_amount_pence',
        'annual_unit_amount_pence',
        'currency',
        'price_suffix',
        'prices',
        'category',
        'category_tone',
        'icon',
        'grants_feature',
        'eligibility_rule',
        'quantity_mode',
        'is_active',
        'is_system',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'unit_amount_pence' => 'integer',
            'annual_unit_amount_pence' => 'integer',
            'prices' => 'array',
            'is_active' => 'boolean',
            'is_system' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function getConnectionName()
    {
        $connection = parent::getConnectionName();
        if (is_string($connection) && trim($connection) !== '') {
            return $connection;
        }

        return static::resolveStorageConnectionName();
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function scopeOrdered(Builder $query): Builder
    {
        return $query->orderBy('sort_order')->orderBy('id');
    }

    public function usesVariableQuantity(): bool
    {
        return $this->quantity_mode === self::QUANTITY_VARIABLE;
    }

    public function baseCurrency(): string
    {
        $currency = strtoupper(trim((string) ($this->currency ?? '')));

        return $currency !== '' ? $currency : PlatformCurrency::DEFAULT;
    }

    /**
     * Coerce a stored/submitted additional-currency price map into the
     * canonical shape, dropping the base currency, unsupported codes and
     * empty entries:
     *   ['USD' => ['unit_amount_minor' => 2900, 'stripe_price_id' => 'price_…',
     *              'annual_unit_amount_minor' => 29000, 'annual_stripe_price_id' => 'price_…'], …]
     *
     * Entries may carry an annual variant (annual_unit_amount_minor /
     * annual_stripe_price_id); an entry with only an annual variant is kept.
     *
     * @return array<string, array{unit_amount_minor: int, stripe_price_id: string, annual_unit_amount_minor: int|null, annual_stripe_price_id: string}>
     */
    public static function normalizePrices(mixed $raw, ?string $baseCurrency = null): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($raw)) {
            return [];
        }

        $base = strtoupper(trim((string) $baseCurrency));
        $normalized = [];

        foreach ($raw as $code => $entry) {
            $code = strtoupper(trim((string) $code));
            if ($code === '' || $code === $base || ! PlatformCurrency::isSupported($code) || ! is_array($entry)) {
                continue;
            }

            $amountRaw = $entry['unit_amount_minor'] ?? $entry['unit_amount_pence'] ?? $entry['amount_minor'] ?? null;
            $amount = is_numeric($amountRaw) ? (int) $amountRaw : null;
            $stripePriceId = trim((string) ($entry['stripe_price_id'] ?? ''));

            $annualAmountRaw = $entry['annual_unit_amount_minor']
                ?? $entry['annual_unit_amount_pence']
                ?? $entry['annual_amount_minor']
                ?? null;
            $annualAmount = is_numeric($annualAmountRaw) ? (int) $annualAmountRaw : null;
            $annualStripePriceId = trim((string) ($entry['annual_stripe_price_id'] ?? ''));

            if (($amount === null || $amount < 0) && $stripePriceId === ''
                && ($annualAmount === null || $annualAmount < 0) && $annualStripePriceId === '') {
                continue;
            }

            $normalized[$code] = [
                'unit_amount_minor' => max(0, (int) ($amount ?? 0)),
                'stripe_price_id' => $stripePriceId,
                // Null means "no annual price for this currency".
                'annual_unit_amount_minor' => $annualAmount !== null ? max(0, $annualAmount) : null,
                'annual_stripe_price_id' => $annualStripePriceId,
            ];
        }

        ksort($normalized);

        return $normalized;
    }

    /**
     * The monthly price a gym billed in $currency pays: the exact entry when
     * one is configured, otherwise the base price (in the base currency).
     * Callers must read `currency` from the result rather than assume the one
     * they asked for.
     *
     * @return array{currency: string, unit_amount_minor: int, stripe_price_id: string, is_base: bool}
     */
    public function priceFor(?string $currency): array
    {
        $requested = strtoupper(trim((string) $currency));
        $base = $this->baseCurrency();

        if ($requested !== '' && $requested !== $base) {
            $entry = static::normalizePrices($this->prices, $base)[$requested] ?? null;
            if ($entry !== null) {
                return [
                    'currency' => $requested,
                    'unit_amount_minor' => (int) $entry['unit_amount_minor'],
                    'stripe_price_id' => (string) $entry['stripe_price_id'],
                    'is_base' => false,
                ];
            }
        }

        return [
            'currency' => $base,
            'unit_amount_minor' => (int) ($this->unit_amount_pence ?? 0),
            'stripe_price_id' => trim((string) ($this->stripe_price_id ?? '')),
            'is_base' => true,
        ];
    }

    /**
     * The annual price a gym billed in $currency pays, or null when no annual
     * price is configured. Mirrors priceFor(): the exact currency entry wins,
     * otherwise the base-currency annual price (callers must read `currency`
     * from the result rather than assume the one they asked for).
     *
     * @return array{currency: string, unit_amount_minor: int, stripe_price_id: string, is_base: bool}|null
     */
    public function annualPriceFor(?string $currency): ?array
    {
        $requested = strtoupper(trim((string) $currency));
        $base = $this->baseCurrency();

        if ($requested !== '' && $requested !== $base) {
            $entry = static::normalizePrices($this->prices, $base)[$requested] ?? null;
            if ($entry !== null
                && ($entry['annual_unit_amount_minor'] !== null || $entry['annual_stripe_price_id'] !== '')) {
                return [
                    'currency' => $requested,
                    'unit_amount_minor' => (int) ($entry['annual_unit_amount_minor'] ?? 0),
                    'stripe_price_id' => (string) $entry['annual_stripe_price_id'],
                    'is_base' => false,
                ];
            }
        }

        $baseAnnualAmount = $this->annual_unit_amount_pence;
        $baseAnnualStripePriceId = trim((string) ($this->annual_stripe_price_id ?? ''));

        if ($baseAnnualAmount === null && $baseAnnualStripePriceId === '') {
            return null;
        }

        return [
            'currency' => $base,
            'unit_amount_minor' => (int) ($baseAnnualAmount ?? 0),
            'stripe_price_id' => $baseAnnualStripePriceId,
            'is_base' => true,
        ];
    }

    /**
     * The price entry for a billing period: 'monthly' or 'yearly' (the annual
     * variant). Null when the period has no configured price.
     *
     * @return array{currency: string, unit_amount_minor: int, stripe_price_id: string, is_base: bool}|null
     */
    public function priceForPeriod(?string $currency, string $period): ?array
    {
        if (! in_array(strtolower(trim($period)), ['yearly', 'annual', 'annually'], true)) {
            return $this->priceFor($currency);
        }

        return $this->annualPriceFor($currency);
    }

    /**
     * Whether the catalogue table exists on this node. Nodes mid-deploy fall
     * back to the shipped defaults rather than erroring on every billing read.
     */
    public static function storageReady(): bool
    {
        try {
            return Schema::connection(static::resolveStorageConnectionName())
                ->hasTable((new static())->getTable());
        } catch (\Throwable) {
            return false;
        }
    }

    public static function flushResolvedStorageConnection(): void
    {
        static::$resolvedStorageConnection = null;
    }

    protected static function resolveStorageConnectionName(): string
    {
        if (is_string(static::$resolvedStorageConnection) && static::$resolvedStorageConnection !== '') {
            return static::$resolvedStorageConnection;
        }

        $instance = new static();
        $candidates = [];

        $defaultConnection = trim((string) config('database.default', ''));
        if ($defaultConnection !== '') {
            $candidates[] = $defaultConnection;
        }

        if (array_key_exists('mysql', (array) config('database.connections', []))) {
            $candidates[] = 'mysql';
        }

        foreach (array_values(array_unique($candidates)) as $candidate) {
            try {
                if (Schema::connection($candidate)->hasTable($instance->getTable())) {
                    return static::$resolvedStorageConnection = $candidate;
                }
            } catch (\Throwable) {
                // Try the next candidate.
            }
        }

        return static::$resolvedStorageConnection = $candidates[0] ?? 'mysql';
    }
}
