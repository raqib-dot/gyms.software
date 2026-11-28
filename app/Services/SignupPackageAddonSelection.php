<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPackageAddon;

/**
 * Decides which add-ons picked at signup still need switching on or billing.
 *
 * The signup selection in onboarding settings is never edited after checkout,
 * but several paths replay it: the billing page on every visit, onboarding,
 * and the signup subscription repair. Replaying it blindly undid later
 * decisions and charged the gym again. A pick is dropped when:
 * - the gym's plan now includes the add-on, so there is nothing to sell;
 * - its row was turned off after signup (PackageAddonBillingService::disable()
 *   and a Stripe link reset both stamp cancelled_at);
 * - its row is active and already on the Stripe subscription. Any later
 *   change, such as the owner lowering the quantity, went through Stripe, and
 *   the signup quantity must not overwrite it.
 * An active row with no Stripe item is kept, capped at its current quantity,
 * so the repair never bills more than the gym has now. A missing row, or one
 * left inactive by a failed signup activation (no cancelled_at), is kept so
 * the original repair still runs.
 */
class SignupPackageAddonSelection
{
    public function __construct(
        protected PackageAddonConfigService $packageAddonConfig,
    ) {}

    /**
     * @param  array<int, mixed>  $selectedAddons
     * @return array<int, array{key: string, quantity: int}>
     */
    public function stillWanted(Gym $gym, array $selectedAddons): array
    {
        $addons = $this->normalize($selectedAddons);
        if ($addons === []) {
            return [];
        }

        $package = $gym->effectiveGymPackage();
        $rows = GymPackageAddon::storageReady()
            ? GymPackageAddon::query()
                ->where('gym_id', $gym->id)
                ->whereIn('key', array_column($addons, 'key'))
                ->get()
                ->keyBy('key')
            : collect();

        $wanted = [];
        foreach ($addons as $addon) {
            $key = $addon['key'];

            if ($this->packageAddonConfig->packageIncludes($package, $key)) {
                continue;
            }

            $row = $rows->get($key);
            if ($row instanceof GymPackageAddon) {
                if ($row->isActive()) {
                    if (trim((string) $row->stripe_subscription_item_id) !== '') {
                        continue;
                    }

                    $addon['quantity'] = max(1, min($addon['quantity'], (int) $row->quantity));
                } elseif ($row->cancelled_at !== null) {
                    continue;
                }
            }

            $wanted[] = $addon;
        }

        return $wanted;
    }

    /**
     * @param  array<int, mixed>  $selectedAddons
     * @return array<int, array{key: string, quantity: int}>
     */
    private function normalize(array $selectedAddons): array
    {
        $knownAddons = $this->packageAddonConfig->keys();
        $selected = [];

        foreach ($selectedAddons as $selectedAddon) {
            $addonKey = is_array($selectedAddon)
                ? trim((string) ($selectedAddon['key'] ?? ''))
                : trim((string) $selectedAddon);

            if (! in_array($addonKey, $knownAddons, true)) {
                continue;
            }

            $quantity = is_array($selectedAddon)
                ? (int) ($selectedAddon['quantity'] ?? 1)
                : 1;

            $selected[$addonKey] = [
                'key' => $addonKey,
                'quantity' => $this->packageAddonConfig->usesVariableQuantity($addonKey)
                    ? max(1, min(999, $quantity))
                    : 1,
            ];
        }

        return array_values($selected);
    }
}
