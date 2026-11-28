<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Mail\KioskRegistrationPaymentFailedMail;
use App\Mail\MemberCredentialsMail;
use App\Models\AuditLog;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use App\Services\GoCardlessWebhookService;
use App\Services\QrCodeService;
use App\Services\TenantContext;
use App\Support\MemberQrPayload;
use GoCardlessPro\Core\Exception\InvalidSignatureException;
use GoCardlessPro\Webhook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class GoCardlessWebhookController extends Controller
{
    /**
     * Handle incoming GoCardless webhook.
     */
    public function handle(Request $request, GoCardlessWebhookService $webhookService): Response
    {
        $startedAt = microtime(true);
        $durationMs = static fn (): int => max(1, (int) round((microtime(true) - $startedAt) * 1000));
        $payload = $request->getContent();
        $signature = (string) $request->header('Webhook-Signature', '');
        $environmentHint = $this->detectGoCardlessEnvironmentHint($request);
        $payloadDiagnostics = $this->extractWebhookPayloadDiagnostics($payload);
        $candidateSecrets = $this->resolveWebhookSecretCandidates($environmentHint);
        $baseContext = $this->webhookAttemptContext(
            $request,
            $payload,
            $signature,
            $environmentHint,
            $candidateSecrets,
            $payloadDiagnostics
        );

        if ($candidateSecrets === []) {
            Log::error('GoCardless webhook blocked: no webhook signing secret configured');

            $this->recordWebhookAttempt(
                array_merge($baseContext, [
                    'verification_status' => 'missing_secret',
                    'response_status' => 500,
                    'response_message' => 'Webhook secret missing',
                    'error' => 'No GoCardless webhook signing secret is configured.',
                    'duration_ms' => $durationMs(),
                ])
            );

            return response('Webhook secret is not configured', 500);
        }

        $events = null;
        $matchedSecretKey = null;
        $lastInvalidSignatureMessage = '';

        foreach ($candidateSecrets as $candidate) {
            try {
                $events = Webhook::parse($payload, $signature, (string) ($candidate['secret'] ?? ''));
                $matchedSecretKey = (string) ($candidate['key'] ?? '');
                break;
            } catch (InvalidSignatureException $exception) {
                $lastInvalidSignatureMessage = $exception->getMessage();
                continue;
            }
        }

        if ($events === null) {
            Log::warning('GoCardless webhook signature verification failed', [
                'error' => $lastInvalidSignatureMessage !== '' ? $lastInvalidSignatureMessage : 'Invalid signature',
                'environment_hint' => $environmentHint,
            ]);

            $this->recordWebhookAttempt(
                array_merge($baseContext, [
                    'verification_status' => 'invalid_signature',
                    'response_status' => 401,
                    'response_message' => 'Invalid signature',
                    'error' => $lastInvalidSignatureMessage !== '' ? $lastInvalidSignatureMessage : 'Invalid signature',
                    'duration_ms' => $durationMs(),
                ])
            );

            return response('Invalid signature', 401);
        }

        $eventsList = is_array($events) ? $events : iterator_to_array($events, false);

        try {
            $webhookService->handleEvents($eventsList);
        } catch (Throwable $exception) {
            report($exception);

            $this->recordWebhookAttempt(
                array_merge($baseContext, [
                    'verification_status' => 'processing_failed',
                    'matched_secret_key' => $matchedSecretKey,
                    'events_count' => count($eventsList),
                    'event_types' => $this->extractEventTypes($eventsList),
                    'response_status' => 500,
                    'response_message' => 'Webhook processing failed',
                    'error' => $exception->getMessage(),
                    'duration_ms' => $durationMs(),
                ])
            );

            return response('Webhook processing failed', 500);
        }

        $this->recordWebhookAttempt(
            array_merge($baseContext, [
                'verification_status' => 'verified',
                'matched_secret_key' => $matchedSecretKey,
                'events_count' => count($eventsList),
                'event_types' => $this->extractEventTypes($eventsList),
                'response_status' => 200,
                'response_message' => 'OK',
                'duration_ms' => $durationMs(),
            ])
        );

        return response('OK', 200);
    }

    public function returnFromFlow(
        Request $request,
        GoCardlessBillingService $billingService,
        QrCodeService $qrCodeService
    ): RedirectResponse {
        $state = strtolower(trim((string) $request->query('state', 'success')));

        // On the admin node one session cookie covers every gym's host, so a
        // phone still signed in to gym A brings A's gym context when
        // GoCardless sends it back to gym B. B's intent was then scoped away:
        // the page 404ed and a kiosk sign-up never got its sign-in email. The
        // intent's uuid is the key here, as it already is for a visitor who is
        // not signed in, so find it across gyms and finish as its own gym.
        $intent = BillingIntent::query()
            ->withoutGymScope()
            ->where('uuid', (string) $request->query('intent'))
            ->where('provider', 'gocardless')
            ->firstOrFail();

        $this->useIntentGymContext($intent);

        if ($state === 'exit') {
            $failedIntent = $billingService->markIntentFailed(
                $intent,
                'GoCardless checkout was cancelled before completion.',
                [
                    'provider_state' => 'exit',
                ]
            );

            $this->sendKioskFailureEmailIfNeeded($failedIntent);

            return redirect($billingService->resolveReturnRedirectPath($failedIntent));
        }

        try {
            $completedIntent = $billingService->completeHostedReturn($intent);
            $this->sendKioskCredentialsEmailIfNeeded($completedIntent, $qrCodeService);

            return redirect($billingService->resolveReturnRedirectPath($completedIntent));
        } catch (Throwable $exception) {
            report($exception);

            $failedIntent = $billingService->markIntentFailed(
                $intent,
                'GoCardless checkout did not complete.',
                array_filter([
                    'provider_state' => $state !== '' ? $state : null,
                    'provider_error' => $exception->getMessage(),
                ], static fn (mixed $value): bool => $value !== null && $value !== '')
            );

            $this->sendKioskFailureEmailIfNeeded($failedIntent);

            return redirect($billingService->resolveReturnRedirectPath($failedIntent));
        }
    }

    /**
     * Run the rest of the return as the intent's gym when the visitor's
     * session put a different gym in charge. The member, membership and PIN
     * checks all read the current gym, and a PIN checked against the wrong
     * gym could match another member's at the door. A visitor who is not
     * signed in has no gym context and is left as they are.
     */
    private function useIntentGymContext(BillingIntent $intent): void
    {
        $intentGymId = (int) $intent->gym_id;
        if ($intentGymId <= 0 || !app()->has('current_gym')) {
            return;
        }

        if ((int) app('current_gym') !== $intentGymId) {
            TenantContext::setCurrentGym($intentGymId);
        }
    }

    private function sendKioskCredentialsEmailIfNeeded(BillingIntent $intent, QrCodeService $qrCodeService): void
    {
        if ($intent->status !== 'completed' || !$this->intentIsKioskHandoff($intent)) {
            return;
        }

        $metadata = $this->intentMetadata($intent);
        if (filled($metadata['kiosk_handoff_credentials_email_sent_at'] ?? null)) {
            return;
        }

        $intent->loadMissing('gym', 'user');
        $gym = $intent->gym;
        $member = $intent->user;

        if (!$gym instanceof Gym || !$member instanceof User || !$member->isMember()) {
            return;
        }

        $email = trim((string) $member->email);
        if ($email === '') {
            return;
        }

        // A switched-off email is dropped without an error, so the rollback
        // below would not run: the member would get a new password and PIN
        // they never receive. Leave both alone and do not mark it sent.
        if (app(\App\Services\MemberCredentialsEmailService::class)->credentialsEmailSwitchedOff()) {
            return;
        }

        $tempPassword = Str::random(12);
        $pin = User::generateUniquePin((int) $member->gym_id);
        $signInQrPayload = MemberQrPayload::build(
            memberId: (int) $member->id,
            gymId: (int) $member->gym_id,
        );
        $signInQrSvg = $qrCodeService->svg($signInQrPayload, 160, 1);

        $originalPassword = $member->password;
        $originalPinCode = $member->pin_code;
        $originalMustChangePassword = (bool) $member->must_change_password;

        $member->forceFill([
            'password' => Hash::make($tempPassword),
            'must_change_password' => true,
            'pin_code' => User::encodePinForStorage($pin),
        ])->save();

        try {
            Mail::to($email)->send(new MemberCredentialsMail(
                gym: $gym,
                member: $member,
                tempPassword: $tempPassword,
                pinCode: $pin,
                signInQrPayload: $signInQrPayload,
                signInQrSvg: $signInQrSvg,
                loginUrl: $this->resolveGymAuthLoginUrl($gym, 'member')
            ));
        } catch (Throwable $exception) {
            $member->forceFill([
                'password' => $originalPassword,
                'pin_code' => $originalPinCode,
                'must_change_password' => $originalMustChangePassword,
            ])->save();

            report($exception);

            return;
        }

        $this->mergeIntentMetadata($intent, [
            'kiosk_handoff_credentials_email_sent_at' => now()->toIso8601String(),
        ]);
    }

    private function sendKioskFailureEmailIfNeeded(BillingIntent $intent): void
    {
        if ($intent->status !== 'failed' || !$this->intentIsKioskHandoff($intent)) {
            return;
        }

        $metadata = $this->intentMetadata($intent);
        if (filled($metadata['kiosk_handoff_failure_email_sent_at'] ?? null)) {
            return;
        }

        $intent->loadMissing('gym', 'user');
        $gym = $intent->gym;
        if (!$gym instanceof Gym) {
            return;
        }

        $recipientEmail = $this->resolveFailureRecipientEmail($intent, $metadata);
        if ($recipientEmail === '') {
            return;
        }

        $reason = trim((string) ($metadata['failure_reason'] ?? 'GoCardless checkout did not complete.'));
        $retryUrl = $this->resolveKioskRetryUrl($intent, $metadata);

        try {
            Mail::to($recipientEmail)->send(new KioskRegistrationPaymentFailedMail(
                gym: $gym,
                recipientEmail: $recipientEmail,
                reason: $reason !== '' ? $reason : 'GoCardless checkout did not complete.',
                retryUrl: $retryUrl,
            ));
        } catch (Throwable $exception) {
            report($exception);

            return;
        }

        $this->mergeIntentMetadata($intent, [
            'kiosk_handoff_failure_email_sent_at' => now()->toIso8601String(),
        ]);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function resolveFailureRecipientEmail(BillingIntent $intent, array $metadata): string
    {
        $pendingEmail = strtolower(trim((string) data_get($metadata, 'pending_member_profile.email', '')));
        if ($pendingEmail !== '') {
            return $pendingEmail;
        }

        return strtolower(trim((string) ($intent->user?->email ?? '')));
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function resolveKioskRetryUrl(BillingIntent $intent, array $metadata): ?string
    {
        $retryPath = trim((string) ($metadata['kiosk_handoff_retry_path'] ?? ''));
        if ($retryPath === '') {
            return null;
        }

        if (str_starts_with($retryPath, 'http://') || str_starts_with($retryPath, 'https://')) {
            return $retryPath;
        }

        $retryPath = '/' . ltrim($retryPath, '/');

        $host = $this->normalizeTenantHost((string) ($intent->return_host ?? ''));
        if ($host === '') {
            $intent->loadMissing('gym');
            $host = $intent->gym instanceof Gym ? (string) $this->resolveGymTenantHost($intent->gym) : '';
        }

        if ($host === '') {
            return url($retryPath);
        }

        return 'https://' . $host . $retryPath;
    }

    private function intentIsKioskHandoff(BillingIntent $intent): bool
    {
        return (bool) ($this->intentMetadata($intent)['kiosk_handoff'] ?? false);
    }

    /**
     * @return array<string, mixed>
     */
    private function intentMetadata(BillingIntent $intent): array
    {
        return is_array($intent->metadata) ? $intent->metadata : [];
    }

    /**
     * @param array<string, mixed> $updates
     */
    private function mergeIntentMetadata(BillingIntent $intent, array $updates): void
    {
        $metadata = $this->intentMetadata($intent);

        foreach ($updates as $key => $value) {
            if ($value === null) {
                continue;
            }

            $metadata[$key] = $value;
        }

        $intent->forceFill([
            'metadata' => $metadata,
        ])->save();
    }

    private function detectGoCardlessEnvironmentHint(Request $request): string
    {
        $origin = strtolower(trim((string) $request->header('Origin', '')));

        if (str_contains($origin, 'api-sandbox.gocardless.com')) {
            return 'sandbox';
        }

        if (str_contains($origin, 'api.gocardless.com')) {
            return 'live';
        }

        $referer = strtolower(trim((string) $request->header('Referer', '')));

        if (str_contains($referer, 'sandbox')) {
            return 'sandbox';
        }

        if (str_contains($referer, 'gocardless.com')) {
            return 'live';
        }

        return 'unknown';
    }

    /**
     * @return array<int, array{key: string, secret: string}>
     */
    private function resolveWebhookSecretCandidates(string $environmentHint): array
    {
        $allSecretsByKey = $this->configuredWebhookSecretsByKey();

        $orderedKeys = match ($environmentHint) {
            'sandbox' => [
                'services.gocardless.webhook_secret_sandbox',
                'services.gocardless.webhook_secret',
            ],
            'live' => [
                'services.gocardless.webhook_secret_live',
                'services.gocardless.webhook_secret',
            ],
            default => [
                'services.gocardless.webhook_secret',
                'services.gocardless.webhook_secret_sandbox',
                'services.gocardless.webhook_secret_live',
            ],
        };

        $seenSecrets = [];
        $candidates = [];

        foreach ($orderedKeys as $key) {
            foreach ($allSecretsByKey[$key] ?? [] as $secret) {
                $fingerprint = hash('sha256', $secret);
                if (isset($seenSecrets[$fingerprint])) {
                    continue;
                }

                $seenSecrets[$fingerprint] = true;
                $candidates[] = [
                    'key' => $key,
                    'secret' => $secret,
                ];
            }
        }

        return $candidates;
    }

    /**
     * @return array{
     *   services.gocardless.webhook_secret_sandbox: array<int, string>,
     *   services.gocardless.webhook_secret_live: array<int, string>,
     *   services.gocardless.webhook_secret: array<int, string>
     * }
     */
    private function configuredWebhookSecretsByKey(): array
    {
        return [
            'services.gocardless.webhook_secret_sandbox' => $this->explodeWebhookSecrets((string) config('services.gocardless.webhook_secret_sandbox', '')),
            'services.gocardless.webhook_secret_live' => $this->explodeWebhookSecrets((string) config('services.gocardless.webhook_secret_live', '')),
            'services.gocardless.webhook_secret' => $this->explodeWebhookSecrets((string) config('services.gocardless.webhook_secret', '')),
        ];
    }

    /**
     * @return array<int, string>
     */
    private function explodeWebhookSecrets(string $rawSecrets): array
    {
        $rawSecrets = trim($rawSecrets);
        if ($rawSecrets === '') {
            return [];
        }

        $parts = preg_split('/[\r\n,;]+/', $rawSecrets) ?: [];

        $normalized = array_values(array_filter(array_map(
            static fn (string $value): string => trim($value),
            $parts
        ), static fn (string $value): bool => $value !== ''));

        return array_values(array_unique($normalized));
    }

    /**
     * @param iterable<int, object|array<string, mixed>> $events
     * @return array<int, string>
     */
    private function extractEventTypes(iterable $events): array
    {
        $types = [];

        foreach ($events as $event) {
            if (is_array($event)) {
                $resourceType = trim((string) ($event['resource_type'] ?? ''));
                $action = trim((string) ($event['action'] ?? ''));
            } else {
                $resourceType = trim((string) ($event->resource_type ?? ''));
                $action = trim((string) ($event->action ?? ''));
            }

            if ($resourceType === '' && $action === '') {
                continue;
            }

            $types[] = ($resourceType !== '' ? $resourceType : 'unknown') . '.' . ($action !== '' ? $action : 'unknown');
        }

        return array_values(array_unique($types));
    }

    /**
     * @param array<int, array{key: string, secret: string}> $candidateSecrets
     * @return array<string, mixed>
     */
    private function webhookAttemptContext(
        Request $request,
        string $payload,
        string $signature,
        string $environmentHint,
        array $candidateSecrets,
        array $payloadDiagnostics
    ): array {
        $signature = trim($signature);
        $payloadHash = hash('sha256', $payload);
        $configuredSecretsByKey = $this->configuredWebhookSecretsByKey();
        $expectedSecretKey = $this->expectedWebhookSecretKeyForEnvironment($environmentHint);

        $candidateKeys = array_values(array_unique(array_map(
            static fn (array $candidate): string => (string) ($candidate['key'] ?? ''),
            $candidateSecrets
        )));

        $candidateSecretFingerprints = array_values(array_map(
            fn (array $candidate): array => [
                'key' => (string) ($candidate['key'] ?? ''),
                'fingerprint' => $this->fingerprintSecret((string) ($candidate['secret'] ?? '')),
            ],
            $candidateSecrets
        ));

        $configuredSecretCounts = [];
        $configuredSecretFingerprints = [];

        foreach ($configuredSecretsByKey as $key => $secrets) {
            $configuredSecretCounts[$key] = count($secrets);
            $configuredSecretFingerprints[$key] = array_values(array_map(
                fn (string $secret): string => $this->fingerprintSecret($secret),
                $secrets
            ));
        }

        return [
            'received_at' => now()->toIso8601String(),
            'origin' => trim((string) $request->header('Origin', '')),
            'user_agent' => trim((string) $request->header('User-Agent', '')),
            'content_type' => trim((string) $request->header('Content-Type', '')),
            'cf_ray' => trim((string) $request->header('CF-Ray', '')),
            'request_ip' => trim((string) $request->ip()),
            'environment_hint' => $environmentHint,
            'payload_sha256' => $payloadHash,
            'payload_bytes' => strlen($payload),
            'payload_preview' => mb_substr($payload, 0, 2000),
            'signature_present' => $signature !== '',
            'signature_fingerprint' => $signature !== '' ? substr(hash('sha256', $signature), 0, 16) : '',
            'webhook_id' => (string) ($payloadDiagnostics['webhook_id'] ?? ''),
            'event_ids' => $payloadDiagnostics['event_ids'] ?? [],
            'diagnostics' => [
                'expected_secret_key' => $expectedSecretKey,
                'expected_secret_configured' => (($configuredSecretCounts[$expectedSecretKey] ?? 0) > 0),
                'candidate_secret_keys' => $candidateKeys,
                'candidate_secret_count' => count($candidateSecrets),
                'candidate_secret_fingerprints' => $candidateSecretFingerprints,
                'configured_secret_counts' => $configuredSecretCounts,
                'configured_secret_fingerprints' => $configuredSecretFingerprints,
                'configured_webhook_secret' => trim((string) config('services.gocardless.webhook_secret', '')) !== '',
                'configured_webhook_secret_sandbox' => trim((string) config('services.gocardless.webhook_secret_sandbox', '')) !== '',
                'configured_webhook_secret_live' => trim((string) config('services.gocardless.webhook_secret_live', '')) !== '',
            ],
        ];
    }

    private function expectedWebhookSecretKeyForEnvironment(string $environmentHint): string
    {
        return match ($environmentHint) {
            'sandbox' => 'services.gocardless.webhook_secret_sandbox',
            'live' => 'services.gocardless.webhook_secret_live',
            default => 'services.gocardless.webhook_secret',
        };
    }

    private function fingerprintSecret(string $secret): string
    {
        $secret = trim($secret);

        return $secret !== '' ? substr(hash('sha256', $secret), 0, 16) : '';
    }

    /**
     * @return array{webhook_id: string, event_ids: array<int, string>}
     */
    private function extractWebhookPayloadDiagnostics(string $payload): array
    {
        $decoded = json_decode($payload, true);
        if (!is_array($decoded)) {
            return [
                'webhook_id' => '',
                'event_ids' => [],
            ];
        }

        $webhookId = trim((string) data_get($decoded, 'meta.webhook_id', ''));
        $eventIds = [];
        $events = data_get($decoded, 'events', []);

        if (is_array($events)) {
            foreach ($events as $event) {
                if (!is_array($event)) {
                    continue;
                }

                $eventId = trim((string) ($event['id'] ?? ''));
                if ($eventId !== '') {
                    $eventIds[] = $eventId;
                }
            }
        }

        return [
            'webhook_id' => $webhookId,
            'event_ids' => array_values(array_unique($eventIds)),
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    private function recordWebhookAttempt(array $payload): void
    {
        try {
            AuditLog::query()->create([
                'gym_id' => null,
                'user_id' => null,
                'auditable_type' => 'App\\Models\\System',
                'auditable_id' => 0,
                'event' => 'gocardless_webhook',
                'old_values' => null,
                'new_values' => $payload,
                'ip_address' => data_get($payload, 'request_ip'),
                'user_agent' => data_get($payload, 'user_agent'),
                'url' => request()->fullUrl(),
                'notes' => (string) data_get($payload, 'response_message', 'GoCardless webhook'),
            ]);
        } catch (Throwable $exception) {
            Log::warning('Failed to persist GoCardless webhook diagnostics record', [
                'error' => $exception->getMessage(),
            ]);
        }
    }

    private function resolveGymAuthLoginUrl(Gym $gym, string $surface): string
    {
        $surface = trim($surface, '/');
        $host = $this->resolveGymTenantHost($gym);

        if ($host !== null && $host !== '') {
            return 'https://' . $host . '/' . $surface . '/login';
        }

        return url('/' . $surface . '/login');
    }

    private function resolveGymTenantHost(Gym $gym): ?string
    {
        // Only once it is live: see Gym::liveCustomDomain().
        $customDomain = $this->normalizeTenantHost($gym->liveCustomDomain());
        if ($customDomain !== '') {
            return $customDomain;
        }

        $baseDomain = $this->normalizeTenantHost((string) config('cluster.cloudflare.base_domain', 'gyms.software'));
        $subdomain = $this->normalizeTenantHost((string) ($gym->subdomain ?? ''));

        if ($subdomain !== '' && $baseDomain !== '') {
            return $subdomain . '.' . $baseDomain;
        }

        $slug = $this->normalizeTenantHost((string) ($gym->slug ?? ''));
        if ($slug !== '' && $baseDomain !== '') {
            return $slug . '.' . $baseDomain;
        }

        return null;
    }

    private function normalizeTenantHost(string $value): string
    {
        $value = trim($value);
        if ($value === '') {
            return '';
        }

        if (str_contains($value, '://')) {
            $parsedHost = parse_url($value, PHP_URL_HOST);
            $value = is_string($parsedHost) ? $parsedHost : '';
        } else {
            $value = preg_replace('#^https?://#i', '', $value) ?? $value;
            $value = explode('/', $value, 2)[0];
        }

        return strtolower(trim($value, '.'));
    }
}
