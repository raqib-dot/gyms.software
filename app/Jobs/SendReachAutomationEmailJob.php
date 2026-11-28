<?php

namespace App\Jobs;

use App\Exceptions\EmailDeliveryBlockedException;
use App\Mail\ReachAutomationMail;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\ReachAutomationSend;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailTemplate;
use App\Services\EmailNotificationSettingsService;
use App\Services\ReachConversationMailboxService;
use App\Services\ReachEmailTemplateLibrary;
use App\Services\TenantContext;
use App\Services\ReachEmailPersonalization;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Symfony\Component\Mime\Exception\ExceptionInterface as MimeExceptionInterface;

class SendReachAutomationEmailJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Dedicated queue name for email work.
     *
     * We intentionally do NOT hard-pin a queue *connection* here. That allows
     * production to run either database queues or Redis queues depending on
     * infrastructure (QUEUE_CONNECTION).
     */
    private const EMAIL_QUEUE = 'gym-emails';

    /**
     * Only a mail server failure is retried (see handleSendFailure), and a
     * minute apart: the worker's own default was five tries with no wait.
     */
    public int $tries = 3;

    public int $backoff = 60;

    public function __construct(
        public int $gymId,
        public string $automationKey,
        public int $membershipId
    ) {
        $this->onQueue(self::EMAIL_QUEUE);
    }

    public function handle(): void
    {
        $gym = Gym::query()->find($this->gymId);
        if (!$gym || !$gym->hasFeature('reach')) {
            return;
        }

        TenantContext::setCurrentGym($this->gymId);

        $membership = Membership::query()
            ->with('user')
            ->findOrFail($this->membershipId);

        $user = $membership->user;
        if (!$user || !$user->email) {
            return;
        }

        $setting = ReachAutomationSetting::query()
            ->where('automation_key', $this->automationKey)
            ->first();

        if (!$setting || !$setting->enabled || !$setting->reach_email_template_id) {
            return;
        }

        $send = ReachAutomationSend::query()->firstOrCreate(
            [
                'gym_id' => $this->gymId,
                'automation_key' => $this->automationKey,
                'membership_id' => $membership->id,
            ],
            [
                'user_id' => $user->id,
                'reach_email_template_id' => $setting->reach_email_template_id,
                'status' => 'pending',
            ]
        );

        if ($send->status === 'sent') {
            // One row per membership and automation, but a membership renews
            // on the same row, so "sent once" is not "sent for this term".
            if ($this->alreadySentForCurrentTerm($send, $membership)) {
                return;
            }

            // Claim the row so a second copy of this job for the same term
            // cannot send as well.
            $claimed = ReachAutomationSend::query()
                ->whereKey($send->id)
                ->where('status', 'sent')
                ->where('sent_at', $send->sent_at)
                ->update(['status' => 'pending']);

            if ($claimed === 0) {
                return;
            }

            // The row in the database is pending now. Left believing it was
            // still sent, the model saw no change when marked sent below and
            // did not save the status, so the next copy of this job sent the
            // email again.
            $send->setAttribute('status', 'pending')->syncOriginalAttribute('status');
        }

        $template = ReachEmailTemplate::query()->find($setting->reach_email_template_id);
        if (!$template || !$template->html) {
            $send->update([
                'status' => 'failed',
                'error_message' => 'Selected Reach email template was missing or had no HTML.',
            ]);
            return;
        }

        // The Software Admin has switched this email off (System Settings >
        // Email). The mailer would drop it without an error, and the row
        // would be saved as sent although nothing went out.
        $switchedOff = app(EmailNotificationSettingsService::class)->blockMessage(ReachAutomationMail::class);
        if ($switchedOff !== null) {
            $send->update([
                'status' => 'failed',
                'error_message' => $switchedOff,
            ]);

            return;
        }

        $tokens = ReachEmailPersonalization::tokensForAutomation($gym, $user, $membership);
        $fallbackSubject = ReachEmailTemplateLibrary::fallbackSubjectForTemplate($template->gym_id, $template->name);

        $subject = ReachEmailPersonalization::renderSubject(
            subject: $template->subject,
            tokens: $tokens,
            fallback: $fallbackSubject,
            default: 'Gym notification',
        );
        $html = ReachEmailPersonalization::renderHtml((string) $template->html, $tokens);

        try {
            $mailable = new ReachAutomationMail($subject, $html);
            $conversationDraft = null;

            $fromAddress = (string) config('mail.from.address', '');
            if ($fromAddress !== '' && is_string($gym->name) && trim($gym->name) !== '') {
                $mailable->from($fromAddress, trim((string) $gym->name));
            }

            if ($this->canRouteConversationReplies()) {
                $conversationDraft = app(ReachConversationMailboxService::class)->startOutboundThread([
                    'scope' => ReachConversationMailboxService::SCOPE_GYM,
                    'gym_id' => $this->gymId,
                    'recipient_email' => $user->email,
                    'recipient_name' => $user->name,
                    'subject' => $subject,
                    'text_body' => trim(strip_tags($html)),
                    'html_body' => $html,
                    'created_by_user_id' => $setting->id,
                ]);

                $mailable->replyTo($conversationDraft['reply_to']);
                $mailable->withSymfonyMessage(function (\Symfony\Component\Mime\Email $message) use ($conversationDraft): void {
                    app(ReachConversationMailboxService::class)->stampOutgoingHeaders(
                        $message,
                        $conversationDraft['conversation'],
                        $conversationDraft['message'],
                    );
                });
            } elseif (is_string($gym->email) && trim($gym->email) !== '') {
                $mailable->replyTo(trim((string) $gym->email), (string) ($gym->name ?: null));
            }
        } catch (\Throwable $e) {
            // Nothing has been sent yet, so a retry is safe.
            $send->update([
                'status' => 'failed',
                'error_message' => mb_substr($e->getMessage(), 0, 2000),
            ]);

            throw $e;
        }

        try {
            Mail::to($user->email)->send($mailable);
        } catch (\Throwable $e) {
            $this->handleSendFailure($send, $user->id, $template->id, $e);

            return;
        }

        $this->recordSent($send, $user->id, $template->id);
    }

    /**
     * Decide whether a failed send is tried again.
     *
     * Only a mail server or relay failure is retried: the email was not
     * accepted, so sending it again is safe. Anything else may have happened
     * after the email went out, because Mail::send() also runs the listeners
     * for a sent email (usage count, mail history, the Reach inbox copy).
     * Retrying after one of those failed sent the member the same email again,
     * up to five times in a few seconds, and a row left "failed" was sent
     * again by the next day's run. So that case is recorded as sent. A block
     * that would happen again on every try (unsubscribed, suppressed, over
     * the monthly limit) is recorded as failed and not retried. So is an
     * email that could not be built (an address that is not valid): that is
     * found before anything goes out, and every try would find it again.
     * A client node's relay request that reached the admin node but got no
     * answer in time may have been sent there, so it is recorded as sent.
     */
    private function handleSendFailure(ReachAutomationSend $send, int $userId, int $templateId, \Throwable $e): void
    {
        $error = mb_substr($e->getMessage(), 0, 2000);
        $context = [
            'gym_id' => $this->gymId,
            'automation_key' => $this->automationKey,
            'membership_id' => $this->membershipId,
            'attempt' => $this->attempts(),
            'error' => $e->getMessage(),
        ];

        if ($e instanceof TransportExceptionInterface && self::relayMayHaveSent($e)) {
            Log::error('Reach automation email: the admin node did not answer the mail relay in time, so the email may have gone out. It is recorded as sent so it is not sent twice.', $context);

            $this->recordSent($send, $userId, $templateId, 'The admin node did not answer in time, so the email may have gone out: '.$error);

            return;
        }

        if ($e instanceof TransportExceptionInterface || $e instanceof MimeExceptionInterface) {
            try {
                $send->update([
                    'status' => 'failed',
                    'error_message' => $error,
                ]);
            } catch (\Throwable) {
                // The send error matters more than this note.
            }

            if ($e instanceof EmailDeliveryBlockedException) {
                Log::warning('Reach automation email was blocked', $context);

                return;
            }

            if ($e instanceof MimeExceptionInterface) {
                Log::warning('Reach automation email could not be built, so it was not sent', $context);

                return;
            }

            Log::warning('Reach automation email was not accepted by the mail server, it will be tried again', $context);

            throw $e;
        }

        Log::error('Reach automation email failed after it may have gone out. It is recorded as sent so it is not sent twice.', $context);

        $this->recordSent($send, $userId, $templateId, 'The email may have gone out, but something after it failed: '.$error);
    }

    /**
     * Whether a client node's mail relay failed after the admin node may
     * already have sent the email: the request reached it and no answer came
     * back in time (cURL 28 once connected, "Operation timed out"), or the
     * connection dropped while waiting (52, 56). A connection that was
     * refused or never made (7, or 28 "Connection timed out") sent nothing,
     * so that is still tried again.
     */
    private static function relayMayHaveSent(\Throwable $e): bool
    {
        for ($cause = $e->getPrevious(); $cause !== null; $cause = $cause->getPrevious()) {
            $message = $cause->getMessage();

            if (preg_match('/cURL error (52|56)\b/', $message) === 1) {
                return true;
            }

            if (preg_match('/cURL error 28\b/', $message) === 1 && stripos($message, 'Operation timed out') !== false) {
                return true;
            }
        }

        return false;
    }

    /**
     * Save that the email went out. Nothing here throws: a retry would find
     * the row not sent and email the member a second time.
     */
    private function recordSent(ReachAutomationSend $send, int $userId, int $templateId, ?string $note = null): void
    {
        $saveError = null;

        // A save that fails once (a deadlock, a dropped connection) usually
        // works straight after, so try twice.
        for ($try = 1; $try <= 2; $try++) {
            try {
                $send->update([
                    'user_id' => $userId,
                    'reach_email_template_id' => $templateId,
                    'status' => 'sent',
                    'sent_at' => now(),
                    'error_message' => $note,
                ]);
                $saveError = null;

                break;
            } catch (\Throwable $e) {
                $saveError = $e;
            }
        }

        if ($saveError !== null) {
            Log::error('Reach automation email was sent but could not be marked sent. Set this row to sent by hand.', [
                'gym_id' => $this->gymId,
                'automation_key' => $this->automationKey,
                'membership_id' => $this->membershipId,
                'reach_automation_send_id' => $send->id,
                'error' => $saveError->getMessage(),
            ]);
        }
    }

    /**
     * Whether the last send already covered the membership's current term.
     * Uses sent_at against the membership's own dates, so rows written before
     * this check existed are read the same way:
     *  - renewal: sent after the latest renewal (sentSinceLatestRenewal);
     *  - expiring: sent in the week before the current end date (the reminder
     *    goes out 7 days ahead, so one from an earlier term is older);
     *  - ended: sent on or after the current end date.
     * Any other automation (welcome) goes out once per membership.
     */
    private function alreadySentForCurrentTerm(ReachAutomationSend $send, Membership $membership): bool
    {
        if ($send->sent_at === null) {
            return false;
        }

        $sentAt = $send->sent_at;

        return match ($this->automationKey) {
            'membership_renewal' => $this->sentSinceLatestRenewal($sentAt, $membership),
            'membership_expiring' => $membership->end_date === null
                || $sentAt->greaterThanOrEqualTo($membership->end_date->copy()->startOfDay()->subDays(8)),
            'membership_ended' => $membership->end_date === null
                || $sentAt->greaterThanOrEqualTo($membership->end_date->copy()->startOfDay()),
            default => true,
        };
    }

    /**
     * A membership renews by hand (renewed_at) or by itself, when a card or
     * Direct Debit payment for a later period comes in
     * (Payment::automaticRenewals). Pay & Renew by Direct Debit is both: the
     * email goes out the night after the checkout and the bank pays days
     * later, so an email sent once that payment's period had begun already
     * covers it.
     */
    private function sentSinceLatestRenewal(\DateTimeInterface $sentAt, Membership $membership): bool
    {
        if ($membership->renewed_at !== null && $membership->renewed_at->greaterThan($sentAt)) {
            return false;
        }

        $payment = Payment::query()
            ->where('payments.membership_id', $membership->id)
            ->automaticRenewals()
            ->orderByDesc('payments.processed_at')
            ->first();

        if (!$payment) {
            return true;
        }

        return $payment->processed_at->lessThanOrEqualTo($sentAt)
            || $payment->billing_period_start->lessThanOrEqualTo($sentAt);
    }

    private function canRouteConversationReplies(): bool
    {
        return false;
    }
}
