<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Support\Geo\CountryLocales;

/**
 * The platform's cut of a member payment taken on a gym's Stripe account.
 *
 * Set from Admin → Stripe Connect → Platform fee and saved as settings, which
 * the admin node copies to every client node, because the charge is made on
 * the node that hosts the gym. The env values in config/services.php are the
 * fallback for a node that has never been given a setting.
 *
 * By default only accounts the platform created for a gym carry the fee:
 * that is the arrangement the owner agreed to during onboarding. The admin
 * can extend it to gyms that connected a Stripe account of their own.
 *
 * Shaped like GoCardlessAdvancedFeaturesService::appFeeMinorForAmount() so the
 * two providers answer the same question the same way — a percentage, an
 * optional fixed part, an optional cap, and never more than half the payment.
 */
class StripeApplicationFeeService
{
    /**
     * Stripe will not let a platform take the whole charge, and taking most of
     * it would be indefensible anyway. Matches the GoCardless partner rule.
     */
    protected const MAX_SHARE_OF_PAYMENT = 0.5;

    public const SETTING_ENABLED = 'services.stripe_accounts.application_fee_enabled';

    public const SETTING_PERCENT = 'services.stripe_accounts.application_fee_percent';

    public const SETTING_FIXED_MINOR = 'services.stripe_accounts.application_fee_fixed_minor';

    public const SETTING_MAX_MINOR = 'services.stripe_accounts.application_fee_max_minor';

    public const SETTING_OWN_ACCOUNTS = 'services.stripe_accounts.application_fee_own_accounts';

    /**
     * The settings that travel from the admin node to client nodes, with the
     * value a node holds before it has been told anything.
     *
     * @var array<string, string>
     */
    public const SETTING_DEFAULTS = [
        self::SETTING_ENABLED => '0',
        self::SETTING_PERCENT => '0',
        self::SETTING_FIXED_MINOR => '0',
        self::SETTING_MAX_MINOR => '0',
        self::SETTING_OWN_ACCOUNTS => '0',
    ];

    public function isEnabled(): bool
    {
        return $this->enabledFlag() && ($this->percent() > 0.0 || $this->fixedMinor() > 0);
    }

    /**
     * Whether gyms that connected a Stripe account of their own pay the fee
     * as well as gyms on an account the platform created.
     */
    public function chargesOwnAccounts(): bool
    {
        return $this->toBool(config(self::SETTING_OWN_ACCOUNTS, false));
    }

    /**
     * Whether a charge on this kind of account carries the fee.
     */
    public function appliesToAccount(bool $platformManaged): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        return $platformManaged || $this->chargesOwnAccounts();
    }

    /**
     * Whether charges on this gym's connected Stripe account carry the fee.
     */
    public function appliesToGym(Gym $gym): bool
    {
        if (! $this->isEnabled()) {
            return false;
        }

        $connection = GymPaymentConnection::findForGym((int) $gym->id, 'stripe', 'connected', latest: true);

        return $connection instanceof GymPaymentConnection
            && $this->appliesToAccount(StripeConnectedAccountService::isPlatformManaged($connection));
    }

    /**
     * The fee for one charge, in the smallest unit of its currency, or null
     * when there is nothing to take.
     */
    public function feeMinorForAmount(float $grossAmount, ?string $currency = null): ?int
    {
        $grossMinor = $this->minorUnits($grossAmount, $currency);
        if ($grossMinor <= 0) {
            return null;
        }

        $feeMinor = $this->fixedMinor() + (int) round(($grossMinor * $this->percent()) / 100);

        $maxMinor = $this->maxMinor();
        if ($maxMinor > 0) {
            $feeMinor = min($feeMinor, $maxMinor);
        }

        $feeMinor = min($feeMinor, (int) floor($grossMinor * self::MAX_SHARE_OF_PAYMENT));

        return $feeMinor > 0 ? $feeMinor : null;
    }

    /**
     * The same cut as a percentage, for Checkout sessions in subscription
     * mode: Stripe takes application_fee_percent there and rejects the
     * per-charge amount outright.
     *
     * A fixed part cannot be expressed this way, so it is left out rather than
     * guessed at — a recurring charge has no single amount to apply it to.
     */
    public function feePercent(): ?float
    {
        $percent = min($this->percent(), self::MAX_SHARE_OF_PAYMENT * 100);

        return $percent > 0.0 ? round($percent, 4) : null;
    }

    /**
     * Money as Stripe wants it. Most currencies are hundredths; yen, won and
     * the other zero-decimal currencies are whole units, and multiplying those
     * by a hundred overcharges by a hundred times.
     */
    public function minorUnits(float $amount, ?string $currency = null): int
    {
        if ($amount <= 0) {
            return 0;
        }

        return CountryLocales::isZeroDecimalCurrency($currency)
            ? (int) round($amount)
            : (int) round($amount * 100);
    }

    /**
     * What the admin page shows and saves.
     *
     * @return array{enabled: bool, percent: float, fixedMinor: int, maxMinor: int, ownAccounts: bool}
     */
    public function currentSettings(): array
    {
        return [
            'enabled' => $this->enabledFlag(),
            'percent' => $this->percent(),
            'fixedMinor' => $this->fixedMinor(),
            'maxMinor' => $this->maxMinor(),
            'ownAccounts' => $this->chargesOwnAccounts(),
        ];
    }

    /**
     * The settings as they are stored and copied between nodes: every key,
     * as a string, clamped to what a charge can carry.
     *
     * @return array<string, string>
     */
    public function settingsForStorage(bool $enabled, float $percent, int $fixedMinor, int $maxMinor, bool $ownAccounts): array
    {
        return [
            self::SETTING_ENABLED => $enabled ? '1' : '0',
            self::SETTING_PERCENT => (string) max(0.0, min(self::MAX_SHARE_OF_PAYMENT * 100, round($percent, 4))),
            self::SETTING_FIXED_MINOR => (string) max(0, $fixedMinor),
            self::SETTING_MAX_MINOR => (string) max(0, $maxMinor),
            self::SETTING_OWN_ACCOUNTS => $ownAccounts ? '1' : '0',
        ];
    }

    /**
     * The fee settings present in a payload from another node, cleaned the
     * same way as a save on the admin page. Keys the payload does not carry
     * are left out, so a node that was never told about the fee keeps what
     * it has rather than losing it.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, string>
     */
    public static function settingsFromPayload(array $payload): array
    {
        $settings = [];

        foreach (array_keys(self::SETTING_DEFAULTS) as $key) {
            if (array_key_exists($key, $payload)) {
                $raw = $payload[$key];
            } else {
                $raw = data_get($payload, $key);
                if ($raw === null) {
                    continue;
                }
            }

            if (! is_scalar($raw)) {
                continue;
            }

            $value = trim((string) $raw);

            $settings[$key] = match ($key) {
                self::SETTING_ENABLED, self::SETTING_OWN_ACCOUNTS => in_array(strtolower($value), ['1', 'true', 'yes', 'on'], true) ? '1' : '0',
                self::SETTING_PERCENT => (string) max(0.0, min(self::MAX_SHARE_OF_PAYMENT * 100, round((float) $value, 4))),
                default => (string) max(0, (int) $value),
            };
        }

        return $settings;
    }

    protected function enabledFlag(): bool
    {
        return $this->toBool(config(self::SETTING_ENABLED, false));
    }

    protected function percent(): float
    {
        return max(0.0, min(
            self::MAX_SHARE_OF_PAYMENT * 100,
            (float) config(self::SETTING_PERCENT, 0)
        ));
    }

    protected function fixedMinor(): int
    {
        return max(0, (int) config(self::SETTING_FIXED_MINOR, 0));
    }

    protected function maxMinor(): int
    {
        return max(0, (int) config(self::SETTING_MAX_MINOR, 0));
    }

    protected function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        return in_array(strtolower(trim((string) $value)), ['1', 'true', 'yes', 'on'], true);
    }
}
