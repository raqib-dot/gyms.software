<?php

namespace Tests\Feature\Sms;

use App\Exceptions\Sms\SmsOperationException;
use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Setting;
use App\Services\ServerConnector;
use App\Services\SmsNotificationSettingsService;
use App\Services\SmsSendingPolicyService;
use App\Services\TwilioConfigService;
use App\Services\TwilioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;
use Twilio\Http\Client as TwilioHttpClient;
use Twilio\Http\Response as TwilioResponse;
use Twilio\Rest\Client;

/**
 * The SMS switches on Software Admin → System Settings → SMS are saved on the
 * admin node. Gyms on client nodes text through the same Twilio account, so
 * the Danger Zone switch, Member Messages and the opt-out words must reach
 * those nodes too. They come down with the Twilio account.
 */
class ClientNodeSmsSettingsTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_admin_node_sends_its_sms_switches_with_the_twilio_account(): void
    {
        config()->set('cluster.node_role', 'admin');
        app(SmsNotificationSettingsService::class)->setOutboundDisabled(true);
        app(SmsNotificationSettingsService::class)->setEnabled('member_messages', false);
        Setting::set(SmsSendingPolicyService::OPT_OUT_KEYWORDS_KEY, 'STOP,UNSUB');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/twilio')
            ->assertOk();

        $sms = $response->json()['sms_settings'];
        $this->assertSame(['value' => '1', 'type' => 'boolean'], $sms[SmsNotificationSettingsService::OUTBOUND_DISABLED_KEY]);
        $this->assertSame(['value' => '0', 'type' => 'boolean'], $sms['sms.notifications.member_messages']);
        $this->assertSame(['value' => 'STOP,UNSUB', 'type' => 'string'], $sms[SmsSendingPolicyService::OPT_OUT_KEYWORDS_KEY]);
        // Never saved on the admin node: the client uses the same default.
        $this->assertArrayHasKey(SmsSendingPolicyService::UNICODE_ENABLED_KEY, $sms);
        $this->assertNull($sms[SmsSendingPolicyService::UNICODE_ENABLED_KEY]);
    }

    public function test_a_client_node_follows_the_admins_sms_switches(): void
    {
        config()->set('cluster.node_role', 'client');
        // An old copy on this node that the admin has since reset.
        Setting::set(SmsSendingPolicyService::UNICODE_ENABLED_KEY, false, 'boolean');

        $this->fakeAdmin([
            SmsNotificationSettingsService::OUTBOUND_DISABLED_KEY => ['value' => '1', 'type' => 'boolean'],
            'sms.notifications.member_messages' => ['value' => '0', 'type' => 'boolean'],
            SmsSendingPolicyService::OPT_OUT_KEYWORDS_KEY => ['value' => 'STOP,UNSUB', 'type' => 'string'],
            SmsSendingPolicyService::UNICODE_ENABLED_KEY => null,
        ]);

        $settings = app(SmsNotificationSettingsService::class);
        $policy = app(SmsSendingPolicyService::class);

        $this->assertTrue($settings->outboundDisabled());
        $this->assertFalse($settings->enabled('member_messages'));
        $this->assertTrue($policy->matchesOptOut('unsub'));
        $this->assertTrue($policy->unicodeEnabled());

        // Every read above was served by one request to the admin node.
        Http::assertSentCount(1);
    }

    public function test_the_kill_switch_stops_a_text_from_a_client_node_straight_away(): void
    {
        config()->set('cluster.node_role', 'client');
        // This node's copy was refreshed moments ago and says SMS is on.
        Cache::put(SmsNotificationSettingsService::REFRESHED_MARKER_KEY, true, 60);

        // The admin has just pressed Disable All SMS.
        $this->fakeAdmin([
            SmsNotificationSettingsService::OUTBOUND_DISABLED_KEY => ['value' => '1', 'type' => 'boolean'],
        ]);

        $twilioHttp = new ClientNodeRecordingTwilioHttpClient;
        $twilio = new class(app(TwilioConfigService::class), new Client('ACtest', 'token', null, null, $twilioHttp)) extends TwilioService
        {
            public function __construct(TwilioConfigService $config, private readonly Client $fakeClient)
            {
                parent::__construct($config);
            }

            protected function client(): Client
            {
                // The real fetch from the admin node, then a Twilio client
                // that only records.
                $this->twilioConfig->resolveConfig();

                return $this->fakeClient;
            }
        };

        try {
            $twilio->sendMessage('+447700900123', 'Hello', ['messagingServiceSid' => 'MG123']);
            $this->fail('The text should have been stopped.');
        } catch (SmsOperationException $e) {
            $this->assertSame('sms_service_disabled', $e->reason);
        }

        $this->assertSame([], $twilioHttp->requests);
    }

    public function test_a_client_node_keeps_its_last_copy_when_the_admin_node_cannot_be_reached(): void
    {
        config()->set('cluster.node_role', 'client');
        Setting::set(SmsNotificationSettingsService::OUTBOUND_DISABLED_KEY, true, 'boolean');

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->andThrow(new \RuntimeException('admin unreachable'));
        $this->app->instance(ServerConnector::class, $connector);

        $this->assertTrue(app(SmsNotificationSettingsService::class)->outboundDisabled());
    }

    public function test_a_failed_fetch_is_not_repeated_straight_away_for_the_sms_settings(): void
    {
        config()->set('cluster.node_role', 'client');
        Setting::set(SmsSendingPolicyService::OPT_OUT_KEYWORDS_KEY, 'STOP,UNSUB');

        Http::preventStrayRequests();
        Http::fake([
            'https://admin.test/api/internal/config/twilio' => Http::response(['success' => false], 504),
        ]);
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->andReturnUsing(fn () => Http::baseUrl('https://admin.test'));
        $this->app->instance(ServerConnector::class, $connector);

        // An inbound text: the signature check fetches the Twilio account,
        // then the reply is read against the opt-out words.
        app(TwilioConfigService::class)->resolveConfig();
        $this->assertTrue(app(SmsSendingPolicyService::class)->matchesOptOut('unsub'));

        // One slow request to the admin node, not two.
        Http::assertSentCount(1);
    }

    /**
     * @param  array<string, mixed>  $smsSettings
     */
    private function fakeAdmin(array $smsSettings): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://admin.test/api/internal/config/twilio' => Http::response([
                'success' => true,
                'twilio' => [
                    'account_sid' => 'ACtest',
                    'auth_token' => 'token',
                    'webhook_base_url' => 'https://admin.test',
                ],
                'sms_settings' => $smsSettings,
            ]),
        ]);

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->andReturnUsing(fn () => Http::baseUrl('https://admin.test'));
        $this->app->instance(ServerConnector::class, $connector);
    }
}

/**
 * Stands in for Twilio's HTTP layer and records what would have been sent.
 */
class ClientNodeRecordingTwilioHttpClient implements TwilioHttpClient
{
    /** @var array<int, array{method: string, url: string}> */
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
    ): TwilioResponse {
        $this->requests[] = ['method' => $method, 'url' => $url];

        return new TwilioResponse(201, (string) json_encode(['sid' => 'SMTEST', 'status' => 'queued']), []);
    }
}
