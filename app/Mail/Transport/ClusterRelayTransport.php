<?php

namespace App\Mail\Transport;

use App\Exceptions\EmailDeliveryBlockedException;
use App\Exceptions\EmailSwitchedOffException;
use App\Models\EmailLog;
use App\Providers\AppServiceProvider;
use App\Services\EmailRecipientComplianceService;
use App\Services\ServerConnector;
use App\Support\ReachConversationHeaders;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\Exception\TransportException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mailer\Transport\AbstractTransport;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

class ClusterRelayTransport extends AbstractTransport
{
    private const RELAY_SUBJECT_HEADER = 'X-Gym-Software-Relay-Subject';

    /**
     * Headers the admin node copies onto a relayed email. The structured
     * relay rebuilds the email from its parts, so anything not listed here is
     * lost. Gmail and Yahoo want List-Unsubscribe on bulk mail (without it
     * there is no unsubscribe button and more campaigns end up in spam), and
     * In-Reply-To/References keep a reply in the member's thread.
     */
    public const RELAYED_HEADERS = [
        'List-Unsubscribe',
        'List-Unsubscribe-Post',
        'List-Id',
        'Precedence',
        'Auto-Submitted',
        'In-Reply-To',
        'References',
        ReachConversationHeaders::CONVERSATION_UUID,
        ReachConversationHeaders::MESSAGE_UUID,
        ReachConversationHeaders::SCOPE,
        ReachConversationHeaders::GYM_ID,
    ];

    /**
     * Longest header value relayed. A longer one is left off rather than
     * risk the admin node refusing the whole email.
     */
    public const MAX_RELAYED_HEADER_LENGTH = 4000;

    /**
     * The mailable or notification class behind each message on its way
     * out, noted while the message is sent. The admin node needs it to apply
     * the System Settings > Email category switches to mail from this node.
     * Keyed weakly so an entry goes when its message does.
     *
     * @var \WeakMap<object,string>|null
     */
    private static ?\WeakMap $sourceClasses = null;

    /**
     * Source class of the message being sent right now.
     */
    private ?string $sendingSourceClass = null;

    public function __construct(
        private readonly ServerConnector $serverConnector,
        private readonly int $timeoutSeconds = 60,
    ) {
        parent::__construct();
    }

    public function send(RawMessage $message, ?Envelope $envelope = null): ?SentMessage
    {
        // The parent sends a copy of the message, so the class has to be
        // looked up on the one the mailer handed over, before it is copied.
        $this->sendingSourceClass = self::sourceClassOf($message);

        try {
            return parent::send($message, $envelope);
        } finally {
            $this->sendingSourceClass = null;
        }
    }

    protected function doSend(SentMessage $message): void
    {
        if ((string) config('cluster.node_role', 'admin') === 'admin') {
            throw new TransportException('Cluster mail relay transport is client-node only.');
        }

        $envelope = $message->getEnvelope();
        $sender = $envelope->getSender();
        $recipients = $envelope->getRecipients();

        if ($sender === null) {
            throw new TransportException('Cluster mail relay requires an envelope sender.');
        }

        if ($recipients === []) {
            throw new TransportException('Cluster mail relay requires at least one recipient.');
        }

        $originalMessage = $message->getOriginalMessage();
        $messageDetails = [];
        $canRelayStructuredEmail = false;
        if ($originalMessage instanceof Email) {
            $textBody = $this->normalizeBody($originalMessage->getTextBody());
            $htmlBody = $this->normalizeBody($originalMessage->getHtmlBody());
            // An email with an attachment or an embedded image (the branded
            // layout embeds the logo) goes as raw MIME. Its subject and
            // addresses are still sent, or Mail History on the admin node
            // would log it with a blank subject.
            $canRelayStructuredEmail = $originalMessage->getAttachments() === []
                && ($textBody !== null || $htmlBody !== null);
            $subject = $this->resolveStructuredSubject($originalMessage);

            $messageDetails = [
                'subject' => $subject,
                'from' => $this->normalizeAddressList($originalMessage->getFrom()),
                'to' => $this->normalizeAddressList($originalMessage->getTo()),
                'cc' => $this->normalizeAddressList($originalMessage->getCc()),
                'bcc' => $this->normalizeAddressList($originalMessage->getBcc()),
                'reply_to' => $this->normalizeAddressList($originalMessage->getReplyTo()),
                'text_body' => $canRelayStructuredEmail ? $textBody : null,
                'html_body' => $canRelayStructuredEmail ? $htmlBody : null,
                'headers' => $this->relayedHeaders($originalMessage),
            ];
        }

        $emailType = $this->inferEmailTypeFromSubject((string) ($messageDetails['subject'] ?? ''));
        $currentGymId = AppServiceProvider::currentGymId();
        $currentUserId = auth()->id();
        $payload = [
            'envelope' => [
                'sender' => $sender->getAddress(),
                'recipients' => array_map(
                    static fn ($address): string => $address->getAddress(),
                    $recipients
                ),
            ],
            'message_id' => $message->getMessageId(),
            'message' => $messageDetails,
            'context' => [
                'source_type' => EmailLog::SOURCE_RELAY,
                'source_class' => $this->sendingSourceClass,
                'email_type' => $emailType,
                // Tells the admin node this is campaign mail, which an
                // unsubscribe blocks; account email is left to go through.
                // Reach automation emails have no List-Unsubscribe header but
                // carry the Reach bulk header, so they count too.
                'bulk' => EmailRecipientComplianceService::isBulkMessage($originalMessage),
                'gym_id' => $currentGymId,
                'user_id' => is_numeric($currentUserId) ? (int) $currentUserId : null,
                'mailer' => 'cluster_relay',
                'source_node_id' => (string) config('cluster.node_id', ''),
                'source_app_url' => (string) config('app.url', ''),
            ],
        ];

        if (!$canRelayStructuredEmail) {
            $payload['raw_mime_base64'] = base64_encode($originalMessage->toString());
        }

        try {
            // Posted once only. A timeout, a dropped connection or a proxy
            // error page can all come back after the admin node has sent the
            // email, and a second POST would send it again.
            $response = $this->serverConnector
                ->postToAdmin('/api/internal/mail/relay', $payload, $this->timeoutSeconds, retryAttempts: 0);
        } catch (\Throwable $e) {
            throw new TransportException('Cluster mail relay request failed: ' . $e->getMessage(), 0, $e);
        }

        if (!$response->successful() || !(bool) $response->json('success')) {
            $status = $response->status();
            $relayMessage = trim((string) ($response->json('message') ?? ''));
            if ($relayMessage === '') {
                $relayMessage = $this->fallbackRelayErrorMessage($response->body());
            }

            // The Software Admin has switched this email off. It is dropped,
            // like on the admin node itself; a queued job is not retried.
            if ($status === 422 && is_string($response->json('switched_off'))) {
                throw new EmailSwitchedOffException(
                    trim((string) ($response->json('message') ?? '')) ?: 'Gyms Software has paused this type of email.'
                );
            }

            // The admin node refused every address as unsubscribed, suppressed
            // or unverified. Sending again would be refused the same way.
            if ($status === 422 && is_array($response->json('blocked_recipients'))) {
                throw new EmailDeliveryBlockedException("Cluster mail relay failed ({$status}): {$relayMessage}");
            }

            throw new TransportException("Cluster mail relay failed ({$status}): {$relayMessage}");
        }

        $relayMessageId = trim((string) ($response->json('message_id') ?? ''));
        if ($relayMessageId !== '') {
            $message->setMessageId($relayMessageId);
        }
    }

    public function __toString(): string
    {
        return 'cluster_relay';
    }

    public static function rememberSourceClass(object $message, ?string $sourceClass): void
    {
        $sourceClass = trim((string) $sourceClass);
        if ($sourceClass === '') {
            return;
        }

        self::$sourceClasses ??= new \WeakMap();
        self::$sourceClasses[$message] = $sourceClass;
    }

    private static function sourceClassOf(object $message): ?string
    {
        return self::$sourceClasses[$message] ?? null;
    }

    /**
     * @param Address[] $addresses
     * @return array<int,array{email:string,name:?string}>
     */
    private function normalizeAddressList(array $addresses): array
    {
        $normalized = [];
        foreach ($addresses as $address) {
            if (!$address instanceof Address) {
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
     * @return array<int,array{name:string,value:string}>
     */
    private function relayedHeaders(Email $message): array
    {
        $headers = $message->getHeaders();
        $relayed = [];

        foreach (self::RELAYED_HEADERS as $name) {
            foreach ($headers->all($name) as $header) {
                $value = trim((string) $header->getBodyAsString());
                if ($value === '' || strlen($value) > self::MAX_RELAYED_HEADER_LENGTH) {
                    continue;
                }

                $relayed[] = [
                    'name' => $name,
                    'value' => $value,
                ];
            }
        }

        return $relayed;
    }

    /**
     * @param resource|string|null $body
     */
    private function normalizeBody(mixed $body): ?string
    {
        if (is_string($body)) {
            return $body !== '' ? $body : null;
        }

        if (!is_resource($body)) {
            return null;
        }

        $position = ftell($body);
        if ($position !== false) {
            rewind($body);
        }

        $contents = stream_get_contents($body);

        if ($position !== false) {
            fseek($body, $position);
        }

        if (!is_string($contents)) {
            return null;
        }

        return $contents !== '' ? $contents : null;
    }

    private function fallbackRelayErrorMessage(string $body): string
    {
        $body = trim(strip_tags($body));
        if ($body === '') {
            return 'Admin mail relay returned an error.';
        }

        return mb_substr($body, 0, 240);
    }

    private function inferEmailTypeFromSubject(string $subject): string
    {
        $needle = strtolower(trim($subject));
        if (
            str_contains($needle, 'otp')
            || str_contains($needle, 'verification code')
            || str_contains($needle, 'one-time')
            || str_contains($needle, 'one time')
        ) {
            return EmailLog::TYPE_OTP;
        }

        return EmailLog::TYPE_TRANSACTIONAL;
    }

    private function resolveStructuredSubject(Email $message): string
    {
        $subject = trim((string) ($message->getSubject() ?? ''));
        if ($subject !== '') {
            return $subject;
        }

        $headers = $message->getHeaders();
        if ($headers->has(self::RELAY_SUBJECT_HEADER)) {
            $relayHeader = trim((string) $headers->getHeaderBody(self::RELAY_SUBJECT_HEADER));
            if ($relayHeader !== '') {
                return $relayHeader;
            }
        }

        if ($headers->has('Subject')) {
            $header = $headers->get('Subject');
            if ($header && method_exists($header, 'getBodyAsString')) {
                $subject = trim((string) $header->getBodyAsString());
                if ($subject !== '') {
                    return $subject;
                }
            }
        }

        $from = $message->getFrom();
        $fromName = $from !== [] ? trim((string) ($from[0]->getName() ?? '')) : '';
        if ($fromName !== '') {
            return 'Update from '.$fromName;
        }

        $appName = trim((string) config('app.name', 'Gyms Software'));

        return $appName !== '' ? $appName.' notification' : 'Notification';
    }
}
