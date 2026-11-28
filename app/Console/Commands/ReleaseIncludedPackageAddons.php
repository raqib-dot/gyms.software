<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\GymPackageAddon;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\InvalidRequestException;

/**
 * Finds gyms billed for an add-on their plan already includes, and with
 * --apply turns those add-ons off.
 *
 * The billing page used to switch signup add-ons back on after a plan change
 * had removed them, so some gyms pay Stripe for something their plan gives
 * them anyway. Turning the add-on off deletes the Stripe item (Stripe credits
 * the unused time) and the plan keeps the feature on. Safe to run again: a
 * row it has turned off is no longer active, so the next run skips it.
 */
class ReleaseIncludedPackageAddons extends Command
{
    protected $signature = 'package-addons:release-included
        {--apply : Turn the add-ons off. Without this the command only lists them.}';

    protected $description = 'List, or with --apply turn off, paid add-ons that a gym\'s plan already includes.';

    public function handle(PackageAddonConfigService $config, PackageAddonBillingService $billing): int
    {
        if (! GymPackageAddon::storageReady(false)) {
            $this->warn('The add-on table is not ready on this node.');

            return self::SUCCESS;
        }

        $apply = (bool) $this->option('apply');
        // Only gyms this node hosts: a moved gym's frozen copy on the admin node
        // shares Stripe items with the live gym, and must not delete them.
        $gymIds = Gym::query()->hostedOnThisNode()->pluck('id');

        $found = 0;
        $released = 0;
        $failed = 0;

        GymPackageAddon::query()
            ->whereIn('gym_id', $gymIds)
            ->where('status', 'active')
            ->where('quantity', '>', 0)
            // By id, not by offset: each row turned off leaves this set.
            ->lazyById(100)
            ->each(function (GymPackageAddon $addon) use ($config, $billing, $apply, &$found, &$released, &$failed): void {
                $gym = Gym::query()->find($addon->gym_id);
                $package = $gym?->effectiveGymPackage();

                if (! $gym instanceof Gym || ! $config->packageIncludes($package, (string) $addon->key)) {
                    return;
                }

                $found++;
                $context = [
                    'gym_id' => $gym->id,
                    'addon_key' => $addon->key,
                    'package_id' => $package?->id,
                    'stripe_subscription_item_id' => $addon->stripe_subscription_item_id,
                ];

                if (! $apply) {
                    $this->line(sprintf('Gym %d pays for %s, which its plan includes.', $gym->id, $addon->key));

                    return;
                }

                try {
                    $billing->disable($gym, (string) $addon->key);
                    $released++;
                    Log::info('Turned off a paid add-on the gym\'s plan already includes', $context);
                    $this->line(sprintf('Gym %d: turned off %s.', $gym->id, $addon->key));
                } catch (\Throwable $e) {
                    $failed++;
                    Log::warning('Could not turn off a paid add-on the gym\'s plan already includes', $context + [
                        'message' => $e->getMessage(),
                    ]);
                    $this->error(sprintf('Gym %d: could not turn off %s: %s', $gym->id, $addon->key, $e->getMessage()));

                    // The row is left on, so every run fails on it until someone
                    // checks Stripe. Not turned off here: a wrong Stripe account
                    // also answers "missing" while the real item keeps billing.
                    if ($e instanceof InvalidRequestException && $e->getStripeCode() === 'resource_missing') {
                        $this->warn(sprintf(
                            'Gym %d: Stripe has no subscription item %s. Check the gym in Stripe, then turn %s off by hand.',
                            $gym->id,
                            (string) $addon->stripe_subscription_item_id,
                            $addon->key
                        ));
                    }
                }
            });

        if ($apply) {
            $this->info(sprintf('Turned off %d of %d add-ons. %d failed.', $released, $found, $failed));
        } else {
            $this->info(sprintf('Found %d add-ons a plan already includes. Run with --apply to turn them off.', $found));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
