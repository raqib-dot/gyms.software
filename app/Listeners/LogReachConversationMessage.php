<?php

namespace App\Listeners;

use App\Services\ReachConversationMailboxService;
use App\Support\ReachConversationHeaders;
use Illuminate\Mail\Events\MessageSent;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;

class LogReachConversationMessage
{
    public function __construct(
        private readonly ReachConversationMailboxService $mailbox,
    ) {
    }

    public function handle(MessageSent $event): void
    {
        $message = $event->message;
        if (! $message instanceof Email) {
            return;
        }

        $headers = $message->getHeaders();
        if (! $headers->has(ReachConversationHeaders::CONVERSATION_UUID) || ! $headers->has(ReachConversationHeaders::MESSAGE_UUID)) {
            return;
        }

        $conversationUuid = trim((string) $headers->getHeaderBody(ReachConversationHeaders::CONVERSATION_UUID));
        $messageUuid = trim((string) $headers->getHeaderBody(ReachConversationHeaders::MESSAGE_UUID));
        $scope = trim((string) $headers->getHeaderBody(ReachConversationHeaders::SCOPE));
        $gymId = $headers->has(ReachConversationHeaders::GYM_ID)
            ? (int) trim((string) $headers->getHeaderBody(ReachConversationHeaders::GYM_ID))
            : null;

        if ($conversationUuid === '' || $messageUuid === '') {
            return;
        }

        $providerMessageId = null;
        try {
            $providerMessageId = $event->sent->getSymfonySentMessage()->getMessageId();
        } catch (\Throwable) {
            $providerMessageId = null;
        }

        $this->mailbox->finalizeSentMessage($conversationUuid, $messageUuid, $scope, $gymId, [
            'from_email' => $this->firstAddress($message->getFrom())['email'] ?? null,
            'from_name' => $this->firstAddress($message->getFrom())['name'] ?? null,
            'to_addresses' => $this->normalizeAddresses($message->getTo()),
            'cc_addresses' => $this->normalizeAddresses($message->getCc()),
            'bcc_addresses' => $this->normalizeAddresses($message->getBcc()),
            'reply_to_addresses' => $this->normalizeAddresses($message->getReplyTo()),
            'subject' => $message->getSubject(),
            'text_body' => $this->bodyToString($message->getTextBody()),
            'html_body' => $this->bodyToString($message->getHtmlBody()),
            'provider_message_id' => $providerMessageId,
            'message_id_header' => $providerMessageId,
        ]);
    }

    /**
     * @param  Address[]  $addresses
     * @return array<int,array{email:string,name:?string}>
     */
    private function normalizeAddresses(array $addresses): array
    {
        $normalized = [];

        foreach ($addresses as $address) {
            if (! $address instanceof Address) {
                continue;
            }

            $email = strtolower(trim($address->getAddress()));
            if ($email === '') {
                continue;
            }

            $name = trim((string) $address->getName());
            $normalized[] = [
                'email' => $email,
                'name' => $name !== '' ? $name : null,
            ];
        }

        return $normalized;
    }

    /**
     * @param  Address[]  $addresses
     * @return array{email:string,name:?string}|null
     */
    private function firstAddress(array $addresses): ?array
    {
        $normalized = $this->normalizeAddresses($addresses);

        return $normalized[0] ?? null;
    }

    private function bodyToString(mixed $body): string
    {
        if (is_string($body)) {
            return $body;
        }

        if (! is_resource($body)) {
            return '';
        }

        $position = ftell($body);
        if ($position !== false) {
            rewind($body);
        }

        $contents = stream_get_contents($body);

        if ($position !== false) {
            fseek($body, $position);
        }

        return is_string($contents) ? $contents : '';
    }
}
