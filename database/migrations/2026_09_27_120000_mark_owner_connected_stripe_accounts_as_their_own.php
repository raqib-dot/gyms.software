<?php

use App\Models\GymPaymentConnection;
use App\Services\StripeConnectedAccountService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;

/**
 * A gym that had an account the platform created, then pressed Connect with
 * Stripe and signed in to an account of its own, kept the label "platform
 * created" on its row. The platform fee was then added to charges on the
 * gym's own account, which the platform has no claim to.
 *
 * Signing in to a different account now relabels the row. This puts right
 * the rows it missed. Only that sign-in leaves an access token or its token
 * details on a row: an account the platform creates is charged with the
 * platform key and never has either. Running it again finds nothing to
 * change.
 *
 * A row where the owner signed in to the very account the platform created
 * looks the same, and nothing on it says which account it was before. Such
 * a row is relabelled too, and logged: the platform then takes no fee from
 * an account it created, which is the safer mistake than taking one from an
 * account the gym owns.
 */
return new class extends Migration
{
    public function up(): void
    {
        // A repair that fails must not stop the deploy. The rows stay as they
        // were and this can be run again once the cause is fixed.
        try {
            if (!GymPaymentConnection::storageReady(false)) {
                return;
            }

            $rows = GymPaymentConnection::query()
                ->where('provider', 'stripe')
                ->where('connection_type', StripeConnectedAccountService::CONNECTION_TYPE_PLATFORM)
                ->get();

            foreach ($rows as $row) {
                $metadata = is_array($row->metadata) ? $row->metadata : [];
                $cameFromOwnerSignIn = $row->getRawOriginal('access_token') !== null
                    || array_key_exists('token_type', $metadata)
                    || array_key_exists('stripe_publishable_key', $metadata);

                if (!$cameFromOwnerSignIn) {
                    continue;
                }

                $row->forceFill([
                    'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_OAUTH,
                ])->save();

                Log::warning('Stripe account the owner connected themselves was labelled platform created; relabelled so no platform fee is taken from it', [
                    'gym_payment_connection_id' => $row->id,
                    'gym_id' => $row->gym_id,
                    'provider_account_id' => $row->provider_account_id,
                    'status' => $row->status,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Relabelling owner-connected Stripe accounts failed during migrate', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the old label was wrong.
     */
    public function down(): void
    {
    }
};
