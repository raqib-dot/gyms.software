<?php

namespace App\Services;

class GoCardlessAdvancedFeaturesService
{
    /**
     * Protect+ mandate_request.verify levels GoCardless accepts.
     */
    public const MANDATE_VERIFY_LEVELS = ['minimum', 'recommended', 'when_available', 'always'];

    /**
     * @return array<string, string>
     */
    public static function settingDefaults(): array
    {
        return [
            'services.gocardless.app_fees_enabled' => '0',
            'services.gocardless.app_fee_percent' => '0',
            'services.gocardless.app_fee_fixed_minor' => '0',
            'services.gocardless.app_fee_max_minor' => '0',
            'services.gocardless.success_plus_enabled' => '0',
            'services.gocardless.protect_plus_enabled' => '0',
            'services.gocardless.protect_plus_mandate_verify' => 'recommended',
            'services.gocardless.outbound_payments_enabled' => '0',
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function currentSettings(): array
    {
        $verify = strtolower(trim((string) config('services.gocardless.protect_plus_mandate_verify', 'recommended')));
        if (!in_array($verify, self::MANDATE_VERIFY_LEVELS, true)) {
            $verify = 'recommended';
        }

        return [
            'app_fees_enabled' => $this->toBool(config('services.gocardless.app_fees_enabled', false)),
            'app_fee_percent' => $this->toFloat(config('services.gocardless.app_fee_percent', 0)),
            'app_fee_fixed_minor' => max(0, $this->toInt(config('services.gocardless.app_fee_fixed_minor', 0))),
            'app_fee_max_minor' => max(0, $this->toInt(config('services.gocardless.app_fee_max_minor', 0))),
            'success_plus_enabled' => $this->toBool(config('services.gocardless.success_plus_enabled', false)),
            'protect_plus_enabled' => $this->toBool(config('services.gocardless.protect_plus_enabled', false)),
            'protect_plus_mandate_verify' => $verify,
            'outbound_payments_enabled' => $this->toBool(config('services.gocardless.outbound_payments_enabled', false)),
        ];
    }

    public function isSuccessPlusEnabled(): bool
    {
        return (bool) ($this->currentSettings()['success_plus_enabled'] ?? false);
    }

    public function isProtectPlusEnabled(): bool
    {
        return (bool) ($this->currentSettings()['protect_plus_enabled'] ?? false);
    }

    public function protectPlusMandateVerify(): ?string
    {
        $settings = $this->currentSettings();
        if (!(bool) ($settings['protect_plus_enabled'] ?? false)) {
            return null;
        }

        $verify = strtolower(trim((string) ($settings['protect_plus_mandate_verify'] ?? 'recommended')));

        return in_array($verify, self::MANDATE_VERIFY_LEVELS, true)
            ? $verify
            : 'recommended';
    }

    public function isOutboundPaymentsEnabled(): bool
    {
        return (bool) ($this->currentSettings()['outbound_payments_enabled'] ?? false);
    }

    /**
     * Resolve app fee in minor units for a given gross amount.
     * Returns null when app fees are disabled or the computed fee is zero.
     */
    public function appFeeMinorForAmount(float $grossAmount): ?int
    {
        $settings = $this->currentSettings();
        if (!(bool) ($settings['app_fees_enabled'] ?? false)) {
            return null;
        }

        $grossMinor = max(0, (int) round($grossAmount * 100));
        if ($grossMinor <= 0) {
            return null;
        }

        $fixedMinor = max(0, (int) ($settings['app_fee_fixed_minor'] ?? 0));
        $percent = max(0.0, min(50.0, (float) ($settings['app_fee_percent'] ?? 0.0)));
        $percentMinor = (int) round(($grossMinor * $percent) / 100);

        $feeMinor = $fixedMinor + $percentMinor;

        $maxMinor = max(0, (int) ($settings['app_fee_max_minor'] ?? 0));
        if ($maxMinor > 0) {
            $feeMinor = min($feeMinor, $maxMinor);
        }

        // GoCardless partner app-fee rule: app fee cannot exceed 50% of payment amount.
        $feeMinor = min($feeMinor, (int) floor($grossMinor * 0.5));

        return $feeMinor > 0 ? $feeMinor : null;
    }

    private function toBool(mixed $value): bool
    {
        if (is_bool($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (int) $value === 1;
        }

        $normalized = strtolower(trim((string) $value));

        return in_array($normalized, ['1', 'true', 'yes', 'on'], true);
    }

    private function toInt(mixed $value): int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_float($value)) {
            return (int) round($value);
        }

        return (int) round((float) trim((string) $value));
    }

    private function toFloat(mixed $value): float
    {
        if (is_float($value) || is_int($value)) {
            return (float) $value;
        }

        return (float) trim((string) $value);
    }
}
