<?php

namespace App\Listeners;

use App\Exceptions\EmailDeliveryBlockedException;
use App\Models\EmailLog;
use App\Services\EmailRecipientComplianceService;
use Illuminate\Mail\Events\MessageSending;
use Symfony\Component\Mime\Email;

class EnforceEmailRecipientCompliance
{
    public function __construct(
        private readonly EmailRecipientComplianceService $compliance,
    ) {
    }

    public function handle(MessageSending $event): void
    {
        $message = $event->message;
        if (! $message instanceof Email) {
            return;
        }

        $context = $this->contextFromEvent($event);
        $blocked = $this->compliance->filterEmailRecipients($message, $context);

        if ($message->getTo() !== [] || $message->getCc() !== [] || $message->getBcc() !== []) {
            return;
        }

        throw new EmailDeliveryBlockedException($this->blockedMessage($blocked));
    }

    /**
     * @return array<string,mixed>
     */
    private function contextFromEvent(MessageSending $event): array
    {
        $data = is_array($event->data) ? $event->data : [];
        $sourceClass = null;

        if (is_string($data['__laravel_mailable'] ?? null)) {
            $sourceClass = $data['__laravel_mailable'];
        } elseif (is_string($data['__laravel_notification'] ?? null)) {
            $sourceClass = $data['__laravel_notification'];
        }

        return [
            'source_class' => $sourceClass,
            'email_type' => $this->emailType($sourceClass, $event->message instanceof Email ? (string) $event->message->getSubject() : ''),
            'subject' => $event->message instanceof Email ? (string) $event->message->getSubject() : '',
        ];
    }

    private function emailType(?string $sourceClass, string $subject): string
    {
        $sourceClass = strtolower(trim((string) $sourceClass));
        if (str_contains($sourceClass, 'otp') || str_contains(strtolower($subject), 'verification code')) {
            return EmailLog::TYPE_OTP;
        }

        return EmailLog::TYPE_TRANSACTIONAL;
    }

    /**
     * @param  array<int,array{email:string,reason:string}>  $blocked
     */
    private function blockedMessage(array $blocked): string
    {
        $summary = collect($blocked)
            ->map(fn (array $item): string => $item['email'].' ('.$item['reason'].')')
            ->implode(', ');

        return $summary !== ''
            ? 'Email delivery blocked for recipient compliance: '.$summary
            : 'Email delivery blocked because there are no compliant recipients.';
    }
}
