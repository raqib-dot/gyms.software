<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * A double-click on "Create account" used to make two gyms and two
     * owners on one email. When the owner then paid on one of them, signing
     * in could still find the other, unpaid one and ask them to pay again,
     * with no way to reach the gym they paid for.
     *
     * This soft-deletes only that unpaid twin: an owner made within ten
     * minutes of a paid owner on the same email (the signup form refuses a
     * known email, so only the double-click race makes such a pair), never
     * paid, with no subscription and nobody else on its gym. Every change is
     * logged, and running it again changes nothing.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy.
        try {
            if (! Schema::hasTable('users')
                || ! Schema::hasTable('gyms')
                || ! Schema::hasColumn('users', 'deleted_at')
                || ! Schema::hasColumn('users', 'onboarding_checkout_completed_at')) {
                return;
            }

            $paidOwners = DB::table('users')
                ->where('role', 'gym_owner')
                ->whereNull('deleted_at')
                ->whereNotNull('onboarding_checkout_completed_at')
                ->whereNotNull('created_at')
                ->get(['id', 'email', 'gym_id', 'created_at']);

            foreach ($paidOwners as $paidOwner) {
                $email = mb_strtolower(trim((string) $paidOwner->email));
                if ($email === '') {
                    continue;
                }

                $createdAt = Carbon::parse($paidOwner->created_at);

                $twins = DB::table('users')
                    ->where('role', 'gym_owner')
                    ->whereNull('deleted_at')
                    ->where('id', '!=', $paidOwner->id)
                    ->whereRaw('LOWER(TRIM(email)) = ?', [$email])
                    ->where('account_status', 'pre_onboarding')
                    ->whereNull('onboarding_checkout_completed_at')
                    ->whereBetween('created_at', [
                        $createdAt->copy()->subMinutes(10),
                        $createdAt->copy()->addMinutes(10),
                    ])
                    ->get(['id', 'gym_id']);

                foreach ($twins as $twin) {
                    if (! $this->gymWasNeverUsed((int) $twin->gym_id, (int) $twin->id, (int) $paidOwner->gym_id)) {
                        continue;
                    }

                    $retired = DB::table('users')
                        ->where('id', $twin->id)
                        ->whereNull('deleted_at')
                        ->update(['deleted_at' => now(), 'updated_at' => now()]);

                    if ($retired > 0) {
                        Log::info('Retired the unpaid twin owner left by a double signup, so sign-in finds the paid account.', [
                            'retired_user_id' => (int) $twin->id,
                            'retired_gym_id' => (int) $twin->gym_id,
                            'paid_user_id' => (int) $paidOwner->id,
                            'paid_gym_id' => (int) $paidOwner->gym_id,
                        ]);
                    }
                }
            }
        } catch (\Throwable $e) {
            Log::error('Retiring unpaid double-signup owners failed during migrate. It will not retry by itself; owners already retired stay retired.', [
                'connection' => DB::getDefaultConnection(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the retired rows only ever held an unpaid signup.
     */
    public function down(): void
    {
    }

    /**
     * The twin's gym is not the paid one, was never paid for or subscribed,
     * and has nobody on it but the twin owner.
     */
    private function gymWasNeverUsed(int $gymId, int $twinUserId, int $paidGymId): bool
    {
        if ($gymId <= 0 || $gymId === $paidGymId) {
            return false;
        }

        $gym = DB::table('gyms')->where('id', $gymId)->first(['id', 'stripe_subscription_id', 'settings']);
        if ($gym === null || trim((string) ($gym->stripe_subscription_id ?? '')) !== '') {
            return false;
        }

        // Settings we cannot read might hold a payment, so leave that gym be.
        $rawSettings = trim((string) ($gym->settings ?? ''));
        $settings = $rawSettings === '' ? [] : json_decode($rawSettings, true);
        if (! is_array($settings)
            || strtolower(trim((string) data_get($settings, 'onboarding.initial_payment.status', ''))) === 'paid') {
            return false;
        }

        return ! DB::table('users')
            ->where('gym_id', $gymId)
            ->where('id', '!=', $twinUserId)
            ->exists();
    }
};
