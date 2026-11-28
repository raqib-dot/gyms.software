<?php

namespace App\Support\Billing;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Setting;
use Illuminate\Support\Carbon;

/**
 * The £0.99 trial (the package with code "trial") is sold once per gym.
 *
 * Checkout used to decide that from the gym's subscription id, trial end date
 * and status, but every way a subscription ends (Stripe's webhooks, a reset
 * of a dead Stripe link) clears those, which let a gym buy the trial again.
 * settings.billing.trial_used_at is the one record that is never cleared.
 */
final class PlatformTrialUsage
{
    public const SETTING = 'billing.trial_used_at';

    /**
     * When this node started setting trials to end after their month,
     * written by a migration on deploy.
     */
    public const TRIAL_STOP_STARTED_SETTING = 'billing.platform_trial_stop_started_at';

    public const EVIDENCE_TRIAL = 'trial';

    public const EVIDENCE_NOT_TRIAL = 'not_trial';

    public const EVIDENCE_UNKNOWN = 'unknown';

    /**
     * Whether Stripe shows this subscription as the £0.99 trial. Only the
     * subscription's own package metadata or its price counts as proof. The
     * gym's local package does not: gyms created by an admin start on the
     * trial package while paying for a real plan.
     *
     * Returns EVIDENCE_TRIAL, EVIDENCE_NOT_TRIAL or EVIDENCE_UNKNOWN.
     */
    public static function trialEvidence(object $subscription): string
    {
        $pricedOnPaidPackage = self::isPricedOnPaidPackage($subscription);
        $pricedOnTrial = self::isPricedOnTrial($subscription);

        // Balance-funded subscriptions name their package under
        // gym_package_id. The webhook does not treat those as the trial, so
        // that key can only show a subscription is not the trial.
        $balancePackageId = data_get($subscription, 'metadata.gym_package_id');
        if (! blank($balancePackageId) && ! self::isTrialPackageId($balancePackageId)) {
            return self::EVIDENCE_NOT_TRIAL;
        }

        $metadataPackageId = data_get($subscription, 'metadata.package_id');
        if (! blank($metadataPackageId)) {
            if (! self::isTrialPackageId($metadataPackageId)) {
                return self::EVIDENCE_NOT_TRIAL;
            }

            return $pricedOnPaidPackage ? self::EVIDENCE_UNKNOWN : self::EVIDENCE_TRIAL;
        }

        if ($pricedOnPaidPackage) {
            return $pricedOnTrial ? self::EVIDENCE_UNKNOWN : self::EVIDENCE_NOT_TRIAL;
        }

        return $pricedOnTrial ? self::EVIDENCE_TRIAL : self::EVIDENCE_UNKNOWN;
    }

    /**
     * Whether Stripe still has this subscription on the £0.99 trial and it
     * has not ended. A subscription billed at a paid plan's price is not a
     * trial, even if its metadata was never changed.
     */
    public static function isRunningTrial(object $subscription): bool
    {
        return ! in_array(strtolower((string) data_get($subscription, 'status', '')), ['canceled', 'cancelled', 'incomplete_expired'], true)
            && self::isTrialPackageId(data_get($subscription, 'metadata.package_id'))
            && ! self::isPricedOnPaidPackage($subscription);
    }

    /**
     * Ids of the packages whose Stripe prices this subscription bills.
     *
     * @return array<int, int>
     */
    public static function pricedPackageIds(object $subscription): array
    {
        return self::pricedPackages($subscription)
            ->map(static fn (GymPackage $package): int => (int) $package->id)
            ->unique()
            ->values()
            ->all();
    }

    public static function isTrialPackageId(mixed $packageId): bool
    {
        if (! is_numeric($packageId) || (int) $packageId <= 0) {
            return false;
        }

        return GymPackage::query()
            ->whereKey((int) $packageId)
            ->whereRaw('LOWER(code) = ?', ['trial'])
            ->exists();
    }

    /**
     * Whether a Stripe subscription bills any price that belongs to a
     * package other than the trial. Such a subscription is a paid plan, even
     * when its metadata still names the trial (a price changed by hand in
     * the Stripe dashboard does not change the metadata).
     */
    public static function isPricedOnPaidPackage(object $subscription): bool
    {
        return self::pricedPackages($subscription)
            ->contains(static fn (GymPackage $package): bool => strtolower((string) $package->code) !== 'trial');
    }

    /**
     * Whether a Stripe subscription bills a price of the trial package.
     */
    public static function isPricedOnTrial(object $subscription): bool
    {
        return self::pricedPackages($subscription)
            ->contains(static fn (GymPackage $package): bool => strtolower((string) $package->code) === 'trial');
    }

    /**
     * @return \Illuminate\Support\Collection<int, GymPackage>
     */
    private static function pricedPackages(object $subscription): \Illuminate\Support\Collection
    {
        $priceIds = self::subscriptionPriceIds($subscription);
        if ($priceIds === []) {
            return collect();
        }

        return GymPackage::query()->get()->filter(
            static fn (GymPackage $package): bool => collect($priceIds)
                ->contains(static fn (string $priceId): bool => $package->matchesStripePriceId($priceId))
        )->values();
    }

    /**
     * @return array<int, string>
     */
    private static function subscriptionPriceIds(object $subscription): array
    {
        $items = data_get($subscription, 'items.data');
        if (! is_iterable($items)) {
            return [];
        }

        $ids = [];
        foreach ($items as $item) {
            $price = data_get($item, 'price');
            $id = is_string($price) ? $price : data_get($price, 'id');
            if (is_string($id) && trim($id) !== '') {
                $ids[] = trim($id);
            }
        }

        return array_values(array_unique($ids));
    }

    public static function hasUsed(Gym $gym): bool
    {
        return ! empty(data_get($gym->settings, self::SETTING));
    }

    /**
     * Whether the gym is, or was until this change, on a trial.
     *
     * This deliberately counts any trial, not only the £0.99 one: a gym that
     * has had a trial of any kind (paid signup trial, an admin trial, or the
     * £0.99 one) has had its trial.
     *
     * @param  array<int, mixed>  $packageIds  other packages to check, such as the one on the ending subscription
     */
    public static function wasOnTrial(Gym $gym, array $packageIds = []): bool
    {
        if ($gym->trial_ends_at !== null
            || in_array((string) $gym->subscription_status, ['trial', 'active_trial'], true)) {
            return true;
        }

        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id): int => is_numeric($id) ? (int) $id : 0, [...$packageIds, $gym->gym_package_id]),
            static fn (int $id): bool => $id > 0
        )));

        return $ids !== [] && GymPackage::query()
            ->whereIn('id', $ids)
            ->whereRaw('LOWER(code) = ?', ['trial'])
            ->exists();
    }

    /**
     * When this node started setting £0.99 trials to end after their month
     * (the deploy of that change). A trial that started before then may
     * have renewed for months with the owner paying each time. Null when
     * the time is not recorded.
     */
    public static function trialStopStartedAt(): ?Carbon
    {
        try {
            $value = trim((string) Setting::get(self::TRIAL_STOP_STARTED_SETTING, ''));

            return $value !== '' ? Carbon::parse($value) : null;
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Add the "trial used" note to a pending $gym->update() payload. Keeps
     * the first date if it is already set.
     *
     * @param  array<string, mixed>  $updates
     */
    public static function markUsed(Gym $gym, array &$updates): void
    {
        $settings = is_array($updates['settings'] ?? null)
            ? $updates['settings']
            : (is_array($gym->settings) ? $gym->settings : []);

        if (! empty(data_get($settings, self::SETTING))) {
            return;
        }

        data_set($settings, self::SETTING, now()->toIso8601String());
        $updates['settings'] = $settings;
    }

    /**
     * Mark the trial used when the gym was on one.
     *
     * @param  array<int, mixed>  $packageIds
     * @param  array<string, mixed>  $updates
     */
    public static function rememberIfWasOnTrial(Gym $gym, array $packageIds, array &$updates): void
    {
        if (self::wasOnTrial($gym, $packageIds)) {
            self::markUsed($gym, $updates);
        }
    }
}
