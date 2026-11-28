<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Void "Pay at reception" bills from the sign-in kiosk whose debt was
     * already paid another way.
     *
     * A member who missed a payment and tapped "Pay at reception" got a bill
     * on the till's pay-at-counter list. Paying at the kiosk afterwards, or
     * a Direct Debit retry going through, left that bill open, and reception
     * charged the same money again (and added a period, since the membership
     * no longer owed anything). A bill is voided here only when the
     * membership owes nothing now (not past due, not waiting for reception)
     * and a succeeded payment for it came in after the bill was raised.
     * Running it twice changes nothing: a voided bill is no longer open.
     *
     * This is the copy for a gym on its own database: tenant:migrate runs it
     * against the gym's schema, where its sales and payments live.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way.
        try {
            if (! Schema::hasTable('transactions') || ! Schema::hasTable('memberships') || ! Schema::hasTable('payments')) {
                return;
            }

            if (! Schema::hasColumn('transactions', 'voided_at') || ! Schema::hasColumn('memberships', 'billing_state')) {
                return;
            }

            $voided = 0;

            DB::table('transactions')
                ->where('source', 'kiosk_pending_recall')
                ->where('payment_status', 'pending')
                ->whereIn('status', ['pending', 'awaiting_reception_payment'])
                ->whereNotNull('membership_id')
                ->chunkById(200, function ($bills) use (&$voided): void {
                    foreach ($bills as $bill) {
                        try {
                            if ($this->repair($bill)) {
                                $voided++;
                            }
                        } catch (\Throwable $e) {
                            Log::warning('Could not void a paid kiosk reception bill during migrate.', [
                                'transaction_id' => (int) $bill->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                });

            if ($voided > 0) {
                Log::info('Voided kiosk reception bills that were already paid another way.', ['transactions' => $voided]);
            }
        } catch (\Throwable $e) {
            Log::error('Could not void paid kiosk reception bills during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: these bills were already paid.
     */
    public function down(): void
    {
    }

    private function repair(object $bill): bool
    {
        // Only the renewal screen's bills. A sign-up or a staff sale handed
        // to the till is for something not yet paid for.
        $payload = json_decode((string) ($bill->staff_notes ?? ''), true);
        if (! is_array($payload) || ($payload['origin'] ?? null) !== 'kiosk_checkin_renewal') {
            return false;
        }

        $membership = DB::table('memberships')
            ->where('id', (int) $bill->membership_id)
            ->where('gym_id', (int) $bill->gym_id)
            ->first(['id', 'status', 'billing_state']);

        if (! $membership
            || (string) $membership->billing_state === 'past_due'
            || (string) $membership->status === 'awaiting_reception_payment') {
            return false;
        }

        $paidSince = DB::table('payments')
            ->where('gym_id', (int) $bill->gym_id)
            ->where('membership_id', (int) $membership->id)
            ->where('status', 'succeeded')
            ->where('created_at', '>', $bill->created_at)
            ->exists();

        if (! $paidSince) {
            return false;
        }

        return DB::table('transactions')
            ->where('id', (int) $bill->id)
            ->where('payment_status', 'pending')
            ->whereIn('status', ['pending', 'awaiting_reception_payment'])
            ->update([
                'status' => 'voided',
                'voided_at' => now(),
                'void_reason' => 'Paid another way before reception took the payment.',
                'updated_at' => now(),
            ]) > 0;
    }
};
