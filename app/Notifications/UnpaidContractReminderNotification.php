<?php

namespace App\Notifications;

use App\Models\Membership;
use App\Models\Payment;
use App\Services\MembershipBillingStateService;
use App\Services\MembershipRenewalChargeService;
use App\Services\TenantContext;
use App\Support\MemberPortal\MemberPortalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A nudge every few days to a member whose contract payment is still unpaid
 * while the contract is running.
 */
class UnpaidContractReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(protected Membership $membership)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->membership->loadMissing('gym', 'membershipPlan');

        $gym = $this->membership->gym;
        $gymName = (string) ($gym?->name ?? 'your gym');
        $planName = (string) ($this->membership->membershipPlan?->name ?? 'membership');
        $amount = $this->amountLabel();
        $firstName = trim((string) ($notifiable->first_name ?? $notifiable->name ?? ''));
        $failedOn = $this->membership->past_due_since?->format('j M Y');
        $contractEnd = $this->membership->minimumContractEndDate()?->format('j M Y');

        $mail = (new MailMessage)
            ->subject("Reminder: your {$gymName} membership is unpaid")
            ->greeting($firstName !== '' ? "Hello {$firstName}," : 'Hello,')
            ->line($failedOn
                ? "Your {$planName} payment of {$amount} has been unpaid since {$failedOn}."
                : "Your {$planName} payment of {$amount} is unpaid.");

        $reason = trim((string) $this->membership->last_payment_failure_reason);
        if ($reason !== '') {
            $mail->line("Reason: {$reason}");
        }

        if ($contractEnd) {
            $mail->line("Your contract runs until {$contractEnd}, so this payment is still due.");
        }

        $mail->line('You cannot sign in at the gym until it is paid.');

        if ($gym) {
            $mail->action('Pay now', MemberPortalUrl::billing($gym));
        }

        return $mail
            ->line('You can also pay at reception or at the sign-in kiosk.')
            ->salutation($gymName);
    }

    public function toArray(object $notifiable): array
    {
        $amount = $this->amountLabel();

        return [
            'type' => 'unpaid_contract_reminder',
            'membership_id' => $this->membership->id,
            'amount' => $amount,
            'message' => "Your membership payment of {$amount} is still unpaid.",
        ];
    }

    /**
     * The amount the member owes: the unpaid payment itself. That is what
     * the retries collect and what Pay now in the member portal charges.
     * The plan's price is not: a member on a contract keeps the price they
     * signed at, so after a price rise the email named a sum nobody was
     * asking them for.
     */
    private function amountLabel(): string
    {
        $this->membership->loadMissing('membershipPlan');

        $open = $this->openPayment();

        $amount = $open instanceof Payment && (float) $open->amount > 0
            ? (float) $open->amount
            : MembershipRenewalChargeService::renewalPrice($this->membership, $this->membership->membershipPlan);
        $currency = strtoupper((string) (($open instanceof Payment ? $open->currency : null) ?: $this->membership->currency ?: 'GBP'));

        $symbol = match ($currency) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $currency.' ',
        };

        return $symbol.number_format($amount, 2);
    }

    /**
     * The unpaid payment, looked up as the member's own gym.
     *
     * Payments are filtered to the gym set in the process. The queue clears
     * it before a job that carries no gym, but this can also be built while
     * another gym is set (a sync queue, or a job that set one and did not
     * put it back). The lookup then found nothing and the email named the
     * renewal price, which is wrong for a part-period or arrears charge.
     */
    private function openPayment(): ?Payment
    {
        $gymId = (int) $this->membership->gym_id;
        $previousGymId = app()->has('current_gym') ? (int) app('current_gym') : null;
        $switched = $gymId > 0 && $previousGymId !== null && $previousGymId !== $gymId;

        try {
            if ($switched) {
                TenantContext::setCurrentGym($gymId);
            }

            return app(MembershipBillingStateService::class)->latestOpenRecurringPayment($this->membership);
        } finally {
            if ($switched) {
                TenantContext::setCurrentGym($previousGymId);
            }
        }
    }
}
