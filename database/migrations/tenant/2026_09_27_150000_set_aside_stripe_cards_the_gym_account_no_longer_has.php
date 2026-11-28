<?php

use App\Models\MemberBillingProfile;
use App\Services\StripeMemberBillingService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Gyms that moved to another Stripe account before cards were tied to an
     * account kept their members' old customer and card ids. Every renewal
     * then failed with "No such customer", every retry failed the same way,
     * and the member could not add a new card either, because Checkout was
     * handed the same missing customer.
     *
     * Where a failed card payment shows Stripe saying that about the very
     * customer or card still on file, those ids are set aside, as the charge
     * does itself from now on: the member is asked to add a card, and a new
     * customer is made on the gym's account when they do. Their memberships
     * that renew by themselves are marked as needing a card, so the portal
     * and kiosk ask before the due date. Nothing else is touched, and a card
     * saved since is left alone. Running it again finds nothing, as the ids
     * it looks for are gone.
     *
     * Stripe gives the same error when a key in the wrong mode was used ("a
     * similar object exists in live mode"). The card is fine then, so those
     * failures are skipped.
     *
     * This is the copy for a gym on its own database: tenant:migrate runs it
     * against the gym's schema, where its payments and billing profiles live.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy. The runtime check
        // catches the same cards on their next charge anyway.
        try {
            if (! Schema::hasTable('payments') || ! Schema::hasTable('member_billing_profiles')) {
                return;
            }

            $connection = DB::getDefaultConnection();
            $stripe = app(StripeMemberBillingService::class);
            $seen = [];

            $failures = DB::table('payments')
                ->where('payment_provider', 'stripe')
                ->where('status', 'failed')
                ->where('created_at', '>=', now()->subYear())
                ->where(function ($query): void {
                    $query->where('failure_reason', 'like', '%No such customer%')
                        ->orWhere('failure_reason', 'like', '%No such PaymentMethod%')
                        ->orWhere('failure_reason', 'like', '%No such payment_method%');
                })
                ->where('failure_reason', 'not like', '%similar object exists in%')
                ->orderByDesc('id')
                ->get(['id', 'gym_id', 'user_id', 'failure_reason']);

            foreach ($failures as $failure) {
                $key = (int) $failure->gym_id.':'.(int) $failure->user_id;
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;

                $profile = MemberBillingProfile::on($connection)
                    ->withoutGlobalScopes()
                    ->where('gym_id', (int) $failure->gym_id)
                    ->where('user_id', (int) $failure->user_id)
                    ->where('provider', 'stripe')
                    ->first();

                if (! $profile) {
                    continue;
                }

                // Only when Stripe named the id still on file, in the quotes
                // it puts round it: "No such customer: 'cus_123'".
                $reason = (string) $failure->failure_reason;
                $customerId = trim((string) $profile->provider_customer_id);
                $paymentMethodId = trim((string) data_get($profile->metadata, 'payment_method_id', ''));
                $customerNamed = $customerId !== '' && str_contains($reason, "'".$customerId."'");
                $cardNamed = $paymentMethodId !== '' && str_contains($reason, "'".$paymentMethodId."'");

                if (! $customerNamed && ! $cardNamed) {
                    continue;
                }

                // When only the card was named, the customer is fine and stays.
                if (! $stripe->retireProfileIds($profile, null, StripeMemberBillingService::SET_ASIDE_MISSING_AT_STRIPE, customerToo: $customerNamed)) {
                    continue;
                }

                try {
                    $stripe->askForCardWhereNoneLeft($profile);
                } catch (\Throwable $e) {
                    Log::warning('Could not mark memberships as needing a card after setting a Stripe card aside', [
                        'gym_id' => (int) $failure->gym_id,
                        'user_id' => (int) $failure->user_id,
                        'error' => $e->getMessage(),
                    ]);
                }

                Log::warning('Set aside a saved Stripe card the gym\'s account no longer has; the member is asked to add a card', [
                    'gym_id' => (int) $failure->gym_id,
                    'user_id' => (int) $failure->user_id,
                    'payment_id' => (int) $failure->id,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Setting aside Stripe cards the gym account no longer has failed during migrate', [
                'database' => DB::connection()->getDatabaseName(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the ids are kept in the profile's metadata.
     */
    public function down(): void
    {
    }
};
