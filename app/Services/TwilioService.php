<?php

namespace App\Services;

use App\Exceptions\Sms\SmsOperationException;
use App\Support\TwilioWebhookUrls;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Twilio\Rest\Client;
use Twilio\Security\RequestValidator;
use Illuminate\Http\Request;

class TwilioService
{
    protected ?Client $client = null;

    protected ?string $clientSignature = null;

    public function __construct(
        protected TwilioConfigService $twilioConfig,
    ) {
    }

    protected function client(): Client
    {
        $resolvedConfig = $this->twilioConfig->resolveConfig();
        $signature = md5(json_encode([
            $resolvedConfig['account_sid'] ?? '',
            $resolvedConfig['auth_token'] ?? '',
        ]));

        if ($this->client instanceof Client && $this->clientSignature === $signature) {
            return $this->client;
        }

        $this->clientSignature = $signature;

        return $this->client = new Client(
            (string) ($resolvedConfig['account_sid'] ?? ''),
            (string) ($resolvedConfig['auth_token'] ?? '')
        );
    }

    /**
     * @param array<string, mixed> $filters
     * @return array<int, array<string, mixed>>
     */
    public function searchNumbers(array $filters): array
    {
        $country = strtoupper(trim((string) ($filters['country'] ?? 'GB')));
        $type = match ((string) ($filters['type'] ?? 'local')) {
            'mobile' => 'mobile',
            'toll_free' => 'tollFree',
            default => 'local',
        };

        $options = array_filter([
            'areaCode' => $filters['areaCode'] ?? null,
            'contains' => $filters['contains'] ?? null,
            'smsEnabled' => $filters['smsEnabled'] ?? true,
            'mmsEnabled' => $filters['mmsEnabled'] ?? null,
            'voiceEnabled' => $filters['voiceEnabled'] ?? null,
            'faxEnabled' => $filters['faxEnabled'] ?? null,
            'excludeAllAddressRequired' => $filters['excludeAllAddressRequired'] ?? null,
            'excludeLocalAddressRequired' => $filters['excludeLocalAddressRequired'] ?? null,
            'excludeForeignAddressRequired' => $filters['excludeForeignAddressRequired'] ?? null,
            'beta' => $filters['beta'] ?? null,
            'inEmergencyEnabled' => $filters['inEmergencyEnabled'] ?? null,
            'inRegion' => $filters['inRegion'] ?? null,
            'inLocality' => $filters['inLocality'] ?? null,
            'inPostalCode' => $filters['inPostalCode'] ?? null,
        ], static fn ($value): bool => $value !== null && $value !== '');

        $numbers = $this->client()->availablePhoneNumbers($country)->{$type}->read($options, 20);

        return array_map(static function ($number): array {
            return [
                'phone_number' => (string) ($number->phoneNumber ?? ''),
                'friendly_name' => (string) ($number->friendlyName ?? ''),
                'lata' => (string) ($number->lata ?? ''),
                'locality' => (string) ($number->locality ?? ''),
                'region' => (string) ($number->region ?? ''),
                'postal_code' => (string) ($number->postalCode ?? ''),
                'capabilities' => [
                    'voice' => (bool) ($number->capabilities['voice'] ?? false),
                    'sms' => (bool) ($number->capabilities['SMS'] ?? $number->capabilities['sms'] ?? false),
                    'mms' => (bool) ($number->capabilities['MMS'] ?? $number->capabilities['mms'] ?? false),
                    'fax' => (bool) ($number->capabilities['fax'] ?? false),
                ],
            ];
        }, $numbers);
    }

    /**
     * @param array<string, mixed> $statusCallbackConfig
     */
    public function purchaseNumber(string $phoneNumber, array $statusCallbackConfig = []): object
    {
        $incomingNumber = $this->client()->incomingPhoneNumbers->create([
            'phoneNumber' => $phoneNumber,
            'friendlyName' => (string) ($statusCallbackConfig['friendly_name'] ?? 'Gym SMS'),
            'smsUrl' => (string) ($statusCallbackConfig['sms_url'] ?? ''),
            'smsMethod' => 'POST',
            'statusCallback' => (string) ($statusCallbackConfig['status_callback'] ?? ''),
            'statusCallbackMethod' => 'POST',
        ]);

        // The number is bought from here on. If the rest fails, hand it back:
        // the caller never learns its SID, so it would sit on the account
        // unused, and a retry for the same number would be refused because
        // we already own it.
        try {
            $messagingService = $this->client()->messaging->v1->services->create(
                (string) ($statusCallbackConfig['messaging_service_name'] ?? ('Gym SMS ' . $phoneNumber)),
                [
                    'statusCallback' => (string) ($statusCallbackConfig['status_callback'] ?? ''),
                    'inboundRequestUrl' => (string) ($statusCallbackConfig['sms_url'] ?? ''),
                    'useInboundWebhookOnNumber' => true,
                ]
            );

            $this->client()->messaging->v1->services($messagingService->sid)
                ->phoneNumbers
                ->create($incomingNumber->sid);
        } catch (\Throwable $e) {
            try {
                $this->releaseNumber((string) $incomingNumber->sid);
            } catch (\Throwable $releaseError) {
                report($releaseError);
            }

            throw $e;
        }

        return (object) [
            'sid' => (string) $incomingNumber->sid,
            'phoneNumber' => (string) $incomingNumber->phoneNumber,
            'messagingServiceSid' => (string) $messagingService->sid,
        ];
    }

    /**
     * @param array<string, mixed> $statusCallbackConfig
     */
    public function createMessagingService(array $statusCallbackConfig = []): object
    {
        $messagingService = $this->client()->messaging->v1->services->create(
            (string) ($statusCallbackConfig['messaging_service_name'] ?? 'Gym SMS'),
            [
                'statusCallback' => (string) ($statusCallbackConfig['status_callback'] ?? ''),
                'inboundRequestUrl' => (string) ($statusCallbackConfig['sms_url'] ?? ''),
            ]
        );

        return (object) [
            'messagingServiceSid' => (string) $messagingService->sid,
        ];
    }

    /**
     * Point a gym's number and Messaging Service at new addresses for member
     * replies and delivery reports.
     *
     * @param array<string, mixed> $callbackConfig
     */
    public function updateWebhooks(?string $numberSid, ?string $messagingServiceSid, array $callbackConfig): void
    {
        $smsUrl = (string) ($callbackConfig['sms_url'] ?? '');
        $statusCallback = (string) ($callbackConfig['status_callback'] ?? '');

        $numberSid = trim((string) $numberSid);
        if ($numberSid !== '') {
            $this->client()->incomingPhoneNumbers($numberSid)->update([
                'smsUrl' => $smsUrl,
                'smsMethod' => 'POST',
                'statusCallback' => $statusCallback,
                'statusCallbackMethod' => 'POST',
            ]);
        }

        $messagingServiceSid = trim((string) $messagingServiceSid);
        if ($messagingServiceSid !== '') {
            $this->client()->messaging->v1->services($messagingServiceSid)->update([
                'statusCallback' => $statusCallback,
                'inboundRequestUrl' => $smsUrl,
            ]);
        }
    }

    public function releaseNumber(string $sid): void
    {
        $this->client()->incomingPhoneNumbers($sid)->delete();
    }

    /**
     * @param  array<string, string>  $options
     */
    public function sendMessage(string $to, string $body, array $options = []): object
    {
        // Central kill switch: Software Admin → System Settings → SMS →
        // Danger Zone. Every outbound path goes through this method.
        if (app(SmsNotificationSettingsService::class)->outboundDisabled()) {
            throw new SmsOperationException(
                'Outgoing SMS is switched off in System Settings.',
                'sms_service_disabled',
                503,
            );
        }

        $payload = [
            'body' => $body,
        ];

        $messagingServiceSid = trim((string) ($options['messagingServiceSid'] ?? ''));
        $from = trim((string) ($options['from'] ?? ''));

        if ($messagingServiceSid !== '') {
            $payload['messagingServiceSid'] = $messagingServiceSid;
        } elseif ($from !== '') {
            $payload['from'] = $from;
        }

        // Ask for the delivery report on this node. The address saved on a
        // gym's Messaging Service when the number was bought can be another
        // node (the shared platform URL, or the node a gym has since moved
        // from), and a "failed" report is what gives the gym its credit back.
        // Only a public https address is sent; Twilio cannot reach others.
        $statusCallback = trim((string) ($options['statusCallback'] ?? ''));
        if ($statusCallback === '') {
            $statusCallback = TwilioWebhookUrls::forThisNode($this->twilioConfig)['status_callback'];
        }
        if (str_starts_with($statusCallback, 'https://')) {
            $payload['statusCallback'] = $statusCallback;
        }

        $client = $this->client();

        // On a client node, getting the client above fetched the Twilio
        // account from the admin node, with the admin's SMS switches. Check
        // again, so a kill switch set a moment ago stops this text as well,
        // not only the next one.
        if (app(SmsNotificationSettingsService::class)->outboundDisabled()) {
            throw new SmsOperationException(
                'Outgoing SMS is switched off in System Settings.',
                'sms_service_disabled',
                503,
            );
        }

        return $client->messages->create($to, $payload);
    }

    public function sendSms(string $from, string $to, string $body): object
    {
        return $this->sendMessage($to, $body, [
            'from' => $from,
        ]);
    }

    public function replaceAlphaSender(string $serviceSid, string $alphaSender): string
    {
        $serviceSid = trim($serviceSid);
        $alphaSender = trim($alphaSender);

        if ($serviceSid === '' || $alphaSender === '') {
            throw new RuntimeException('Messaging Service SID and alpha sender are required.');
        }

        $existing = $this->messagingApi()->get("/Services/{$serviceSid}/AlphaSenders")->throw()->json('alpha_senders', []);

        foreach ((array) $existing as $sender) {
            $sid = trim((string) data_get($sender, 'sid'));
            if ($sid !== '') {
                $this->messagingApi()->delete("/Services/{$serviceSid}/AlphaSenders/{$sid}")->throw();
            }
        }

        $response = $this->messagingApi()->asForm()->post("/Services/{$serviceSid}/AlphaSenders", [
            'AlphaSender' => $alphaSender,
        ])->throw();

        return (string) $response->json('sid', '');
    }

    public function upsertDestinationAlphaSender(string $serviceSid, string $alphaSender, string $isoCountryCode): string
    {
        $serviceSid = trim($serviceSid);
        $alphaSender = trim($alphaSender);
        $isoCountryCode = strtoupper(trim($isoCountryCode));

        if ($serviceSid === '' || $alphaSender === '' || $isoCountryCode === '') {
            throw new RuntimeException('Messaging Service SID, alpha sender, and country ISO are required.');
        }

        $existing = $this->messagingApi()->get("/Services/{$serviceSid}/DestinationAlphaSenders")->throw()->json('destination_alpha_senders', []);

        foreach ((array) $existing as $sender) {
            $sid = trim((string) data_get($sender, 'sid'));
            $existingIso = strtoupper(trim((string) data_get($sender, 'iso_country_code')));
            if ($sid !== '' && $existingIso === $isoCountryCode) {
                $this->messagingApi()->delete("/Services/{$serviceSid}/DestinationAlphaSenders/{$sid}")->throw();
            }
        }

        $response = $this->messagingApi()->asForm()->post("/Services/{$serviceSid}/DestinationAlphaSenders", [
            'AlphaSender' => $alphaSender,
            'IsoCountryCode' => $isoCountryCode,
        ])->throw();

        return (string) $response->json('sid', '');
    }

    public function validateWebhookSignature(Request $request): bool
    {
        $resolvedConfig = $this->twilioConfig->resolveConfig();
        $authToken = trim((string) ($resolvedConfig['auth_token'] ?? ''));
        $signature = (string) $request->header('X-Twilio-Signature', '');

        // With a blank token the key is an empty string, and anyone can work
        // out a signature that matches it.
        if ($authToken === '' || $signature === '') {
            return false;
        }

        $validator = new RequestValidator($authToken);
        $url = $request->fullUrl();

        return $validator->validate($signature, $url, $this->signedParameters($request));
    }

    /**
     * The POST fields exactly as Twilio sent them. By the time a controller
     * runs, Laravel's TrimStrings and ConvertEmptyStringsToNull middleware
     * have changed $request->post(), while Twilio signs the untouched values.
     * A reply of "Stop " (a keyboard suggestion adds the space) failed the
     * check, got a 403 and was lost, STOP included.
     *
     * @return array<string, mixed>
     */
    private function signedParameters(Request $request): array
    {
        $raw = (string) $request->getContent();
        $contentType = strtolower((string) $request->header('Content-Type', ''));
        if ($raw === '' || !str_contains($contentType, 'application/x-www-form-urlencoded')) {
            return $request->post();
        }

        $params = [];
        foreach (explode('&', $raw) as $pair) {
            if ($pair === '') {
                continue;
            }

            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = urldecode($key);
            $value = urldecode($value);

            // A repeated field is signed once per value.
            $params[$key] = array_key_exists($key, $params)
                ? array_merge((array) $params[$key], [$value])
                : $value;
        }

        return $params;
    }

    private function messagingApi()
    {
        $resolvedConfig = $this->twilioConfig->resolveConfig();

        return Http::acceptJson()
            ->withBasicAuth(
                (string) ($resolvedConfig['account_sid'] ?? ''),
                (string) ($resolvedConfig['auth_token'] ?? ''),
            )
            ->baseUrl('https://messaging.twilio.com/v1');
    }
}
