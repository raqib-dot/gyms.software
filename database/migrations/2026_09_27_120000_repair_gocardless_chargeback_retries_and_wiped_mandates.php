<?php

use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Support\Payments\PaymentRetryPolicy;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Put right two kinds of Direct Debit rows older code left wrong, once,
     * on every node as it deploys.
     *
     * - A payment the member charged back was queued for the gym's automatic
     *   retry, so the nightly run would take the disputed money again without
     *   asking. The queued retry is dropped, and so is the queued retry of a
     *   retry the sweep had already made of it. Each is marked as charged
     *   back, so saving a card or switching to automatic renewal does not
     *   charge it either. The member pays for it at the gym or in the
     *   portal; the payments ledger does not offer Retry on it. A retry the
     *   sweep made that GoCardless is still collecting cannot be stopped
     *   from here: it is marked the same way, so it is not tried again if
     *   it fails, and logged so support can cancel it in GoCardless.
     * - A checkout that only took a payment wrote an empty mandate over the
     *   member's billing profile. Their automatic Direct Debit memberships
     *   still carry the mandate, so it is put back on the profile, and the
     *   nightly run can charge it again instead of marking them unpaid for
     *   having nothing on file. Only when all of those memberships name the
     *   same mandate, the member has not saved a card since, and nothing
     *   recorded here says the mandate has ended. A member who owes more than
     *   the current period is left for the owner: with the mandate back, the
     *   nightly run would take one missed period a night, several Direct
     *   Debits in a week from a member our bug had locked out.
     *
     * Each step only touches rows that are still wrong and logs every one it
     * changes. Running it again does nothing.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way: the rows
        // stay as wrong as they were.
        try {
            $this->dropRetriesOfChargedBackPayments();
        } catch (\Throwable $e) {
            Log::error('Repair of charged-back payment retries failed during migrate.', ['error' => $e->getMessage()]);
        }

        try {
            $this->restoreWipedMandates();
        } catch (\Throwable $e) {
            Log::error('Repair of wiped GoCardless mandates failed during migrate.', ['error' => $e->getMessage()]);
        }
    }

    private function dropRetriesOfChargedBackPayments(): void
    {
        if (! Schema::hasTable('payments') || ! Schema::hasColumn('payments', 'next_retry_at')) {
            return;
        }

        Payment::query()
            ->withoutGlobalScope('gym')
            ->where('status', 'failed')
            ->chunkById(200, function ($payments): void {
                foreach ($payments as $payment) {
                    try {
                        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
                        $alreadyMarked = trim((string) ($metadata['charged_back_at'] ?? '')) !== '';
                        if ($alreadyMarked && $payment->next_retry_at === null) {
                            continue;
                        }

                        $chargedBackAt = $alreadyMarked
                            ? (string) $metadata['charged_back_at']
                            : $this->chargedBackAt($payment);
                        if ($chargedBackAt === null) {
                            continue;
                        }

                        $metadata['charged_back_at'] = $chargedBackAt;

                        $payment->forceFill([
                            'next_retry_at' => null,
                            'retry_count' => max((int) $payment->retry_count, PaymentRetryPolicy::forGym($payment->gym)->attempts),
                            'metadata' => $metadata,
                        ])->saveQuietly();

                        Log::info('Stopped automatic retries of a charged-back Direct Debit', [
                            'payment_id' => $payment->id,
                            'gym_id' => $payment->gym_id,
                        ]);
                    } catch (\Throwable $e) {
                        Log::warning('Could not drop the retry of a charged-back Direct Debit', [
                            'payment_id' => $payment->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });

        Payment::query()
            ->withoutGlobalScope('gym')
            ->where('payment_provider', 'gocardless')
            ->whereIn('status', ['pending', 'processing'])
            ->chunkById(200, function ($payments): void {
                foreach ($payments as $payment) {
                    try {
                        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
                        if (trim((string) ($metadata['charged_back_at'] ?? '')) !== ''
                            || (int) ($metadata['retry_of_payment_id'] ?? 0) <= 0) {
                            continue;
                        }

                        $chargedBackAt = $this->chargedBackAt($payment);
                        if ($chargedBackAt === null) {
                            continue;
                        }

                        $metadata['charged_back_at'] = $chargedBackAt;
                        $payment->forceFill(['metadata' => $metadata])->saveQuietly();

                        Log::warning('A retry of a charged-back Direct Debit is still being collected by GoCardless. Cancel it there if the member should not be charged again.', [
                            'payment_id' => $payment->id,
                            'gym_id' => $payment->gym_id,
                            'membership_id' => $payment->membership_id,
                            'provider_payment_id' => $payment->provider_payment_id,
                        ]);
                    } catch (\Throwable $e) {
                        Log::warning('Could not check a pending retry of a charged-back Direct Debit', [
                            'payment_id' => $payment->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });
    }

    /**
     * When this payment, or the one it retried (and so on back), was
     * charged back: the time to record, or null when none was.
     */
    private function chargedBackAt(Payment $payment): ?string
    {
        $seen = [];
        $current = $payment;

        // A retry names the payment it retried. The chain is short; the cap
        // only guards against a loop in bad data.
        for ($hop = 0; $hop < 20 && $current instanceof Payment; $hop++) {
            if (isset($seen[$current->id])) {
                return null;
            }
            $seen[$current->id] = true;

            $metadata = is_array($current->metadata) ? $current->metadata : [];
            if (trim((string) ($metadata['charged_back_at'] ?? '')) !== '') {
                return (string) $metadata['charged_back_at'];
            }

            // webhook_data has no cast, so it reads back as JSON text.
            $webhookData = $current->webhook_data;
            if (is_string($webhookData)) {
                $webhookData = json_decode($webhookData, true);
            }

            if ($current->payment_provider === 'gocardless'
                && (($metadata['gocardless_status'] ?? null) === 'charged_back' || data_get($webhookData, 'action') === 'charged_back')) {
                return (string) ($metadata['gocardless_status_at'] ?? now()->toIso8601String());
            }

            $retryOf = (int) ($metadata['retry_of_payment_id'] ?? 0);
            $current = $retryOf > 0
                ? Payment::query()->withoutGlobalScope('gym')->find($retryOf)
                : null;
        }

        return null;
    }

    private function restoreWipedMandates(): void
    {
        if (! MemberBillingProfile::storageReady(false) || ! Schema::hasTable('memberships')) {
            return;
        }

        MemberBillingProfile::query()
            ->withoutGlobalScope('gym')
            ->where('provider', 'gocardless')
            ->where(fn ($query) => $query->whereNull('provider_mandate_id')->orWhere('provider_mandate_id', ''))
            ->chunkById(200, function ($profiles): void {
                foreach ($profiles as $profile) {
                    try {
                        $memberships = Membership::query()
                            ->withoutGlobalScope('gym')
                            ->where('gym_id', $profile->gym_id)
                            ->where('user_id', $profile->user_id)
                            ->where('status', Membership::STATUS_ACTIVE)
                            ->where('auto_renew', true)
                            ->where('payment_method', 'direct_debit')
                            ->whereNotNull('gocardless_mandate_id')
                            ->where('gocardless_mandate_id', '!=', '')
                            ->get();

                        $mandateIds = $memberships->pluck('gocardless_mandate_id')->unique()->values();
                        if ($mandateIds->count() !== 1) {
                            continue;
                        }

                        $mandateId = (string) $mandateIds->first();

                        // Unpaid since before the current period, the nightly
                        // run would take every missed period, one a night,
                        // once the mandate is back. Whether to collect them
                        // is for the owner.
                        $behind = $memberships->first(fn (Membership $membership): bool => $this->owesMoreThanOnePeriod($membership));
                        if ($behind instanceof Membership) {
                            Log::warning('Left a wiped GoCardless mandate off the profile: the member owes more than one period. Ask the owner whether to collect them before putting it back.', [
                                'profile_id' => $profile->id,
                                'gym_id' => $profile->gym_id,
                                'user_id' => $profile->user_id,
                                'membership_id' => $behind->id,
                                'next_billing_date' => $behind->next_billing_date?->toDateString(),
                                'billing_state' => $behind->billing_state,
                                'mandate_id' => $mandateId,
                            ]);

                            continue;
                        }

                        // A card saved since is what the member pays with
                        // now. Putting the mandate back would put Direct
                        // Debit ahead of it again.
                        if ($this->memberHasSavedCard((int) $profile->gym_id, (int) $profile->user_id)) {
                            Log::info('Left a wiped GoCardless mandate off the profile: the member has saved a card since', [
                                'profile_id' => $profile->id,
                                'mandate_id' => $mandateId,
                            ]);

                            continue;
                        }

                        // While the mandate was missing from the profile its
                        // own webhooks found nothing to update, so a mandate
                        // that ended then still looks usable. The last payment
                        // taken on it says whether it did.
                        $lastPayment = $this->lastPaymentOnMandate($mandateId);
                        if ($this->mandateLooksEnded($lastPayment)) {
                            Log::info('Left a wiped GoCardless mandate off the profile: its last payment says it has ended', [
                                'profile_id' => $profile->id,
                                'mandate_id' => $mandateId,
                            ]);

                            continue;
                        }

                        $attributes = ['provider_mandate_id' => $mandateId];

                        // The wipe also set the status to pending_submission,
                        // so the GoCardless console and the member portal
                        // showed the mandate as still being set up. A payment
                        // that went through on it says it is active.
                        $status = strtolower(trim((string) $profile->mandate_status));
                        $statusWasWiped = $status === '' || $status === 'pending_submission';
                        if ($statusWasWiped && $lastPayment?->status === 'succeeded') {
                            $attributes['mandate_status'] = 'active';
                        } elseif ($statusWasWiped) {
                            Log::info('Put a wiped GoCardless mandate back without knowing its status: check it in GoCardless', [
                                'profile_id' => $profile->id,
                                'mandate_id' => $mandateId,
                                'mandate_status' => $profile->mandate_status,
                            ]);
                        }

                        $profile->forceFill($attributes)->saveQuietly();

                        Log::info('Put a wiped GoCardless mandate back on the member billing profile', [
                            'profile_id' => $profile->id,
                            'gym_id' => $profile->gym_id,
                            'user_id' => $profile->user_id,
                            'mandate_id' => $mandateId,
                            'mandate_status' => $attributes['mandate_status'] ?? $profile->mandate_status,
                        ]);
                    } catch (\Throwable $e) {
                        Log::warning('Could not restore a wiped GoCardless mandate', [
                            'profile_id' => $profile->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });
    }

    private function memberHasSavedCard(int $gymId, int $userId): bool
    {
        $card = MemberBillingProfile::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->where('user_id', $userId)
            ->where('provider', 'stripe')
            ->first();

        return $card !== null && trim((string) data_get($card->metadata, 'payment_method_id', '')) !== '';
    }

    /**
     * Whether the member is behind by more than the current period: the
     * period they are next due for ended before today, so the one after it
     * has started as well.
     */
    private function owesMoreThanOnePeriod(Membership $membership): bool
    {
        $nextDue = $membership->next_billing_date?->copy()->startOfDay();
        if ($nextDue === null) {
            return false;
        }

        // Without its plan a week is assumed, the shortest likely period,
        // so a doubtful case is left for the owner.
        $plan = MembershipPlan::query()
            ->withoutGlobalScope('gym')
            ->withTrashed()
            ->find((int) $membership->membership_plan_id)
            ?? new MembershipPlan(['billing_period' => 'weekly', 'billing_interval' => 1]);

        [, $owedPeriodEnd] = $plan->billingPeriodWindow($nextDue);

        return $owedPeriodEnd->lt(today()->startOfDay());
    }

    private function lastPaymentOnMandate(string $mandateId): ?Payment
    {
        if (! Schema::hasTable('payments')) {
            return null;
        }

        return Payment::query()
            ->withoutGlobalScope('gym')
            ->where('payment_provider', 'gocardless')
            ->where('provider_mandate_id', $mandateId)
            ->whereIn('status', ['succeeded', 'failed', 'cancelled'])
            ->orderByDesc('id')
            ->first();
    }

    private function mandateLooksEnded(?Payment $last): bool
    {
        if (! $last instanceof Payment || $last->status === 'succeeded') {
            return false;
        }

        $webhookData = $last->webhook_data;
        if (is_string($webhookData)) {
            $webhookData = json_decode($webhookData, true);
        }

        $cause = strtolower(trim((string) (data_get($webhookData, 'details.cause') ?: $last->failure_code)));

        return str_starts_with($cause, 'mandate_')
            || str_starts_with($cause, 'bank_account_')
            || in_array($cause, ['invalid_bank_details', 'direct_debit_not_enabled'], true);
    }

    /**
     * Nothing to undo: the old values were wrong.
     */
    public function down(): void
    {
    }
};
