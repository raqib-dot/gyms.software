<?php

namespace App\Jobs;

use App\Exceptions\EmailDeliveryBlockedException;
use App\Mail\ReachCampaignMail;
use App\Models\Gym;
use App\Models\ReachEmailCampaign;
use App\Models\ReachEmailCampaignRecipient;
use App\Models\User;
use App\Services\EmailNotificationSettingsService;
use App\Services\GymMailSenderResolver;
use App\Services\ReachConversationMailboxService;
use App\Services\ReachEmailPersonalization;
use App\Services\MailcowInboundSettingsService;
use App\Services\ReachAudienceResolver;
use App\Services\TenantContext;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;

class SendReachEmailCampaignRecipientJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Send Reach emails on the dedicated email queue.
     *
     * IMPORTANT: do not force a queue *connection* (e.g. redis) here so
     * deployments without Redis can still function using database queues.
     */
    private const EMAIL_QUEUE = 'gym-emails';

    public int $tries = 3;

    public int $backoff = 60;

    /**
     * Longer than the mail relay's own timeout (60 s, plus up to 10 s to
     * connect). The queue worker's default is 60 s too, and it would kill the
     * job before the relay timeout is seen, so the email went out again on
     * the next try. Must stay well under the queue's retry_after.
     */
    public int $timeout = 120;

    public function __construct(
        public ?int $gymId,
        public int $recipientId
    ) {
        $this->onQueue(self::EMAIL_QUEUE);
    }

    public function handle(): void
    {
        if ($this->gymId !== null) {
            TenantContext::setCurrentGym($this->gymId);
        } else {
            TenantContext::clearCurrentGym();
        }

        $recipientQuery = ReachEmailCampaignRecipient::query();
        if ($this->gymId === null) {
            $recipientQuery = $recipientQuery->withoutGlobalScope('gym');
        }

        $recipient = $recipientQuery->find($this->recipientId);
        if (!$recipient) {
            return;
        }

        // Guard: don't double-send.
        if ($recipient->status !== 'pending') {
            return;
        }

        $campaignQuery = ReachEmailCampaign::query();
        if ($this->gymId === null) {
            $campaignQuery = $campaignQuery->withoutGlobalScope('gym');
        }

        $campaign = $campaignQuery->find($recipient->reach_email_campaign_id);
        if (!$campaign) {
            $recipient->update([
                'status' => 'failed',
                'error_message' => 'Campaign not found.',
            ]);
            return;
        }

        $gym = $this->gymId !== null
            ? Gym::query()->find($this->gymId)
            : (is_numeric($recipient->user_id) ? User::query()->find((int) $recipient->user_id)?->gym : null);

        if (!$gym || ($this->gymId !== null && !$gym->hasFeature('reach'))) {
            $reason = match (true) {
                $this->gymId === null => 'Not sent: this gym owner or their gym has been deleted.',
                !$gym => 'Not sent: this gym has been deleted.',
                default => 'Not sent: Reach is turned off for this gym.',
            };

            Log::info('Skipping Reach campaign recipient send', [
                'gym_id' => $this->gymId,
                'recipient_id' => $this->recipientId,
                'campaign_id' => $recipient->reach_email_campaign_id,
                'reason' => $reason,
            ]);

            // Record the skip. Left pending, this recipient kept the campaign
            // on "queued" for good, and a queued campaign cannot be deleted.
            $recipient->update([
                'status' => 'skipped',
                'error_message' => $reason,
            ]);

            $this->markCampaignSentWhenNothingIsPending($campaign);

            return;
        }

        $user = null;
        if (is_numeric($recipient->user_id)) {
            $user = User::query()->find((int) $recipient->user_id);
        }

        // Consent was checked when the campaign was queued, but a big
        // campaign can wait in the queue for a while. A member (or, for a
        // platform campaign, a gym owner) who turned marketing off in the
        // meantime must not get it.
        if ($campaign->is_marketing
            && !($user instanceof User && ReachAudienceResolver::hasMarketingConsent($user))) {
            $recipient->update([
                'status' => 'skipped',
                'error_message' => $this->gymId === null
                    ? 'Not sent: the gym owner has not said yes to marketing emails.'
                    : 'Not sent: the member has not said yes to marketing emails.',
            ]);

            $this->markCampaignSentWhenNothingIsPending($campaign);

            return;
        }

        // The Software Admin has switched this email off (System Settings >
        // Email). The mailer would drop it without an error, and it would be
        // saved as sent although nothing went out.
        $switchedOff = app(EmailNotificationSettingsService::class)->blockMessage(ReachCampaignMail::class);
        if ($switchedOff !== null) {
            $recipient->update([
                'status' => 'skipped',
                'error_message' => 'Not sent: '.$switchedOff,
            ]);

            $this->markCampaignSentWhenNothingIsPending($campaign);

            return;
        }

        $isPlatformCampaign = $this->gymId === null;
        $unsubscribeUrl = $this->unsubscribeUrl($recipient, $campaign, $gym);

        // A platform campaign goes to gym owners, so it fills the owner and
        // platform tags the admin editor offers. Gym tokens alone left the
        // raw owner_first_name tag in every owner's greeting.
        $tokens = $isPlatformCampaign
            ? ReachEmailPersonalization::tokensForPlatformCampaign($gym, $user, $campaign)
            : ReachEmailPersonalization::tokensForCampaign($gym, $user, $campaign);
        // The same link as the footer and List-Unsubscribe header, so an
        // "Unsubscribe" button placed in the design works too.
        $tokens['unsubscribe_url'] = $unsubscribeUrl;

        $subject = ReachEmailPersonalization::renderSubject(
            subject: $campaign->subject,
            tokens: $tokens,
            fallback: $campaign->name,
            default: 'Gym notification',
        );
        $html = ReachEmailPersonalization::renderHtml((string) $campaign->html, $tokens);

        try {
            $mailable = new ReachCampaignMail($subject, $html, $unsubscribeUrl);
            $conversationDraft = null;

            if ($isPlatformCampaign) {
                // $gym is the recipient owner's own gym here. The email is
                // from us, so it must not carry their gym's name or mailbox,
                // and their replies must reach us, not their own inbox.
                $mailable->with(GymMailSenderResolver::FORCE_PLATFORM_DATA_KEY, true);
            } else {
                $fromAddress = (string) config('mail.from.address', '');
                if ($fromAddress !== '' && is_string($gym->name) && trim($gym->name) !== '') {
                    $mailable->from($fromAddress, trim((string) $gym->name));
                }
            }

            if ($campaign->replies_enabled && $this->canRouteConversationReplies($campaign, app(MailcowInboundSettingsService::class))) {
                $conversationDraft = app(ReachConversationMailboxService::class)->startOutboundThread([
                    'scope' => $this->gymId === null ? ReachConversationMailboxService::SCOPE_PLATFORM : ReachConversationMailboxService::SCOPE_GYM,
                    'gym_id' => $this->gymId,
                    'recipient_email' => $recipient->email,
                    'recipient_name' => $user?->name,
                    'subject' => $subject,
                    'text_body' => trim(strip_tags($html)),
                    'html_body' => $html,
                    'created_by_user_id' => $campaign->created_by_user_id,
                ]);

                $mailable->replyTo($conversationDraft['reply_to']);
                $mailable->withSymfonyMessage(function (\Symfony\Component\Mime\Email $message) use ($conversationDraft): void {
                    app(ReachConversationMailboxService::class)->stampOutgoingHeaders(
                        $message,
                        $conversationDraft['conversation'],
                        $conversationDraft['message'],
                    );
                });
            } elseif (! $isPlatformCampaign && $campaign->replies_enabled && is_string($gym->email) && trim($gym->email) !== '') {
                // A platform campaign without a reply inbox keeps the platform
                // Reply-To the sender resolver sets, never the owner's gym.
                $mailable->replyTo(trim((string) $gym->email), (string) ($gym->name ?: null));
            }

            Mail::to($recipient->email)->send($mailable);
        } catch (\Throwable $e) {
            $this->handleSendFailure($recipient, $campaign, $e);

            return;
        }

        $this->recordSent($recipient, $campaign);
    }

    /**
     * Every try failed (or the job timed out). Record the recipient as failed
     * and let the campaign finish, or it would show as sending forever and
     * could never be edited again.
     */
    public function failed(?\Throwable $exception = null): void
    {
        // The queue worker normally sets the gym's database from the job
        // payload. Set it here as well, as handle() does, so a gym with its
        // own database is never looked up in the central one.
        try {
            if ($this->gymId !== null) {
                TenantContext::setCurrentGym($this->gymId);
            } else {
                TenantContext::clearCurrentGym();
            }
        } catch (\Throwable) {
            // Carry on with the connection the worker already has.
        }

        $recipient = ReachEmailCampaignRecipient::query()
            ->withoutGlobalScope('gym')
            ->find($this->recipientId);

        if (! $recipient) {
            return;
        }

        if ($recipient->status === 'pending') {
            $message = $exception?->getMessage() ?: 'The email could not be sent.';

            $recipient->update([
                'status' => 'failed',
                'error_message' => mb_substr($message, 0, 2000),
            ]);
        }

        $campaign = ReachEmailCampaign::query()
            ->withoutGlobalScope('gym')
            ->find($recipient->reach_email_campaign_id);

        if ($campaign) {
            $this->markCampaignSentWhenNothingIsPending($campaign);
        }
    }

    /**
     * Decide whether a failed send is tried again.
     *
     * Only a mail server or relay failure is retried: the email was not
     * accepted, so sending it again is safe. Anything else may have happened
     * after the email went out, because Mail::send() also runs the listeners
     * for a sent email (usage count, mail history, the Reach inbox copy). A
     * retry after one of those failed would send the same email again, up to
     * three times. A block that would happen again on every try (the address
     * is unsubscribed, suppressed or unverified, or the gym is over its
     * monthly limit) is not retried either. Both mark the recipient failed.
     * A relay request the admin node may have acted on is not retried and is
     * recorded as sent with a note: see relayMayHaveSent().
     */
    private function handleSendFailure(
        ReachEmailCampaignRecipient $recipient,
        ReachEmailCampaign $campaign,
        \Throwable $e,
    ): void {
        $error = mb_substr($e->getMessage(), 0, 2000);
        $context = [
            'gym_id' => $this->gymId,
            'recipient_id' => $this->recipientId,
            'campaign_id' => $recipient->reach_email_campaign_id,
            'attempt' => $this->attempts(),
            'error' => $e->getMessage(),
        ];

        if ($e instanceof TransportExceptionInterface && self::relayMayHaveSent($e)) {
            Log::error('Reach campaign email: the admin node did not answer the mail relay, so the email may have gone out. It is recorded as sent so it is not sent twice.', $context);

            $this->recordSent(
                $recipient,
                $campaign,
                'This email may have gone out, but the confirmation never arrived. It was not sent again so the recipient does not get it twice.',
            );

            return;
        }

        if ($e instanceof TransportExceptionInterface && ! $e instanceof EmailDeliveryBlockedException) {
            // Keep the recipient pending so the queue's next try sends it:
            // most of these (a mail server hiccup, the admin node restarting)
            // clear up within a minute. failed() marks it failed once every
            // try is used up.
            try {
                $recipient->update([
                    'error_message' => $error,
                ]);
            } catch (\Throwable) {
                // The send error below matters more than this note.
            }

            Log::warning('Reach campaign recipient send failed, it will be tried again', $context);

            throw $e;
        }

        Log::warning('Reach campaign recipient send failed', $context);

        try {
            $recipient->update([
                'status' => 'failed',
                'error_message' => $error,
            ]);

            $this->markCampaignSentWhenNothingIsPending($campaign);
        } catch (\Throwable $saveError) {
            // Do not throw: a retry would find the recipient still pending
            // and could send the email again.
            Log::error('Reach campaign recipient failed, but that could not be saved. Set it to failed by hand.', [
                'gym_id' => $this->gymId,
                'recipient_id' => $this->recipientId,
                'campaign_id' => $recipient->reach_email_campaign_id,
                'send_error' => $e->getMessage(),
                'error' => $saveError->getMessage(),
            ]);
        }
    }

    /**
     * A client node sends through the admin node's mail relay. When the
     * request reached the admin node but its answer never came back (a
     * timeout while waiting, or the connection dropping), the admin node may
     * well have sent the email. Sending it again would give the recipient
     * two copies, so it is not retried. A request that never connected is not
     * one of these: nothing was sent.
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
     * The email has gone out: save that and finish the campaign when this was
     * the last one waiting. Nothing here throws, because a retry would find
     * the recipient still pending and send the email a second time.
     */
    private function recordSent(ReachEmailCampaignRecipient $recipient, ReachEmailCampaign $campaign, ?string $note = null): void
    {
        $saveError = null;

        // A save that fails once (a deadlock, a dropped connection) usually
        // works straight after, so try twice.
        for ($try = 1; $try <= 2; $try++) {
            try {
                $recipient->update([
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
            // Left pending, this recipient keeps the campaign on "queued".
            Log::error('Reach campaign email was sent but could not be marked sent. Set this recipient to sent by hand.', [
                'gym_id' => $this->gymId,
                'recipient_id' => $this->recipientId,
                'campaign_id' => $recipient->reach_email_campaign_id,
                'error' => $saveError->getMessage(),
            ]);

            return;
        }

        try {
            $this->markCampaignSentWhenNothingIsPending($campaign);
        } catch (\Throwable $e) {
            Log::error('Reach campaign email was sent but the campaign could not be marked sent', [
                'gym_id' => $this->gymId,
                'recipient_id' => $this->recipientId,
                'campaign_id' => $recipient->reach_email_campaign_id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function markCampaignSentWhenNothingIsPending(ReachEmailCampaign $campaign): void
    {
        // If everything is sent, failed or skipped, mark the campaign as sent.
        // The campaign id already pins the rows, so the gym scope is not
        // needed here.
        $pendingRemaining = ReachEmailCampaignRecipient::query()
            ->withoutGlobalScope('gym')
            ->where('reach_email_campaign_id', $campaign->id)
            ->where('status', 'pending')
            ->exists();

        if (!$pendingRemaining && $campaign->sent_at === null) {
            $campaign->update([
                'status' => 'sent',
                'sent_at' => now(),
            ]);
        }
    }

    private function canRouteConversationReplies(
        ReachEmailCampaign $campaign,
        MailcowInboundSettingsService $inboundSettings,
    ): bool {
        if (! $campaign->replies_enabled) {
            return false;
        }

        if ($this->gymId === null) {
            return trim((string) data_get($inboundSettings->adminRuntimeSettings(), 'platform_domain', '')) !== '';
        }

        return false;
    }

    private function unsubscribeUrl(
        ReachEmailCampaignRecipient $recipient,
        ReachEmailCampaign $campaign,
        Gym $gym,
    ): string {
        return URL::temporarySignedRoute('email.unsubscribe', now()->addYear(), [
            'email' => $recipient->email,
            'scope' => $this->gymId === null ? 'platform' : 'gym',
            'campaign' => $campaign->uuid,
            'gym' => $gym->uuid,
        ]);
    }
}
