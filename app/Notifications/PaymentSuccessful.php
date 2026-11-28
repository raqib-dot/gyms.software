<?php

namespace App\Notifications;

use App\Models\Payment;
use App\Services\PaymentService;
use App\Services\ReceiptNumberService;
use App\Services\ReceiptPdfService;
use App\Services\TenantContext;
use App\Support\Billing\GymReceiptSettings;
use App\Support\MemberPortal\MemberPortalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The receipt emailed to a member when their payment goes through. Sent by
 * MemberPaymentReceiptMailer, and stopped by the platform's "Payment
 * Receipts" switch (EmailNotificationSettingsService).
 */
class PaymentSuccessful extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected Payment $payment
    ) {}

    /**
     * Get the notification's delivery channels.
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     *
     * Amounts are written in the payment's own currency. This email used to
     * put a pound sign on every amount and link to a staff-only page.
     */
    public function toMail(object $notifiable): MailMessage
    {
        // Dates in the gym's own time, as on the receipt pages. A queue
        // worker keeps the time zone of the last gym it worked for, so the
        // payment is read again once this gym's zone is set.
        TenantContext::applyGymTimezoneByGymId((int) $this->payment->gym_id);
        $payment = Payment::query()->withoutGlobalScopes()->find($this->payment->getKey()) ?? $this->payment;
        $payment->loadMissing(['gym', 'transaction', 'user']);
        $gym = $payment->gym;
        $gymName = trim((string) ($gym?->name ?? '')) ?: 'your gym';
        $firstName = trim((string) ($notifiable->first_name ?? ''));
        $receipt = app(PaymentService::class)->generateReceipt($payment);
        $receiptNumber = (string) ($receipt['receipt_number'] ?? ReceiptNumberService::legacyNumber($payment));
        $paidAt = $payment->processed_at ?? $payment->created_at;
        $timezone = trim((string) ($gym?->timezone ?? '')) ?: (string) config('app.timezone', 'UTC');

        $mail = (new MailMessage)
            ->subject("Your receipt from {$gymName}")
            ->greeting($firstName !== '' ? "Hello {$firstName}," : 'Hello,')
            ->line("Thank you. We have received your payment of {$payment->formatted_amount}.")
            ->line("Receipt: {$receiptNumber}")
            ->line('Date: '.$paidAt->copy()->timezone($timezone)->format('j M Y'))
            ->line("Paid by: {$payment->payment_method_display}");

        foreach ((array) ($receipt['tax_lines'] ?? []) as $taxLine) {
            $mail->line($taxLine['label'].': '.$taxLine['amount']);
        }

        if ($gym) {
            $mail->action('View your receipt', MemberPortalUrl::path($gym, '/member/billing/payments/'.$payment->id.'/receipt'));

            if (GymReceiptSettings::attachPdf($gym)) {
                $pdfs = app(ReceiptPdfService::class);
                $pdf = $pdfs->render($payment, $receipt);
                if ($pdf !== null) {
                    $mail->attachData($pdf, $pdfs->filename($receipt), ['mime' => 'application/pdf']);
                }
            }
        }

        return $mail->salutation($gymName);
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'payment_successful',
            'payment_id' => $this->payment->id,
            'amount' => $this->payment->amount,
            'reference' => $this->payment->payment_reference,
            'message' => 'Payment of '.$this->payment->formatted_amount.' received',
        ];
    }
}
