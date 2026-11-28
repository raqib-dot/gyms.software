<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Services\StripeBalanceSubscriptionService;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Console\Command;
use RuntimeException;

/**
 * Starts a gym's platform subscription against its Stripe balance rather than
 * a card. Only works for gyms whose Stripe account the platform created.
 */
class SubscribeGymFromStripeBalance extends Command
{
    protected $signature = 'billing:subscribe-gym-from-balance
        {gym : Gym id or UUID}
        {--package= : Package id or code; defaults to the package the gym is already on}
        {--period=monthly : monthly or yearly}';

    protected $description = 'Put a gym on a platform subscription paid from its Stripe balance.';

    public function handle(StripeBalanceSubscriptionService $balanceSubscriptions): int
    {
        $gym = $this->resolveGym((string) $this->argument('gym'));
        if (!$gym instanceof Gym) {
            $this->error('No gym matches "' . $this->argument('gym') . '".');

            return self::FAILURE;
        }

        if (!$balanceSubscriptions->isAvailableForGym($gym)) {
            $this->error($gym->name . ' has no platform-created Stripe account connected, so there is no balance to bill.');

            return self::FAILURE;
        }

        $package = $this->resolvePackage($gym, trim((string) ($this->option('package') ?? '')));
        if (!$package instanceof GymPackage) {
            $this->error('No package to subscribe to. Pass --package= with an id or code.');

            return self::FAILURE;
        }

        $period = strtolower(trim((string) $this->option('period')));
        if (!in_array($period, ['monthly', 'yearly'], true)) {
            $this->error('--period must be monthly or yearly.');

            return self::FAILURE;
        }

        try {
            $result = $balanceSubscriptions->subscribeGym($gym, $package, $period);
        } catch (RuntimeException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        $this->info(sprintf(
            '%s is now on %s at %s per %s, billed from its Stripe balance.',
            $gym->name,
            $package->name,
            PlatformCurrency::format($result['amount'], $result['currency']),
            $period === 'yearly' ? 'year' : 'month'
        ));

        $this->table(['Field', 'Value'], [
            ['Subscription', $result['subscription_id']],
            ['Price', $result['price_id']],
            ['Payment method', $result['payment_method_id']],
        ]);

        return self::SUCCESS;
    }

    protected function resolveGym(string $identifier): ?Gym
    {
        $identifier = trim($identifier);
        if ($identifier === '') {
            return null;
        }

        if (ctype_digit($identifier)) {
            return Gym::query()->find((int) $identifier);
        }

        return Gym::query()->where('uuid', $identifier)->first();
    }

    protected function resolvePackage(Gym $gym, string $identifier): ?GymPackage
    {
        if ($identifier === '') {
            return $gym->gym_package_id !== null
                ? GymPackage::query()->find((int) $gym->gym_package_id)
                : null;
        }

        if (ctype_digit($identifier)) {
            return GymPackage::query()->find((int) $identifier);
        }

        return GymPackage::query()->where('code', $identifier)->first();
    }
}
