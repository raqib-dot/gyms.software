<?php

namespace App\Services;

use App\Models\EmailLog;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Str;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\RawMessage;

/**
 * Resends a Mail History entry to its recipient, using the full message that
 * was stored when it first went out.
 */
class MailResendService
{
    public function __construct(
        private readonly MailManager $mailManager,
        private readonly MailHistoryService $mailHistoryService,
        private readonly EmailRecipientComplianceService $emailRecipientCompliance,
    ) {
    }

    /**
     * @return array{success: bool, message: string, log: ?EmailLog}
     */
    public function resend(EmailLog $log): array
    {
        $rawMime = $log->content?->rawMime();
        if ($rawMime === null) {
            return [
                'success' => false,
                'message' => 'The full message was not stored for this email, so it cannot be resent.',
                'log' => null,
            ];
        }

        $recipient = strtolower(trim((string) $log->recipient_email));
        if ($this->emailRecipientCompliance->isSuppressed($recipient)) {
            return [
                'success' => false,
                'message' => "{$recipient} is on the suppression list (bounced or unsubscribed), so nothing was sent.",
                'log' => null,
            ];
        }

        $mailerName = $this->resolveMailerName();
        $sender = $this->resolveEnvelopeSender($log, $mailerName);

        try {
            $sentMessage = $this->mailManager
                ->mailer($mailerName)
                ->getSymfonyTransport()
                ->send(
                    new RawMessage($this->freshenHeaders($rawMime, $sender)),
                    new Envelope(new Address($sender), [new Address($recipient)])
                );
        } catch (\Throwable $e) {
            $resendLog = $this->mailHistoryService->logResend($log, $e->getMessage(), null, $mailerName, $sender);

            return [
                'success' => false,
                'message' => 'Resend failed: '.$e->getMessage(),
                'log' => $resendLog,
            ];
        }

        $messageId = null;
        try {
            $messageId = $sentMessage?->getMessageId();
        } catch (\Throwable) {
            // Some transports do not expose a message-id for raw sends.
        }

        $resendLog = $this->mailHistoryService->logResend($log, null, $messageId, $mailerName, $sender);

        return [
            'success' => true,
            'message' => "Resent to {$recipient}.",
            'log' => $resendLog,
        ];
    }

    /**
     * Give the stored message a new Message-ID and Date. Mail clients such as
     * Gmail silently drop a message whose Message-ID they have already seen,
     * so resending the original headers would often never show up.
     */
    public function freshenHeaders(string $rawMime, string $sender): string
    {
        $parts = preg_split("/\r?\n\r?\n/", $rawMime, 2);
        $headerBlock = $parts[0] ?? '';
        $body = $parts[1] ?? '';

        $kept = [];
        $skipping = false;
        foreach (preg_split("/\r?\n/", $headerBlock) as $line) {
            if ($line !== '' && ($line[0] === ' ' || $line[0] === "\t")) {
                if (! $skipping) {
                    $kept[] = $line;
                }

                continue;
            }

            $name = strtolower(trim(strtok($line, ':') ?: ''));
            $skipping = in_array($name, ['message-id', 'date'], true);
            if (! $skipping) {
                $kept[] = $line;
            }
        }

        $domain = Str::after($sender, '@') ?: 'localhost';
        array_unshift(
            $kept,
            'Message-ID: <'.bin2hex(random_bytes(16)).'@'.$domain.'>',
            'Date: '.now()->format(\DATE_RFC2822),
        );

        return implode("\r\n", $kept)."\r\n\r\n".$body;
    }

    /**
     * Mail History lives on the admin node, which sends directly rather than
     * through the cluster relay.
     */
    private function resolveMailerName(): string
    {
        $mailers = (array) config('mail.mailers', []);

        foreach ([
            trim((string) config('mail.mailers.cluster_relay.admin_mailer', '')),
            trim((string) config('mail.default', '')),
        ] as $candidate) {
            if ($candidate !== '' && $candidate !== 'cluster_relay' && isset($mailers[$candidate])) {
                return $candidate;
            }
        }

        return 'smtp';
    }

    /**
     * An SMTP login that is an email address can usually only send as itself,
     * matching how the cluster relay picks its envelope sender.
     */
    private function resolveEnvelopeSender(EmailLog $log, string $mailerName): string
    {
        $username = strtolower(trim((string) config("mail.mailers.{$mailerName}.username", '')));
        if ($username !== '' && filter_var($username, FILTER_VALIDATE_EMAIL)) {
            return $username;
        }

        $sender = strtolower(trim((string) $log->sender_email));
        if ($sender !== '' && filter_var($sender, FILTER_VALIDATE_EMAIL)) {
            return $sender;
        }

        return strtolower((string) config('mail.from.address'));
    }
}
