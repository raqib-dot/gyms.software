<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\User;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Instalment plans (GoCardless Instalments API) on a member's existing
 * Direct Debit mandate: a fixed total split into a run of collections.
 *
 * Each plan is kept on the billing profile's metadata under
 * `instalment_schedules`, keyed by the GoCardless schedule id. The webhook
 * moves its status on as GoCardless reports it, and the payments a plan
 * collects arrive as ordinary Payment rows tagged with the schedule id.
 */
class GoCardlessInstalmentScheduleService
{
    public const MIN_INSTALMENTS = 2;

    public const MAX_INSTALMENTS = 24;

    public const INTERVAL_UNITS = ['weekly', 'monthly'];

    /** Schedules GoCardless will still let us cancel. */
    private const CANCELLABLE_STATUSES = ['pending', 'active'];

    public function __construct(
        private readonly GoCardlessClientFactory $clientFactory,
        private readonly GoCardlessAdvancedFeaturesService $advancedFeatures,
    ) {}

    /**
     * Split a total into `$count` instalments in minor units. The amounts
     * always add up to the total exactly; any leftover pennies go on the
     * first instalment.
     *
     * @return array<int, int>
     */
    public static function splitAmounts(int $totalMinor, int $count): array
    {
        if ($count < 1 || $totalMinor < $count) {
            throw new RuntimeException('The total is too small to split into '.$count.' instalments.');
        }

        $base = intdiv($totalMinor, $count);
        $amounts = array_fill(0, $count, $base);
        $amounts[0] += $totalMinor - ($base * $count);

        return $amounts;
    }

    /**
     * @return array<string, mixed> The stored schedule entry.
     */
    public function create(
        MemberBillingProfile $profile,
        string $name,
        float $totalAmount,
        int $count,
        string $intervalUnit,
        int $interval,
        Carbon $startDate,
        User $by,
    ): array {
        $name = trim($name);
        $intervalUnit = strtolower(trim($intervalUnit));

        if ($name === '') {
            throw new RuntimeException('Give the instalment plan a name.');
        }
        if ($count < self::MIN_INSTALMENTS || $count > self::MAX_INSTALMENTS) {
            throw new RuntimeException('An instalment plan needs between '.self::MIN_INSTALMENTS.' and '.self::MAX_INSTALMENTS.' instalments.');
        }
        if (! in_array($intervalUnit, self::INTERVAL_UNITS, true)) {
            throw new RuntimeException('Instalments can be collected weekly or monthly.');
        }
        if ($interval < 1) {
            throw new RuntimeException('The gap between instalments must be at least 1.');
        }
        if ($startDate->copy()->startOfDay()->lt(Carbon::today())) {
            throw new RuntimeException('The first instalment cannot be in the past.');
        }

        $mandateId = trim((string) $profile->provider_mandate_id);
        $mandateStatus = strtolower(trim((string) $profile->mandate_status));
        if ($mandateId === '' || ! in_array($mandateStatus, GoCardlessStatusLabels::COLLECTABLE_MANDATE_STATUSES, true)) {
            throw new RuntimeException('This member needs an active Direct Debit mandate before an instalment plan can be set up.');
        }

        $totalMinor = (int) round($totalAmount * 100);
        $amounts = self::splitAmounts($totalMinor, $count);

        $client = $this->client($profile);

        // Staff type the total in the gym's currency: the form shows the
        // gym's symbol. GoCardless collects a plan in the mandate's currency
        // and takes the numbers as they are, so at a EUR gym "300" on a GBP
        // mandate became £300 instead of €300. There is no exchange rate to
        // convert with, so a plan on a mandate in another currency is refused
        // before anything is sent. When the mandate cannot be read, the gym's
        // currency is sent and GoCardless refuses a mismatch itself.
        $currency = $this->currencyForGym($profile);
        $mandateCurrency = $this->currencyForMandate($client, $mandateId);
        if ($mandateCurrency !== null && $mandateCurrency !== $currency) {
            throw new RuntimeException(sprintf(
                "This member's Direct Debit is in %s, but your gym's currency is %s. The plan was not set up, so the member is not charged the wrong amount. If your gym's currency is wrong, change it in Settings and try again. Otherwise, set up the plan in your GoCardless dashboard.",
                $mandateCurrency,
                $currency,
            ));
        }

        $params = [
            'name' => Str::limit($name, 100, ''),
            'currency' => $currency,
            'total_amount' => $totalMinor,
            'instalments' => [
                'start_date' => $startDate->toDateString(),
                'interval_unit' => $intervalUnit,
                'interval' => $interval,
                'amounts' => $amounts,
            ],
            'links' => [
                'mandate' => $mandateId,
            ],
            // GoCardless allows three metadata keys, all strings.
            'metadata' => [
                'gym_id' => (string) $profile->gym_id,
                'profile_id' => (string) $profile->id,
                'created_by' => (string) $by->id,
            ],
        ];

        if ($this->advancedFeatures->isSuccessPlusEnabled()) {
            $params['retry_if_possible'] = true;
        }

        // The app fee is taken from every instalment, so work it out on the
        // smallest one: it then stays inside GoCardless's 50% cap on each.
        $appFeeMinor = $this->advancedFeatures->appFeeMinorForAmount(min($amounts) / 100);
        if ($appFeeMinor !== null) {
            $params['app_fee'] = $appFeeMinor;
        }

        try {
            $schedule = $client->instalmentSchedules()->createWithSchedule([
                'params' => $params,
                // A double-click on the same plan the same day is one plan.
                'headers' => [
                    'Idempotency-Key' => hash('sha256', 'instalments|'.$profile->id.'|'.(json_encode($params) ?: '').'|'.now()->toDateString()),
                ],
            ]);
        } catch (\Throwable $exception) {
            Log::warning('GoCardless instalment schedule could not be created', [
                'profile_id' => $profile->id,
                'gym_id' => $profile->gym_id,
                'error' => $exception->getMessage(),
            ]);

            throw new RuntimeException('GoCardless rejected the instalment plan: '.$exception->getMessage());
        }

        $scheduleId = trim((string) data_get($schedule, 'id', ''));
        if ($scheduleId === '') {
            throw new RuntimeException('GoCardless did not return an instalment schedule id.');
        }

        $now = now()->toIso8601String();
        $entry = [
            'id' => $scheduleId,
            'name' => $name,
            'status' => trim((string) data_get($schedule, 'status', '')) ?: 'pending',
            'total_amount_minor' => $totalMinor,
            'currency' => $currency,
            'instalment_count' => $count,
            'interval_unit' => $intervalUnit,
            'interval' => $interval,
            'start_date' => $startDate->toDateString(),
            'created_at' => $now,
            'updated_at' => $now,
            'created_by_user_id' => (int) $by->id,
            'created_by_name' => (string) $by->name,
            'status_reason' => null,
        ];

        $profile->refresh();
        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $metadata['instalment_schedules'][$scheduleId] = $entry;
        $profile->forceFill(['metadata' => $metadata])->save();

        return $entry;
    }

    /**
     * @return array<string, mixed> The updated schedule entry.
     */
    public function cancel(MemberBillingProfile $profile, string $scheduleId): array
    {
        $scheduleId = trim($scheduleId);
        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $entry = $metadata['instalment_schedules'][$scheduleId] ?? null;

        if (! is_array($entry)) {
            throw new RuntimeException('That instalment plan does not belong to this member.');
        }
        if (! in_array((string) ($entry['status'] ?? ''), self::CANCELLABLE_STATUSES, true)) {
            throw new RuntimeException('This instalment plan has already ended and cannot be cancelled.');
        }

        $client = $this->client($profile);

        try {
            $schedule = $client->instalmentSchedules()->cancel($scheduleId);
        } catch (\Throwable $exception) {
            Log::warning('GoCardless instalment schedule could not be cancelled', [
                'profile_id' => $profile->id,
                'schedule_id' => $scheduleId,
                'error' => $exception->getMessage(),
            ]);

            throw new RuntimeException('GoCardless rejected the cancellation: '.$exception->getMessage());
        }

        $profile->refresh();
        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $entry = array_merge($metadata['instalment_schedules'][$scheduleId] ?? $entry, [
            'status' => trim((string) data_get($schedule, 'status', '')) ?: 'cancelled',
            'updated_at' => now()->toIso8601String(),
        ]);
        $metadata['instalment_schedules'][$scheduleId] = $entry;
        $profile->forceFill(['metadata' => $metadata])->save();

        return $entry;
    }

    public static function isCancellable(array $entry): bool
    {
        return in_array((string) ($entry['status'] ?? ''), self::CANCELLABLE_STATUSES, true);
    }

    private function client(MemberBillingProfile $profile): object
    {
        $connection = GymPaymentConnection::findForGym((int) $profile->gym_id, 'gocardless', 'connected', latest: true);
        if ($connection === null) {
            throw new RuntimeException('This gym does not have a connected GoCardless account.');
        }

        $client = $this->clientFactory->makeForConnection($connection);
        if (! method_exists($client, 'instalmentSchedules')) {
            throw new RuntimeException('The GoCardless client does not support instalment plans.');
        }

        return $client;
    }

    /**
     * The currency a mandate collects in, read from its Direct Debit scheme.
     * Null when GoCardless cannot be asked or the scheme is not one we know.
     */
    private function currencyForMandate(object $client, string $mandateId): ?string
    {
        if (! method_exists($client, 'mandates')) {
            return null;
        }

        try {
            $scheme = strtolower(trim((string) data_get($client->mandates()->get($mandateId), 'scheme', '')));
        } catch (\Throwable) {
            return null;
        }

        return match ($scheme) {
            'bacs', 'faster_payments' => 'GBP',
            'sepa_core', 'sepa_cor1', 'sepa_credit_transfer' => 'EUR',
            'ach' => 'USD',
            'pad' => 'CAD',
            'becs', 'pay_to' => 'AUD',
            'becs_nz' => 'NZD',
            'autogiro' => 'SEK',
            'betalingsservice' => 'DKK',
            default => null,
        };
    }

    private function currencyForGym(MemberBillingProfile $profile): string
    {
        $currency = strtoupper(trim((string) (Gym::query()->whereKey($profile->gym_id)->value('currency') ?? '')));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'GBP';
    }
}
