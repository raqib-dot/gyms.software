<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Plans set up before this date were always in the gym's currency.
     */
    private const WRONG_CURRENCY_FROM = '2026-09-26 00:00:00';

    /**
     * List Direct Debit instalment plans that may collect the wrong amount.
     * Nothing is changed.
     *
     * From 26 September 2026 until this release, a plan on a mandate in a
     * different currency from the gym's was set up in the mandate's currency
     * with the numbers staff typed in the gym's currency. At a EUR gym, 300
     * on a GBP mandate became £300 instead of €300. GoCardless keeps
     * collecting those plans, and the app has no exchange rate to put them
     * right. Each one still pending or active is written to the log with its
     * gym, so the gym can be asked to cancel it and set it up again.
     *
     * There is no copy for gyms on their own database: that database has no
     * gyms table to compare each plan with.
     */
    public function up(): void
    {
        // A check that fails must not stop the deploy.
        try {
            if (! Schema::hasTable('member_billing_profiles') || ! Schema::hasTable('gyms')) {
                return;
            }

            foreach (['gym_id', 'user_id', 'provider', 'metadata'] as $column) {
                if (! Schema::hasColumn('member_billing_profiles', $column)) {
                    return;
                }
            }

            if (! Schema::hasColumn('gyms', 'currency')) {
                return;
            }

            $from = Carbon::parse(self::WRONG_CURRENCY_FROM, 'UTC');
            $gymCurrencies = [];
            $plans = [];

            DB::table('member_billing_profiles')
                ->where('provider', 'gocardless')
                ->whereNotNull('metadata')
                ->select(['id', 'gym_id', 'user_id', 'metadata'])
                ->chunkById(200, function ($profiles) use ($from, &$gymCurrencies, &$plans): void {
                    foreach ($profiles as $profile) {
                        $metadata = is_string($profile->metadata) ? json_decode($profile->metadata, true) : null;
                        $schedules = is_array($metadata) ? ($metadata['instalment_schedules'] ?? null) : null;
                        if (! is_array($schedules) || $schedules === []) {
                            continue;
                        }

                        $gymId = (int) $profile->gym_id;
                        if (! array_key_exists($gymId, $gymCurrencies)) {
                            // As GoCardlessInstalmentScheduleService reads it.
                            $currency = strtoupper(trim((string) (DB::table('gyms')->where('id', $gymId)->value('currency') ?? '')));
                            $gymCurrencies[$gymId] = preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'GBP';
                        }

                        foreach ($schedules as $scheduleId => $entry) {
                            if (! is_array($entry)) {
                                continue;
                            }

                            $status = strtolower(trim((string) ($entry['status'] ?? '')));
                            $planCurrency = strtoupper(trim((string) ($entry['currency'] ?? '')));
                            if (! in_array($status, ['pending', 'active'], true)
                                || $planCurrency === ''
                                || $planCurrency === $gymCurrencies[$gymId]) {
                                continue;
                            }

                            // A plan whose date cannot be read is listed.
                            try {
                                $createdAt = trim((string) ($entry['created_at'] ?? ''));
                                if ($createdAt !== '' && Carbon::parse($createdAt)->lt($from)) {
                                    continue;
                                }
                            } catch (\Throwable) {
                            }

                            $plans[] = [
                                'gym_id' => $gymId,
                                'member_billing_profile_id' => (int) $profile->id,
                                'user_id' => (int) $profile->user_id,
                                'schedule_id' => (string) ($entry['id'] ?? $scheduleId),
                                'status' => $status,
                                'plan_currency' => $planCurrency,
                                'gym_currency' => $gymCurrencies[$gymId],
                                'total_amount_minor' => (int) ($entry['total_amount_minor'] ?? 0),
                                'created_at' => $entry['created_at'] ?? null,
                            ];
                        }
                    }
                });

            if ($plans !== []) {
                Log::warning("GoCardless instalment plans set up in a different currency from the gym's. Ask each gym to cancel the plan in GoCardless and set it up again.", [
                    'plans' => $plans,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Could not list GoCardless instalment plans in another currency during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: nothing was changed.
     */
    public function down(): void
    {
    }
};
