<?php

namespace App\Services;

use App\Models\Gym;

/**
 * Estimated platform MRR from package assignments.
 *
 * Packages carry a different price per platform currency (a gym billed in USD
 * pays the configured USD price, not a conversion of the base price), so every
 * per-gym amount is resolved through GymPackage::priceFor() with the gym's
 * billing currency, and totals are kept in per-currency buckets — amounts in
 * different currencies are never added together.
 *
 * Gyms on skipped billing are left out entirely. Nothing is charged for their
 * package, so counting the list price as revenue would report money the
 * platform is not taking. They come back into the figures once Stripe bills
 * the package.
 */
class PlatformMrrService
{
    /**
     * What the gym pays per month, in the currency it is billed in. Yearly
     * billing counts at one twelfth. Null when the gym has no package, or
     * when its billing is skipped and Stripe is not charging it yet.
     *
     * @return array{currency: string, minor: int}|null
     */
    public function gymMonthlyMinor(Gym $gym): ?array
    {
        if ($gym->isBillingSkipped()) {
            return null;
        }

        $package = $gym->gymPackage ?: $gym->effectiveGymPackage();
        if ($package === null) {
            return null;
        }

        $currency = $gym->resolvedBillingCurrency();

        // A gym on a monthly package can pick yearly billing at checkout, and
        // then pays the package's annual price. Counting the monthly price for
        // it overstated revenue by the annual discount.
        if ($this->gymPaysYearly($gym)) {
            $annual = $package->priceForPeriod($currency, 'yearly');
            if ($annual !== null) {
                return [
                    'currency' => $annual['currency'],
                    'minor' => (int) round($annual['price'] / 12 * 100),
                ];
            }
        }

        $entry = $package->priceFor($currency);
        $monthly = strtolower((string) $package->billing_period) === 'yearly'
            ? $entry['price'] / 12
            : $entry['price'];

        return [
            'currency' => $entry['currency'],
            'minor' => (int) round($monthly * 100),
        ];
    }

    /**
     * The period the gym chose at checkout. Same rule as
     * PackageAddonBillingService::gymBillingPeriod(): a plan switch writes
     * billing.billing_period, signup writes the other.
     */
    private function gymPaysYearly(Gym $gym): bool
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];

        $period = strtolower(trim((string) data_get($settings, 'billing.billing_period', '')));
        if ($period === '') {
            $period = strtolower(trim((string) data_get($settings, 'onboarding.initial_payment.billing_period', '')));
        }

        return $period === 'yearly';
    }

    /**
     * Monthly totals per billing currency, largest first.
     *
     * @param  iterable<int, Gym>  $gyms
     * @return array<int, array{currency: string, amountMinor: int, gyms: int}>
     */
    public function byCurrency(iterable $gyms): array
    {
        $buckets = [];

        foreach ($gyms as $gym) {
            $monthly = $this->gymMonthlyMinor($gym);
            if ($monthly === null) {
                continue;
            }

            $currency = $monthly['currency'];
            $buckets[$currency] ??= ['currency' => $currency, 'amountMinor' => 0, 'gyms' => 0];
            $buckets[$currency]['amountMinor'] += $monthly['minor'];
            $buckets[$currency]['gyms']++;
        }

        $result = array_values($buckets);
        usort($result, static fn (array $a, array $b): int => $b['amountMinor'] <=> $a['amountMinor']);

        return $result;
    }
}
