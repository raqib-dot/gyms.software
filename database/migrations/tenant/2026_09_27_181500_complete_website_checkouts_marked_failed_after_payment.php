<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const REPAIR = '2026_09_27_181500_complete_website_checkouts_marked_failed_after_payment';

    /**
     * Mark website checkouts completed where the buyer paid but the checkout
     * was left saying it failed.
     *
     * Refreshing the return page while the first request was still taking a
     * PayPal payment made a second request that PayPal refused, and it wrote
     * "failed" over the checkout the first request had just completed. The
     * payment and membership were recorded, but the buyer's page said the
     * checkout did not go through and offered to pay again. A checkout only
     * gets a payment row when it completes, so a failed checkout with a
     * succeeded payment naming it was completed. Running it twice changes
     * nothing: a repaired checkout is no longer failed.
     *
     * This is the copy for a gym on its own database: tenant:migrate runs it
     * against the gym's schema, where its checkouts and payments live.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way.
        try {
            if (! Schema::hasTable('billing_intents') || ! Schema::hasTable('payments')) {
                return;
            }

            $repaired = 0;

            DB::table('billing_intents')
                ->where('status', 'failed')
                ->where('flow_type', 'new_member_purchase')
                ->whereIn('provider', ['paypal', 'stripe'])
                ->chunkById(200, function ($intents) use (&$repaired): void {
                    foreach ($intents as $intent) {
                        try {
                            if ($this->repair($intent)) {
                                $repaired++;
                            }
                        } catch (\Throwable $e) {
                            Log::warning('Could not repair a paid website checkout marked failed during migrate.', [
                                'billing_intent_id' => (int) $intent->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                });

            if ($repaired > 0) {
                Log::info('Marked paid website checkouts completed.', ['billing_intents' => $repaired]);
            }
        } catch (\Throwable $e) {
            Log::error('Could not repair paid website checkouts marked failed during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: these checkouts were paid for.
     */
    public function down(): void
    {
    }

    private function repair(object $intent): bool
    {
        $payment = DB::table('payments')
            ->where('gym_id', (int) $intent->gym_id)
            ->where('payment_provider', (string) $intent->provider)
            ->where('status', 'succeeded')
            ->where('metadata->intent_uuid', (string) $intent->uuid)
            ->orderBy('id')
            ->first();

        if (! $payment || ! $payment->membership_id) {
            return false;
        }

        $metadata = json_decode((string) ($intent->metadata ?? ''), true);
        $metadata = is_array($metadata) ? $metadata : [];
        $metadata['payment_provider'] = (string) $payment->payment_provider;
        $metadata['provider_payment_id'] = (string) $payment->provider_payment_id;
        $metadata['completed_via'] = 'hosted_checkout';
        $metadata['repaired_by'] = self::REPAIR;

        return DB::table('billing_intents')
            ->where('id', (int) $intent->id)
            ->where('status', 'failed')
            ->update([
                'status' => 'completed',
                'membership_id' => (int) $payment->membership_id,
                'user_id' => (int) $payment->user_id,
                'completed_at' => $payment->processed_at ?? $payment->created_at ?? now(),
                'failed_at' => null,
                'metadata' => json_encode($metadata),
                'updated_at' => now(),
            ]) > 0;
    }
};
