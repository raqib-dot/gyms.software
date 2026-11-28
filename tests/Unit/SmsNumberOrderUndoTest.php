<?php

namespace Tests\Unit;

use App\Models\GymSmsAddon;
use App\Services\SmsBillingService;
use App\Services\StripeBillingConfigService;
use App\Services\TwilioConfigService;
use App\Services\TwilioService;
use Mockery;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;
use Twilio\Exceptions\RestException;
use Twilio\Http\Client as HttpClient;
use Twilio\Http\Response;
use Twilio\Rest\Client;

/**
 * A number order that falls through has to be undone on both sides: the
 * monthly charge comes off the gym's Stripe subscription, and a number
 * Twilio already sold us is handed back.
 */
class SmsNumberOrderUndoTest extends TestCase
{
    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    public function test_the_number_is_handed_back_when_its_messaging_service_cannot_be_set_up(): void
    {
        $http = new ScriptedTwilioHttpClient(failMessagingService: true);

        try {
            $this->twilio($http)->purchaseNumber('+442080000000');
            $this->fail('The Messaging Service error should reach the caller.');
        } catch (RestException) {
            // Expected.
        }

        // Left on the account, nothing records it and a retry for the same
        // number is refused because we already own it.
        $this->assertSame([
            'POST /2010-04-01/Accounts/ACtest/IncomingPhoneNumbers.json',
            'POST /v1/Services',
            'DELETE /2010-04-01/Accounts/ACtest/IncomingPhoneNumbers/PN123.json',
        ], $http->calls);
    }

    public function test_a_number_that_was_never_bought_is_not_released(): void
    {
        $http = new ScriptedTwilioHttpClient(failPurchase: true);

        try {
            $this->twilio($http)->purchaseNumber('+442080000000');
            $this->fail('The purchase error should reach the caller.');
        } catch (RestException) {
            // Expected.
        }

        $this->assertSame([
            'POST /2010-04-01/Accounts/ACtest/IncomingPhoneNumbers.json',
        ], $http->calls);
    }

    public function test_a_completed_purchase_keeps_its_number(): void
    {
        $http = new ScriptedTwilioHttpClient;

        $purchase = $this->twilio($http)->purchaseNumber('+442080000000');

        $this->assertSame('PN123', $purchase->sid);
        $this->assertSame('MG123', $purchase->messagingServiceSid);
        $this->assertSame([
            'POST /2010-04-01/Accounts/ACtest/IncomingPhoneNumbers.json',
            'POST /v1/Services',
            'POST /v1/Services/MG123/PhoneNumbers',
        ], $http->calls);
    }

    public function test_the_monthly_charge_is_deleted_from_the_subscription(): void
    {
        $stripe = FakeStripeHttpClient::install()
            ->stub('GET', '/v1/subscription_items/si_sms_number_123', ['id' => 'si_sms_number_123', 'object' => 'subscription_item'])
            ->stub('DELETE', '/v1/subscription_items/si_sms_number_123', ['id' => 'si_sms_number_123', 'object' => 'subscription_item', 'deleted' => true]);

        $this->billing()->removeNumberSubscriptionItem($this->addon('si_sms_number_123'));

        $stripe->assertCalled('DELETE', '/v1/subscription_items/si_sms_number_123');
    }

    public function test_a_charge_already_deleted_in_stripe_counts_as_removed(): void
    {
        FakeStripeHttpClient::install()
            ->stubError('GET', '/v1/subscription_items/si_sms_number_123', [
                'type' => 'invalid_request_error',
                'code' => 'resource_missing',
                'message' => 'No such subscription_item: si_sms_number_123',
            ], 404);

        // An admin who deleted the item by hand must still be able to cancel
        // the order, or the gym can never choose another number.
        $this->billing()->removeNumberSubscriptionItem($this->addon('si_sms_number_123'));

        $this->addToAssertionCount(1);
    }

    public function test_any_other_stripe_refusal_is_reported_to_the_caller(): void
    {
        FakeStripeHttpClient::install()
            ->stubError('GET', '/v1/subscription_items/si_sms_number_123', [
                'type' => 'api_error',
                'message' => 'Stripe had a problem.',
            ], 500);

        $this->expectException(\Stripe\Exception\ApiErrorException::class);

        $this->billing()->removeNumberSubscriptionItem($this->addon('si_sms_number_123'));
    }

    private function addon(string $subscriptionItemId): GymSmsAddon
    {
        return (new GymSmsAddon)->forceFill(['stripe_subscription_item_id' => $subscriptionItemId]);
    }

    private function billing(): SmsBillingService
    {
        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_sms_number',
            'secret' => 'sk_test_sms_number',
            'webhook_secret' => 'whsec_sms_number',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);

        return app(SmsBillingService::class);
    }

    private function twilio(ScriptedTwilioHttpClient $http): TwilioService
    {
        $config = Mockery::mock(TwilioConfigService::class);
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
 * Stands in for Twilio's HTTP layer during a number purchase.
 */
class ScriptedTwilioHttpClient implements HttpClient
{
    /** @var array<int, string> */
    public array $calls = [];

    public function __construct(
        private readonly bool $failPurchase = false,
        private readonly bool $failMessagingService = false,
    ) {
    }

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
        $path = (string) parse_url($url, PHP_URL_PATH);
        $this->calls[] = strtoupper($method) . ' ' . $path;

        if (strtoupper($method) === 'DELETE') {
            return new Response(204, '', []);
        }

        if (str_ends_with($path, '/IncomingPhoneNumbers.json')) {
            return $this->failPurchase
                ? $this->error(400, '+442080000000 is not available.')
                : new Response(201, (string) json_encode(['sid' => 'PN123', 'phone_number' => '+442080000000']), []);
        }

        if ($path === '/v1/Services') {
            return $this->failMessagingService
                ? $this->error(500, 'Messaging Service could not be created.')
                : new Response(201, (string) json_encode(['sid' => 'MG123']), []);
        }

        return new Response(201, (string) json_encode(['sid' => 'PN123']), []);
    }

    private function error(int $status, string $message): Response
    {
        return new Response($status, (string) json_encode(['code' => 20000, 'message' => $message, 'status' => $status]), []);
    }
}
