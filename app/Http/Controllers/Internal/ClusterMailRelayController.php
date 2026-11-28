<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Mail\Transport\ClusterRelayTransport;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Services\EmailNotificationSettingsService;
use App\Services\EmailRecipientComplianceService;
use App\Services\InlineEmailImageService;
use App\Services\MailcowProvisioningService;
use App\Services\MailHistoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Mail\MailManager;
use Illuminate\Support\Facades\Log;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mime\Address;
use Symfony\Component\Mime\Email;
use Symfony\Component\Mime\RawMessage;

class ClusterMailRelayController extends Controller
{
    public function __construct(
        private readonly MailManager $mailManager,
        private readonly MailHistoryService $mailHistoryService,
        private readonly InlineEmailImageService $inlineEmailImageService,
        private readonly EmailRecipientComplianceService $emailRecipientCompliance,
        private readonly MailcowProvisioningService $mailcowProvisioning,
        private readonly EmailNotificationSettingsService $emailNotificationSettings,
    ) {
    }

    public function relay(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return response()->json([
                'success' => false,
                'message' => 'Only admin node can relay email.',
            ], 400);
        }

        $validated = $request->validate([
            'raw_mime_base64' => ['nullable', 'string'],
            'envelope' => ['required', 'array'],
            'envelope.sender' => ['required', 'email:rfc'],
            'envelope.recipients' => ['required', 'array', 'min:1'],
            'envelope.recipients.*' => ['required', 'email:rfc'],
            'message_id' => ['nullable', 'string', 'max:255'],
            'message' => ['nullable', 'array'],
            'message.from' => ['nullable', 'array'],
            'message.from.*.email' => ['required', 'email:rfc'],
            'message.from.*.name' => ['nullable', 'string', 'max:255'],
            'message.to' => ['nullable', 'array'],
            'message.to.*.email' => ['required', 'email:rfc'],
            'message.to.*.name' => ['nullable', 'string', 'max:255'],
            'message.cc' => ['nullable', 'array'],
            'message.cc.*.email' => ['required', 'email:rfc'],
            'message.cc.*.name' => ['nullable', 'string', 'max:255'],
            'message.bcc' => ['nullable', 'array'],
            'message.bcc.*.email' => ['required', 'email:rfc'],
            'message.bcc.*.name' => ['nullable', 'string', 'max:255'],
            'message.subject' => ['nullable', 'string', 'max:998'],
            'message.reply_to' => ['nullable', 'array'],
            'message.reply_to.*.email' => ['required', 'email:rfc'],
            'message.reply_to.*.name' => ['nullable', 'string', 'max:255'],
            'message.text_body' => ['nullable', 'string'],
            'message.html_body' => ['nullable', 'string'],
            // Checked entry by entry when applied, so one odd header is
            // dropped instead of failing the whole email.
            'message.headers' => ['nullable', 'array'],
            'context' => ['nullable', 'array'],
        ]);

        $structuredEmail = $this->buildStructuredEmail($validated);
        $rawMime = null;

        if (!$structuredEmail) {
            $rawMime = base64_decode((string) ($validated['raw_mime_base64'] ?? ''), true);
        }

        if (!$structuredEmail && (!is_string($rawMime) || trim($rawMime) === '')) {
            return response()->json([
                'success' => false,
                'message' => 'A structured email payload or raw MIME payload is required.',
            ], 422);
        }

        $sender = new Address((string) $validated['envelope']['sender']);
        $recipientAddresses = [];
        $context = is_array($validated['context'] ?? null) ? $validated['context'] : [];
        $context['subject'] = (string) data_get($validated, 'message.subject', '');
        // A client node not yet updated sends no "bulk" flag, so it cannot
        // say whether this is campaign mail. Treat it the old way: an
        // unsubscribe blocks it, rather than letting campaign mail through.
        if (! array_key_exists('bulk', $context)) {
            $context['bulk'] = true;
        }

        // The System Settings > Email switches are stored on this node only,
        // and this relay hands the email straight to the transport, so the
        // MessageSending listener that applies them never runs for mail from
        // a client node. Apply them here, or "disable all outgoing email" and
        // the category switches would not stop any gym hosted on a client node.
        $sourceClass = is_string($context['source_class'] ?? null) ? $context['source_class'] : null;
        $switchedOff = $this->emailNotificationSettings->blockReason($sourceClass);
        if ($switchedOff !== null) {
            Log::info('Relayed email skipped: it is switched off in System Settings → Email.', [
                'reason' => $switchedOff,
                'source_class' => $sourceClass,
                'message_id' => $validated['message_id'] ?? null,
            ]);

            return response()->json([
                'success' => false,
                // Gym owners and staff can see this as the reason an email
                // failed, so it is plain words, not node names.
                'message' => $switchedOff === 'outbound_disabled'
                    ? 'Gyms Software has paused all outgoing email.'
                    : 'Gyms Software has paused this type of email.',
                // The client node drops the email when it sees this, and a
                // queued job is deleted rather than retried or kept as failed.
                'switched_off' => $switchedOff,
                // Older client nodes read a 422 carrying this list as "stopped
                // on purpose" and give up instead of retrying.
                'blocked_recipients' => [],
            ], 422);
        }

        $recipientFilter = $this->emailRecipientCompliance->filterEnvelopeRecipients(
            (array) $validated['envelope']['recipients'],
            $context,
        );

        if ($recipientFilter['allowed'] === []) {
            return response()->json([
                'success' => false,
                'message' => 'All recipients are suppressed or unverified.',
                'blocked_recipients' => $recipientFilter['blocked'],
            ], 422);
        }

        foreach ($recipientFilter['allowed'] as $recipient) {
            $recipientAddresses[] = new Address((string) $recipient);
        }

        $mailerName = $this->resolveAdminMailerName();
        $requestedSender = $sender->getAddress();
        // A gym's own Mailcow mailbox sends as itself; anything else goes out
        // as the platform login, which may only send as its own address.
        $gymSmtp = $this->gymSenderSmtp($requestedSender);
        if ($gymSmtp === null) {
            $sender = $this->resolveAuthenticatedEnvelopeSender($sender, $mailerName);
            $this->normalizeStructuredEmailSender($structuredEmail, $sender, $requestedSender, $mailerName);
        }
        if ($structuredEmail instanceof Email) {
            $messageBlocked = $this->emailRecipientCompliance->filterEmailRecipients($structuredEmail, $context);
            if ($structuredEmail->getTo() === [] && $structuredEmail->getCc() === [] && $structuredEmail->getBcc() === []) {
                return response()->json([
                    'success' => false,
                    'message' => 'All structured message recipients are suppressed or unverified.',
                    'blocked_recipients' => array_values(array_merge($recipientFilter['blocked'], $messageBlocked)),
                ], 422);
            }

            $this->inlineEmailImageService->embedHostedImages($structuredEmail);
        }

        $deliveryPayload = $validated;
        $deliveryPayload['envelope']['recipients'] = array_map(
            static fn (Address $address): string => $address->getAddress(),
            $recipientAddresses,
        );
        if ($structuredEmail instanceof Email) {
            $deliveryPayload['message']['to'] = $this->addressListPayload($structuredEmail->getTo());
            $deliveryPayload['message']['cc'] = $this->addressListPayload($structuredEmail->getCc());
            $deliveryPayload['message']['bcc'] = $this->addressListPayload($structuredEmail->getBcc());
        } else {
            // Raw MIME is sent as it is and only the envelope is filtered, so
            // Mail History must not log the addresses that were left off it.
            foreach (['to', 'cc', 'bcc'] as $field) {
                if (! is_array($deliveryPayload['message'][$field] ?? null)) {
                    continue;
                }

                $deliveryPayload['message'][$field] = array_values(array_filter(
                    $deliveryPayload['message'][$field],
                    static fn ($address): bool => is_array($address) && in_array(
                        strtolower(trim((string) ($address['email'] ?? ''))),
                        $deliveryPayload['envelope']['recipients'],
                        true,
                    ),
                ));
            }
        }

        $sentMessage = null;
        if ($gymSmtp !== null) {
            try {
                $sentMessage = $this->mailManager
                    ->build($gymSmtp)
                    ->getSymfonyTransport()
                    ->send(
                        $structuredEmail ?: new RawMessage($rawMime),
                        new Envelope(new Address($gymSmtp['username']), $recipientAddresses)
                    );
            } catch (\Throwable $e) {
                // Deliver it as the platform instead: an OTP arriving from
                // noreply beats one that never arrives.
                Log::warning('Cluster mail relay could not send as the gym mailbox; using the platform sender.', [
                    'requested_sender' => $requestedSender,
                    'message_id' => $validated['message_id'] ?? null,
                    'error' => $e->getMessage(),
                ]);

                $gymSmtp = null;
                $sender = $this->resolveAuthenticatedEnvelopeSender($sender, $mailerName);
                $this->normalizeStructuredEmailSender($structuredEmail, $sender, $requestedSender, $mailerName);
            }
        }

        try {
            if ($gymSmtp === null) {
                $sentMessage = $this->mailManager
                    ->mailer($mailerName)
                    ->getSymfonyTransport()
                    ->send(
                        $structuredEmail ?: new RawMessage($rawMime),
                        new Envelope($sender, $recipientAddresses)
                    );
            }
        } catch (\Throwable $e) {
            Log::warning('Cluster mail relay send failed on admin node', [
                'mailer' => $mailerName,
                'sender' => $sender->getAddress(),
                'requested_sender' => $requestedSender,
                'recipient_count' => count($recipientAddresses),
                'message_id' => $validated['message_id'] ?? null,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'message' => 'Admin mail send failed: ' . $e->getMessage(),
            ], 502);
        }

        $messageId = $validated['message_id'] ?? null;
        if ($sentMessage !== null) {
            try {
                $resolvedMessageId = $sentMessage->getMessageId();
                if (is_string($resolvedMessageId) && trim($resolvedMessageId) !== '') {
                    $messageId = $resolvedMessageId;
                }
            } catch (\Throwable) {
                // Some transports may not expose a message-id for raw MIME relay sends.
            }
        }

        try {
            $sentMime = $sentMessage?->toString()
                ?? ($structuredEmail instanceof Email ? $structuredEmail->toString() : $rawMime);
            $this->mailHistoryService->logRelayMessage($deliveryPayload, $messageId, $sentMime);
        } catch (\Throwable $e) {
            // The message has already been handed to the transport; a history
            // logging failure must not fail the relay — the client node would
            // treat it as a send failure and callers may retry, duplicating mail.
            Log::error('Cluster mail relay history logging failed', [
                'message_id' => $messageId,
                'error' => $e->getMessage(),
            ]);
        }

        return response()->json([
            'success' => true,
            'message_id' => $messageId ?: ($validated['message_id'] ?? null),
        ]);
    }

    /**
     * SMTP settings for sending as $address when it is a Mailcow mailbox of a
     * gym hosted on the calling node. A node can never send as another node's
     * gym this way.
     *
     * @return array<string,mixed>|null
     */
    private function gymSenderSmtp(string $address): ?array
    {
        $callerNode = app()->has('cluster_caller') ? app('cluster_caller') : null;
        $address = strtolower(trim($address));
        if (! $callerNode instanceof ServerNode || $address === '') {
            return null;
        }

        $gym = Gym::query()
            ->where('server_node_id', $callerNode->id)
            ->where(fn ($query) => $query
                ->where('settings->mailcow->provisioning->reply_mailbox', $address)
                ->orWhere('settings->mail->managed_sender->address', $address))
            ->first();

        return $gym instanceof Gym ? $this->mailcowProvisioning->gymSenderSmtp($gym, $address) : null;
    }

    private function resolveAdminMailerName(): string
    {
        $configured = trim((string) config('mail.mailers.cluster_relay.admin_mailer', ''));
        $mailers = (array) config('mail.mailers', []);

        if ($configured !== '' && isset($mailers[$configured]) && $configured !== 'cluster_relay') {
            return $configured;
        }

        $defaultMailer = trim((string) config('mail.default', ''));
        if ($defaultMailer !== '' && $defaultMailer !== 'cluster_relay' && isset($mailers[$defaultMailer])) {
            return $defaultMailer;
        }

        foreach (['smtp', 'mailcow', 'postmark', 'resend', 'sendmail', 'log', 'array'] as $candidate) {
            if (isset($mailers[$candidate]) && $candidate !== 'cluster_relay') {
                return $candidate;
            }
        }

        return 'log';
    }

    private function resolveAuthenticatedEnvelopeSender(Address $sender, string $mailerName): Address
    {
        $authenticatedSender = $this->resolveAuthenticatedSenderFromMailer($mailerName);
        if ($authenticatedSender === null) {
            return $sender;
        }

        if (strcasecmp($sender->getAddress(), $authenticatedSender) === 0) {
            return $sender;
        }

        Log::warning('Cluster mail relay adjusted envelope sender to authenticated mailer username.', [
            'mailer' => $mailerName,
            'requested_sender' => $sender->getAddress(),
            'authenticated_sender' => $authenticatedSender,
        ]);

        return new Address($authenticatedSender);
    }

    private function resolveAuthenticatedSenderFromMailer(string $mailerName): ?string
    {
        $mailers = (array) config('mail.mailers', []);
        $mailerConfig = is_array($mailers[$mailerName] ?? null) ? $mailers[$mailerName] : [];
        $username = trim((string) ($mailerConfig['username'] ?? ''));

        if ($username === '' || !filter_var($username, FILTER_VALIDATE_EMAIL)) {
            return null;
        }

        return strtolower($username);
    }

    private function normalizeStructuredEmailSender(?Email $email, Address $effectiveSender, string $requestedSender, string $mailerName): void
    {
        if (!$email instanceof Email) {
            return;
        }

        $effectiveAddress = strtolower($effectiveSender->getAddress());
        $from = $email->getFrom();
        $fromAddress = $from !== [] ? strtolower((string) $from[0]->getAddress()) : '';
        if ($fromAddress === $effectiveAddress) {
            return;
        }

        $email->from($effectiveSender);

        $requested = trim($requestedSender);
        if (
            $this->shouldPreserveRequestedSenderAsReplyTo($requested, $effectiveAddress)
            && $email->getReplyTo() === []
        ) {
            $email->replyTo(new Address($requested));
        }

        Log::warning('Cluster mail relay normalized structured email From header to authenticated sender.', [
            'mailer' => $mailerName,
            'requested_sender' => $requestedSender,
            'effective_sender' => $effectiveAddress,
        ]);
    }

    private function shouldPreserveRequestedSenderAsReplyTo(string $requestedSender, string $effectiveSender): bool
    {
        $requestedSender = strtolower(trim($requestedSender));
        if (
            $requestedSender === ''
            || !filter_var($requestedSender, FILTER_VALIDATE_EMAIL)
            || strcasecmp($requestedSender, $effectiveSender) === 0
        ) {
            return false;
        }

        $domain = strtolower(substr(strrchr($requestedSender, '@') ?: '', 1));
        if ($domain === '') {
            return false;
        }

        // Suppress placeholder/example reply-to values that come from default app config.
        if (
            in_array($domain, ['example.com', 'example.net', 'example.org', 'localhost'], true)
            || str_ends_with($domain, '.example')
        ) {
            return false;
        }

        return true;
    }

    /**
     * @param array<string,mixed> $payload
     */
    private function buildStructuredEmail(array $payload): ?Email
    {
        $message = is_array($payload['message'] ?? null) ? $payload['message'] : [];
        $envelope = is_array($payload['envelope'] ?? null) ? $payload['envelope'] : [];

        $htmlBody = $this->nullableBody($message['html_body'] ?? null);
        $textBody = $this->nullableBody($message['text_body'] ?? null);

        if ($htmlBody === null && $textBody === null) {
            return null;
        }

        $email = new Email();

        $subject = $this->resolveRelaySubject($message, $envelope);
        if ($subject !== '') {
            $email->subject($subject);
        }

        $from = $this->hydrateAddressList($message['from'] ?? []);
        if ($from === [] && isset($envelope['sender'])) {
            $from[] = new Address((string) $envelope['sender']);
        }
        if ($from !== []) {
            $email->from(...$from);
        }

        $to = $this->hydrateAddressList($message['to'] ?? []);
        if ($to === []) {
            $to = $this->hydrateEnvelopeRecipients($envelope['recipients'] ?? []);
        }
        if ($to !== []) {
            $email->to(...$to);
        }

        $cc = $this->hydrateAddressList($message['cc'] ?? []);
        if ($cc !== []) {
            $email->cc(...$cc);
        }

        $bcc = $this->hydrateAddressList($message['bcc'] ?? []);
        if ($bcc !== []) {
            $email->bcc(...$bcc);
        }

        $replyTo = $this->hydrateAddressList($message['reply_to'] ?? []);
        if ($replyTo !== []) {
            $email->replyTo(...$replyTo);
        }

        if ($textBody !== null) {
            $email->text($textBody);
        }

        if ($htmlBody !== null) {
            $email->html($htmlBody);
        }

        $this->applyRelayedHeaders($email, $message['headers'] ?? []);

        return $email;
    }

    /**
     * Put back the headers the client node sent along, such as the one-click
     * unsubscribe on a Reach campaign. Only the known list is accepted, so a
     * node cannot add headers that change who the email goes to.
     */
    private function applyRelayedHeaders(Email $email, mixed $headers): void
    {
        if (! is_array($headers)) {
            return;
        }

        $allowed = [];
        foreach (ClusterRelayTransport::RELAYED_HEADERS as $name) {
            $allowed[strtolower($name)] = $name;
        }

        $headerBag = $email->getHeaders();
        foreach ($headers as $header) {
            if (! is_array($header) || ! is_string($header['name'] ?? null) || ! is_string($header['value'] ?? null)) {
                continue;
            }

            $name = $allowed[strtolower(trim($header['name']))] ?? null;
            // A line break in a value would start a new header.
            $value = trim(str_replace(["\r", "\n"], ' ', $header['value']));

            if (
                $name === null
                || $value === ''
                || strlen($value) > ClusterRelayTransport::MAX_RELAYED_HEADER_LENGTH
                || $headerBag->has($name)
            ) {
                continue;
            }

            $headerBag->addTextHeader($name, $value);
        }
    }

    /**
     * @param mixed $addresses
     * @return Address[]
     */
    private function hydrateAddressList(mixed $addresses): array
    {
        if (!is_array($addresses)) {
            return [];
        }

        $resolved = [];
        foreach ($addresses as $address) {
            if (!is_array($address)) {
                continue;
            }

            $email = trim((string) ($address['email'] ?? ''));
            if ($email === '') {
                continue;
            }

            $name = $this->nullableTrimmedString($address['name'] ?? null);
            $resolved[] = new Address($email, $name ?? '');
        }

        return $resolved;
    }

    /**
     * @param mixed $recipients
     * @return Address[]
     */
    private function hydrateEnvelopeRecipients(mixed $recipients): array
    {
        if (!is_array($recipients)) {
            return [];
        }

        $resolved = [];
        foreach ($recipients as $recipient) {
            $email = trim((string) $recipient);
            if ($email === '') {
                continue;
            }

            $resolved[] = new Address($email);
        }

        return $resolved;
    }

    private function nullableBody(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        return $value !== '' ? $value : null;
    }

    private function nullableTrimmedString(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $trimmed = trim($value);

        return $trimmed !== '' ? $trimmed : null;
    }

    /**
     * @param  Address[]  $addresses
     * @return array<int,array{email:string,name:?string}>
     */
    private function addressListPayload(array $addresses): array
    {
        return array_values(array_filter(array_map(
            static function (Address $address): ?array {
                $email = strtolower(trim($address->getAddress()));
                if ($email === '') {
                    return null;
                }

                $name = trim((string) $address->getName());

                return [
                    'email' => $email,
                    'name' => $name !== '' ? $name : null,
                ];
            },
            $addresses,
        )));
    }

    /**
     * @param  array<string,mixed>  $message
     * @param  array<string,mixed>  $envelope
     */
    private function resolveRelaySubject(array $message, array $envelope): string
    {
        $subject = trim((string) ($message['subject'] ?? ''));
        if ($subject !== '') {
            return $subject;
        }

        $from = is_array($message['from'] ?? null) ? $message['from'] : [];
        $fromName = trim((string) ($from[0]['name'] ?? ''));
        if ($fromName !== '') {
            return 'Update from '.$fromName;
        }

        $sender = trim((string) ($envelope['sender'] ?? ''));
        if ($sender !== '' && str_contains($sender, '@')) {
            $localPart = trim((string) strstr($sender, '@', true));
            if ($localPart !== '') {
                return 'Update from '.$localPart;
            }
        }

        $appName = trim((string) config('app.name', 'Gyms Software'));

        return $appName !== '' ? $appName.' notification' : 'Notification';
    }
}
