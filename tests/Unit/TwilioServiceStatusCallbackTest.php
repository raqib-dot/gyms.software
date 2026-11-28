<?php

namespace Tests\Unit;

use App\Services\SmsNotificationSettingsService;
use App\Services\TwilioConfigService;
use App\Services\TwilioService;
use Mockery;
use Tests\TestCase;
use Twilio\Http\Client as HttpClient;
use Twilio\Http\Response;
use Twilio\Rest\Client;

/**
 * Every text asks Twilio for its delivery report on the node that sent it.
 * A "failed" report is what gives the gym its credit back, and the address
 * saved on a gym's Messaging Service can be another node.
 */
class TwilioServiceStatusCallbackTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $settings = Mockery::mock(SmsNotificationSettingsService::class);
        $settings->shouldReceive('outboundDisabled')->andReturn(false);
        $this->app->instance(SmsNotificationSettingsService::class, $settings);
    }

    public function test_a_text_from_a_client_node_asks_for_the_report_at_that_node(): void
    {
        config(['cluster.node_role' => 'client', 'app.url' => 'https://node-7.gyms.software']);
        $http = new RecordingTwilioHttpClient;

        $this->service($http, 'https://admin.gyms.software')
            ->sendMessage('+447700900123', 'Hello', ['messagingServiceSid' => 'MG123']);

        $this->assertCount(1, $http->requests);
        $data = $http->requests[0]['data'];
        $this->assertSame('MG123', $data['MessagingServiceSid'] ?? null);
        $this->assertSame('https://node-7.gyms.software/webhooks/twilio/status', $data['StatusCallback'] ?? null);
    }

    public function test_the_admin_node_uses_the_webhook_base_url(): void
    {
        config(['cluster.node_role' => 'admin', 'app.url' => 'https://gyms.software']);
        $http = new RecordingTwilioHttpClient;

        $this->service($http, 'https://admin.gyms.software')
            ->sendMessage('+447700900123', 'Hello', ['from' => '+442080000000']);

        $this->assertSame('https://admin.gyms.software/webhooks/twilio/status', $http->requests[0]['data']['StatusCallback'] ?? null);
    }

    public function test_no_report_address_is_sent_when_twilio_could_not_reach_it(): void
    {
        config(['cluster.node_role' => 'client', 'app.url' => 'http://127.0.0.1:8000']);
        $http = new RecordingTwilioHttpClient;

        $this->service($http, '')
            ->sendMessage('+447700900123', 'Hello', ['messagingServiceSid' => 'MG123']);

        $this->assertCount(1, $http->requests);
        $this->assertArrayNotHasKey('StatusCallback', $http->requests[0]['data']);
    }

    private function service(RecordingTwilioHttpClient $http, string $webhookBaseUrl): TwilioService
    {
        $config = Mockery::mock(TwilioConfigService::class);
        $config->shouldReceive('resolveConfig')->andReturn([
            'account_sid' => 'ACtest',
            'auth_token' => 'token',
            'webhook_base_url' => $webhookBaseUrl,
        ]);

        $client = new Client('ACtest', 'token', null, null, $http);

        return new class($config, $client) extends TwilioService
        {
            public function __construct(TwilioConfigService $config, private readonly Client $fakeClient)
            {
                parent::__construct($config);
            }

            protected function client(): Client
            {
                return $this->fakeClient;
            }
        };
    }
}

/**
 * Stands in for Twilio's HTTP layer, so the real SDK builds the request.
 */
class RecordingTwilioHttpClient implements HttpClient
{
    /** @var array<int, array{method: string, url: string, data: array<string, mixed>}> */
    public array $requests = [];

    public function request(
        string $method,
        string $url,
        array $params = [],
        array $data = [],
        array $headers = [],
        ?string $user = null,
        ?string $password = null,
        ?int $timeout = null
    ): Response {
        $this->requests[] = ['method' => $method, 'url' => $url, 'data' => $data];

        return new Response(201, (string) json_encode([
            'sid' => 'SMTEST',
            'status' => 'queued',
            'account_sid' => 'ACtest',
        ]), []);
    }
}
