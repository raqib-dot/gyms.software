<?php

namespace App\Console\Commands;

use App\Http\Controllers\KioskController;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\Payment;
use App\Services\StripeTerminalPaymentService;
use App\Services\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;

/**
 * Card reader payments a kiosk took and never finished recording.
 *
 * A kiosk renewal or sign-up on the card reader is charged first and written
 * afterwards, by one call from the tablet. When that call never arrives (the
 * tablet lost its network, was closed, or the request failed) the money is in
 * the gym's Stripe account and nothing says so. This runs every minute and:
 *
 * - asks Stripe where a reader payment got to once the reader's own time for
 *   it is up and the tablet has stopped asking, which also frees a reader
 *   left holding an amount nobody paid;
 * - records a paid renewal itself, through the same code and the same lock
 *   the kiosk uses, so it is written once whichever gets there first;
 * - flags anything it cannot record (a paid sign-up, whose form only the
 *   tablet had, or a renewal paid for another way meanwhile), once, with
 *   Log::error. That reaches Admin > Reports > Errors; the scheduler drops
 *   this command's output. The flag is taken off again if the payment is
 *   recorded later.
 *
 * The kiosk always gets the first go. Nothing paid is touched until a few
 * minutes after the card went through, counted from when the payment was
 * seen to succeed rather than when it was started: a member can take up to
 * four minutes to tap a handheld reader.
 */
class RecordKioskReaderRenewals extends Command
{
    protected $signature = 'kiosk:record-reader-renewals
        {--gym= : only this gym id}
        {--days=7 : how far back to look for paid payments}';

    protected $description = 'Record kiosk card reader renewals the kiosk never finished, and list any that need staff';

    /**
     * How long after the card went through the kiosk is left to record the
     * payment itself.
     */
    public const KIOSK_HEAD_START_SECONDS = 300;

    /**
     * A payment still waiting for a card after this long is not asked about
     * again every minute. Stripe has settled it long before.
     */
    private const UNSETTLED_LOOKBACK_HOURS = 24;

    /**
     * A payment started without an expiry (an old row) is looked up once it
     * is this old: well past the longest time a reader waits for a card.
     */
    private const UNSETTLED_WITHOUT_EXPIRY_MINUTES = 15;

    /** @var array<int, bool> gym id => Stripe cannot be reached for it */
    private array $connectionDown = [];

    public function handle(StripeTerminalPaymentService $terminalPayments): int
    {
        $days = max(1, (int) $this->option('days'));
        $gymId = $this->option('gym') !== null ? (int) $this->option('gym') : null;

        $this->clearFlagsNowRecorded($days, $gymId);

        $intents = $this->readerIntents($days, $gymId)
            ->where(function (Builder $query): void {
                $headStartEnded = now()->subSeconds(self::KIOSK_HEAD_START_SECONDS);

                // Paid, and the kiosk has had its turn since the card went
                // through.
                $query->where(function (Builder $paid) use ($headStartEnded): void {
                    $paid->where('status', StripeTerminalPaymentService::STATUS_SUCCEEDED)
                        ->where(function (Builder $settledAt) use ($headStartEnded): void {
                            $settledAt->where('completed_at', '<=', $headStartEnded)
                                ->orWhere(function (Builder $legacy) use ($headStartEnded): void {
                                    $legacy->whereNull('completed_at')->where('updated_at', '<=', $headStartEnded);
                                });
                        });
                })
                    // Not settled, and the reader's time for it is up, grace
                    // included. Before then the kiosk is still asking.
                    ->orWhere(function (Builder $waiting): void {
                        $waiting->whereIn('status', [
                            StripeTerminalPaymentService::STATUS_PENDING,
                            StripeTerminalPaymentService::STATUS_PROCESSING,
                        ])
                            ->where('created_at', '>=', now()->subHours(self::UNSETTLED_LOOKBACK_HOURS))
                            ->where(function (Builder $expired): void {
                                $expired->where('expires_at', '<=', now()->subSeconds(StripeTerminalPaymentService::CANCEL_REFUSED_GRACE_SECONDS))
                                    ->orWhere(function (Builder $noExpiry): void {
                                        $noExpiry->whereNull('expires_at')
                                            ->where('created_at', '<=', now()->subMinutes(self::UNSETTLED_WITHOUT_EXPIRY_MINUTES));
                                    });
                            });
                    });
            })
            // Recorded already, by the kiosk or by an earlier run: nearly all
            // of them. Left out here so they cost nothing each minute.
            ->whereNotExists(function ($payments): void {
                $table = (new Payment)->getTable();

                $payments->selectRaw('1')
                    ->from($table)
                    ->where($table.'.payment_provider', 'stripe')
                    ->whereColumn($table.'.provider_payment_id', (new BillingIntent)->qualifyColumn('provider_billing_request_id'));
            })
            ->orderBy('id')
            ->get();

        $recorded = 0;
        $needsStaff = [];

        foreach ($intents as $intent) {
            try {
                [$outcome, $flagged] = $this->handleIntent($intent, $terminalPayments);
            } catch (\Throwable $e) {
                report($e);
                [$outcome, $flagged] = [null, null];
            } finally {
                // The next payment may be another gym's.
                TenantContext::clearCurrentGym();
            }

            if ($outcome === 'recorded') {
                $recorded++;
            }

            if ($flagged instanceof BillingIntent) {
                $metadata = is_array($flagged->metadata) ? $flagged->metadata : [];
                $needsStaff[] = [
                    (string) ($flagged->completed_at ?? $flagged->created_at),
                    (int) $flagged->gym_id,
                    number_format((float) $flagged->amount, 2).' '.strtoupper((string) $flagged->currency),
                    (string) $flagged->provider_billing_request_id,
                    $flagged->flow_type === StripeTerminalPaymentService::FLOW_RENEWAL ? 'renewal' : 'new member',
                    (string) ($flagged->membership_id ?? ''),
                    (string) ($metadata['needs_staff_reason'] ?? ''),
                ];
            }
        }

        if ($recorded > 0) {
            $this->components->info("Recorded {$recorded} card reader renewal(s) the kiosk did not finish.");
        }

        if ($needsStaff !== []) {
            $this->components->warn(count($needsStaff).' card reader payment(s) were charged but could not be recorded. Refund each one in Stripe, or record it by hand.');
            $this->table(['Charged at', 'Gym', 'Amount', 'Stripe payment', 'For', 'Membership id', 'Why'], $needsStaff);
        } elseif ($recorded === 0) {
            $this->components->info('No unrecorded kiosk card reader payments.');
        }

        return self::SUCCESS;
    }

    /**
     * @return array{0: ?string, 1: ?BillingIntent} what happened, and the payment when it needs staff
     */
    private function handleIntent(BillingIntent $intent, StripeTerminalPaymentService $terminalPayments): array
    {
        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        if (! empty($metadata['needs_staff_at'])) {
            // Flagged on an earlier run and still not recorded.
            return ['needs_staff', $intent];
        }

        if ((string) $intent->status !== StripeTerminalPaymentService::STATUS_SUCCEEDED) {
            // The tablet stopped asking before the reader finished. Find out
            // where it got to. A payment that went through is recorded on a
            // later run, once the kiosk has had its head start from now: a
            // tablet still polling sees the same answer and gets there first.
            $gym = Gym::query()->find((int) $intent->gym_id);
            if (! $gym || $this->stripeUnavailableFor($gym, $terminalPayments)) {
                return [null, null];
            }

            TenantContext::setCurrentGym((int) $gym->id);
            $terminalPayments->refresh($intent);

            return ['refreshed', null];
        }

        if ((string) $intent->flow_type === StripeTerminalPaymentService::FLOW_RENEWAL) {
            $result = app(KioskController::class)->recordReaderRenewalFromServer($intent);

            if ($result['result'] === 'needs_staff') {
                return ['needs_staff', $this->flagForStaff($intent, $result['message'])];
            }

            return [$result['result'], null];
        }

        // A new member's sign-up. The form they filled in only ever lived on
        // the tablet, so there is nobody here to create. Checked once more
        // right before it is flagged, in case the tablet has just finished.
        if ($this->isRecorded($intent)) {
            return ['already_recorded', null];
        }

        return ['needs_staff', $this->flagForStaff($intent, 'A new member paid on the card reader but the kiosk never finished signing them up.')];
    }

    /**
     * The kiosk reader payments this command looks after.
     *
     * @return Builder<BillingIntent>
     */
    private function readerIntents(int $days, ?int $gymId): Builder
    {
        return BillingIntent::query()
            ->withoutGlobalScopes()
            ->where('provider', StripeTerminalPaymentService::PROVIDER)
            ->whereIn('flow_type', [
                StripeTerminalPaymentService::FLOW_RENEWAL,
                StripeTerminalPaymentService::FLOW_REGISTRATION,
            ])
            ->whereIn('status', [
                StripeTerminalPaymentService::STATUS_PENDING,
                StripeTerminalPaymentService::STATUS_PROCESSING,
                StripeTerminalPaymentService::STATUS_SUCCEEDED,
            ])
            ->whereNotNull('provider_billing_request_id')
            ->where('created_at', '>=', now()->subDays($days))
            ->when($gymId !== null, fn (Builder $query) => $query->where('gym_id', $gymId));
    }

    /**
     * Take the flag off payments that were recorded after all: the tablet
     * finished late, or staff recorded it by hand. Left on, anyone reading
     * the flag could refund a payment that is properly on the books.
     */
    private function clearFlagsNowRecorded(int $days, ?int $gymId): void
    {
        $flagged = $this->readerIntents($days, $gymId)
            ->whereNotNull('metadata->needs_staff_at')
            ->get();

        foreach ($flagged as $intent) {
            if (! $this->isRecorded($intent)) {
                continue;
            }

            $metadata = is_array($intent->metadata) ? $intent->metadata : [];
            $metadata['needs_staff_resolved_at'] = now()->toIso8601String();
            unset($metadata['needs_staff_at'], $metadata['needs_staff_reason']);
            $intent->forceFill(['metadata' => $metadata])->save();

            Log::info('A kiosk card reader payment flagged for staff has since been recorded.', [
                'billing_intent_id' => (int) $intent->id,
                'gym_id' => (int) $intent->gym_id,
                'stripe_payment_intent_id' => (string) $intent->provider_billing_request_id,
            ]);
        }
    }

    /**
     * A gym whose Stripe account is disconnected cannot be asked about, and
     * would otherwise throw (and be reported) every minute for a day.
     */
    private function stripeUnavailableFor(Gym $gym, StripeTerminalPaymentService $terminalPayments): bool
    {
        $id = (int) $gym->id;

        if (! array_key_exists($id, $this->connectionDown)) {
            TenantContext::setCurrentGym($id);
            $this->connectionDown[$id] = $terminalPayments->connectionUnavailableFor($gym);
        }

        return $this->connectionDown[$id];
    }

    private function isRecorded(BillingIntent $intent): bool
    {
        return Payment::query()
            ->withoutGlobalScopes()
            ->where('payment_provider', 'stripe')
            ->where('provider_payment_id', (string) $intent->provider_billing_request_id)
            ->exists();
    }

    /**
     * Stamped on the payment so it is logged once, not every minute.
     */
    private function flagForStaff(BillingIntent $intent, string $reason): BillingIntent
    {
        $intent = $intent->fresh() ?? $intent;
        $metadata = is_array($intent->metadata) ? $intent->metadata : [];
        $metadata['needs_staff_at'] = now()->toIso8601String();
        $metadata['needs_staff_reason'] = $reason;
        $intent->forceFill(['metadata' => $metadata])->save();

        Log::error('A kiosk card reader payment was charged but could not be recorded.', [
            'billing_intent_id' => (int) $intent->id,
            'gym_id' => (int) $intent->gym_id,
            'membership_id' => $intent->membership_id ? (int) $intent->membership_id : null,
            'stripe_payment_intent_id' => (string) $intent->provider_billing_request_id,
            'amount' => (float) $intent->amount,
            'currency' => (string) $intent->currency,
            'reason' => $reason,
        ]);

        return $intent;
    }
}
