<?php

use App\Models\GymPackageAddon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A paid add-on is an item on the gym's platform subscription. Add-ons are
 * now released the moment a gym leaves its subscription, but a gym whose
 * subscription ended before that change still has its rows: active, with the
 * item id of the subscription that is gone.
 *
 * When such a gym subscribes again the new subscription carries the package
 * price only, so those add-ons would be on with nothing billing them, and
 * every change or cancel would fail against the dead item.
 *
 * A gym with no subscription cannot have a live item, so every row of such a
 * gym that still names one is released here, the same way the Gym updated
 * hook releases them. Nothing is sent to Stripe: the items went with the
 * subscription. Rows with no item were never on a subscription and are left
 * alone, and so is every gym that has a subscription.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! GymPackageAddon::storageReady(false)
            || ! Schema::hasTable('gyms')
            || ! Schema::hasColumn('gyms', 'stripe_subscription_id')) {
            return;
        }

        $addons = DB::connection((new GymPackageAddon())->getConnectionName());

        $gymIds = $addons->table('gym_package_addons')
            ->whereNotNull('stripe_subscription_item_id')
            ->where('stripe_subscription_item_id', '!=', '')
            ->distinct()
            ->pluck('gym_id')
            ->map(fn ($id): int => (int) $id)
            ->all();

        foreach (array_chunk($gymIds, 200) as $chunk) {
            // Closed gyms too: a restored gym would come back with the rows.
            $unsubscribed = DB::table('gyms')
                ->whereIn('id', $chunk)
                ->get(['id', 'stripe_subscription_id'])
                ->filter(fn (object $gym): bool => trim((string) ($gym->stripe_subscription_id ?? '')) === '')
                ->map(fn (object $gym): int => (int) $gym->id)
                ->all();

            if ($unsubscribed === []) {
                continue;
            }

            $rows = $addons->table('gym_package_addons')
                ->whereIn('gym_id', $unsubscribed)
                ->whereNotNull('stripe_subscription_item_id')
                ->where('stripe_subscription_item_id', '!=', '')
                ->get(['id', 'gym_id', 'key', 'stripe_subscription_item_id']);

            foreach ($rows as $row) {
                $addons->table('gym_package_addons')
                    ->where('id', $row->id)
                    ->update([
                        'status' => 'inactive',
                        'quantity' => 0,
                        'stripe_subscription_item_id' => null,
                        'last_error' => null,
                        'cancelled_at' => now(),
                        'updated_at' => now(),
                    ]);

                Log::info('Package add-on released because the subscription it was billed on had already ended', [
                    'gym_id' => (int) $row->gym_id,
                    'addon' => (string) $row->key,
                    'stripe_subscription_item_id' => (string) $row->stripe_subscription_item_id,
                ]);
            }
        }
    }

    public function down(): void
    {
        // The items these rows named no longer exist in Stripe. Putting the
        // ids back would switch the add-ons on again with nothing billing them.
    }
};
