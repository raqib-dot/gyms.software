<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Skip Billing marked the gym's owners past checkout only on the admin
     * node. For a gym hosted on a client node the owner signs in there, where
     * they were still waiting for checkout, so sign-in sent them to pay for a
     * package although the admin had been told they could sign in.
     *
     * This runs on every node and does what Skip Billing now does on the
     * gym's own node: for gyms whose billing is skipped and that Stripe does
     * not bill, owners still stuck before checkout are marked past it. Owners
     * in any other state are left alone. Running it again changes nothing.
     *
     * It is a repair, so it stays narrow: an owner who is switched off (an
     * admin may have suspended them) is not switched back on, and an email
     * address nobody verified is not marked verified.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy.
        try {
            if (! Schema::hasTable('users')
                || ! Schema::hasTable('gyms')
                || ! Schema::hasColumn('users', 'onboarding_checkout_completed_at')
                || ! Schema::hasColumn('users', 'account_status')) {
                return;
            }

            $now = now();

            DB::table('gyms')
                ->whereNull('deleted_at')
                ->where(fn ($query) => $query->whereNull('stripe_subscription_id')->orWhere('stripe_subscription_id', ''))
                ->whereNotNull('settings')
                ->orderBy('id')
                ->get(['id', 'settings'])
                ->each(function (object $gym) use ($now): void {
                    $settings = json_decode((string) $gym->settings, true);
                    $skipped = is_array($settings) ? data_get($settings, 'billing.skipped') : null;
                    if (! is_array($skipped) || $skipped === []) {
                        return;
                    }

                    $owners = DB::table('users')
                        ->where('gym_id', $gym->id)
                        ->where('role', 'gym_owner')
                        ->whereNull('deleted_at')
                        ->where('account_status', 'pre_onboarding')
                        ->whereNull('onboarding_checkout_completed_at')
                        ->where('is_active', true)
                        ->get(['id', 'onboarding_completed_at', 'approved_at']);

                    foreach ($owners as $owner) {
                        DB::table('users')->where('id', $owner->id)->update([
                            'onboarding_checkout_completed_at' => $now,
                            'onboarding_completed_at' => $owner->onboarding_completed_at ?? $now,
                            'approved_at' => $owner->approved_at ?? $now,
                            'account_status' => 'active',
                            'updated_at' => $now,
                        ]);

                        Log::info('Owner of a gym on skipped billing marked past checkout', [
                            'gym_id' => $gym->id,
                            'user_id' => $owner->id,
                        ]);
                    }
                });
        } catch (\Throwable $e) {
            Log::warning('Could not mark owners of skipped-billing gyms past checkout', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: owners marked past checkout stay able to sign in.
    }
};
