<?php

namespace App\Console\Commands;

use App\Http\Controllers\Pos\PosPaymentsController;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\Payment;
use App\Services\StripeMemberBillingService;
use App\Services\StripeTerminalPaymentService;
use Illuminate\Console\Command;

/**
 * Card money the till took but never turned into a sale.
 *
 * The till charges the card first and records the sale afterwards. When the
 * server refuses that second step, the customer has paid and no sale, payment
 * row or report line exists. Every till card payment leaves a billing intent
 * behind, so a paid intent whose Stripe id is on no payment row is exactly
 * that money. Reader payments are known to have succeeded locally; card-form
 * payments are confirmed by the browser, so those are read back from Stripe.
 */
class ListUnrecordedPosCardPayments extends Command
{
    protected $signature = 'pos:unrecorded-card-payments
        {--gym= : only this gym id}
        {--days=14 : how far back to look}';

    protected $description = 'List till card payments that were charged but never recorded as a sale';

    public function handle(StripeMemberBillingService $stripeBilling): int
    {
        $days = max(1, (int) $this->option('days'));
        $gymId = $this->option('gym') !== null ? (int) $this->option('gym') : null;

        $intents = BillingIntent::query()
            ->withoutGlobalScopes()
            ->where('flow_type', PosPaymentsController::FLOW_POS_SALE)
            ->whereIn('provider', [StripeTerminalPaymentService::PROVIDER, 'stripe'])
            ->whereNotNull('provider_billing_request_id')
            ->where('created_at', '>=', now()->subDays($days))
            ->when($gymId !== null, fn ($query) => $query->where('gym_id', $gymId))
            ->orderBy('created_at')
            ->get();

        $rows = [];

        foreach ($intents as $intent) {
            $stripeId = (string) $intent->provider_billing_request_id;

            $recorded = Payment::query()
                ->withoutGlobalScopes()
                ->where('gym_id', (int) $intent->gym_id)
                ->whereIn('provider_payment_id', [$stripeId, (string) $intent->uuid])
                ->exists();

            if ($recorded) {
                continue;
            }

            if ($intent->provider === StripeTerminalPaymentService::PROVIDER) {
                if ((string) $intent->status !== StripeTerminalPaymentService::STATUS_SUCCEEDED) {
                    continue;
                }
            } elseif (! $this->stripeSaysPaid($stripeBilling, (int) $intent->gym_id, $stripeId)) {
                continue;
            }

            $metadata = is_array($intent->metadata) ? $intent->metadata : [];

            $rows[] = [
                (string) $intent->created_at,
                (int) $intent->gym_id,
                number_format((float) $intent->amount, 2).' '.strtoupper((string) $intent->currency),
                $stripeId,
                ($metadata['surface'] ?? null) === 'pos_web_card' ? 'card form' : 'card reader',
                (string) ($metadata['pos_register_id'] ?? ''),
                (string) ($metadata['staff_id'] ?? ''),
            ];
        }

        if ($rows === []) {
            $this->components->info("No unrecorded till card payments in the last {$days} days.");

            return self::SUCCESS;
        }

        $this->components->warn(count($rows).' card payment(s) were charged but have no sale. Refund each one in Stripe, or record the sale by hand.');
        $this->table(['Charged at', 'Gym', 'Amount', 'Stripe payment', 'Taken on', 'Till id', 'Staff id'], $rows);

        return self::SUCCESS;
    }

    private function stripeSaysPaid(StripeMemberBillingService $stripeBilling, int $gymId, string $stripeId): bool
    {
        if (! str_starts_with($stripeId, 'pi_')) {
            return false;
        }

        $gym = Gym::query()->find($gymId);
        if (! $gym instanceof Gym) {
            return false;
        }

        try {
            $paymentIntent = $stripeBilling->retrievePaymentIntent($gym, $stripeId);
        } catch (\Throwable $e) {
            $this->components->warn("Could not read {$stripeId} from Stripe: {$e->getMessage()}");

            return false;
        }

        return in_array((string) ($paymentIntent->status ?? ''), ['succeeded', 'requires_capture'], true);
    }
}
