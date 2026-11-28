<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Services\GoCardlessClientFactory;
use App\Services\GoCardlessService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * What GoCardlessService sends to the Payments and Refunds endpoints.
 */
class GoCardlessServiceRequestsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.gocardless.force_http_client' => true,
            'services.gocardless.api_base_sandbox' => 'https://api-sandbox.gocardless.com',
        ]);
    }

    public function test_a_payment_is_sent_in_the_gyms_currency_without_losing_a_penny(): void
    {
        $gym = $this->connectedGym('EUR');

        Http::fake([
            'https://api-sandbox.gocardless.com/payments' => Http::response([
                'payments' => ['id' => 'PM_REQ_1', 'status' => 'pending_submission'],
            ], 201),
        ]);

        $payment = app(GoCardlessService::class)->createPaymentForMandate($gym, 'MD_REQ_1', 19.99, 'Membership - Monthly', 7, 42);

        $this->assertSame('PM_REQ_1', $payment->id);
        Http::assertSent(function (HttpRequest $request): bool {
            $body = $request->data()['payments'] ?? [];

            return $request->url() === 'https://api-sandbox.gocardless.com/payments'
                && ($body['amount'] ?? null) === 1999
                && ($body['currency'] ?? null) === 'EUR'
                && ($body['links']['mandate'] ?? null) === 'MD_REQ_1'
                && $request->hasHeader('Idempotency-Key');
        });
    }

    public function test_two_different_charges_on_the_same_day_get_different_idempotency_keys(): void
    {
        $gym = $this->connectedGym('GBP');
        $keys = [];

        Http::fake(function (HttpRequest $request) use (&$keys) {
            $keys[] = $request->header('Idempotency-Key')[0] ?? null;

            return Http::response(['payments' => ['id' => 'PM_REQ_' . count($keys)]], 201);
        });

        $service = app(GoCardlessService::class);
        $service->createPaymentForMandate($gym, 'MD_REQ_1', 30.00, 'Membership Retry - Gold', 7, 42);
        $service->createPaymentForMandate($gym, 'MD_REQ_1', 30.00, 'Membership Retry 2 - Gold', 7, 42);

        $this->assertCount(2, array_unique($keys));
    }

    public function test_a_refund_confirms_the_total_refunded_so_far(): void
    {
        $gym = $this->connectedGym('GBP');

        Http::fake([
            'https://api-sandbox.gocardless.com/refunds' => Http::response([
                'refunds' => ['id' => 'RF_REQ_1', 'status' => 'created'],
            ], 201),
        ]);

        $result = app(GoCardlessService::class)->refundGymPayment($gym, 'PM_REQ_1', 5.10, 15.10, 'refund:payment-1:2');

        $this->assertTrue($result['success']);
        $this->assertSame('RF_REQ_1', $result['refund_id']);
        Http::assertSent(function (HttpRequest $request): bool {
            $body = $request->data()['refunds'] ?? [];

            return ($body['amount'] ?? null) === 510
                && ($body['total_amount_confirmation'] ?? null) === 1510
                && ($body['links']['payment'] ?? null) === 'PM_REQ_1'
                && ($request->header('Idempotency-Key')[0] ?? null) === 'refund:payment-1:2';
        });
    }

    public function test_a_refund_without_a_connection_is_refused_rather_than_thrown(): void
    {
        $gym = Gym::factory()->create();

        $result = app(GoCardlessService::class)->refundGymPayment($gym, 'PM_REQ_1', 5.00);

        $this->assertFalse($result['success']);
    }

    public function test_a_payment_retry_uses_the_gyms_own_account(): void
    {
        $gym = $this->connectedGym('GBP');

        Http::fake([
            'https://api-sandbox.gocardless.com/payments/PM_REQ_9/actions/retry' => Http::response([
                'payments' => ['id' => 'PM_REQ_9', 'status' => 'pending_submission'],
            ]),
        ]);

        $payment = app(GoCardlessService::class)->retryPayment('PM_REQ_9', $gym);

        $this->assertSame('pending_submission', $payment->status);
        Http::assertSent(fn (HttpRequest $request): bool => $request->hasHeader('Authorization', 'Bearer gym_token_' . $gym->id));
    }

    public function test_fields_are_read_from_a_pro_sdk_resource(): void
    {
        // The SDK keeps resource fields protected; json_encode() alone would
        // lose the id, so outbound payments could not be tracked.
        $apiResponse = new \GoCardlessPro\Core\ApiResponse(new \GuzzleHttp\Psr7\Response(201, [], json_encode([
            'outbound_payments' => ['id' => 'OUT_SDK_1', 'status' => 'pending_approval', 'amount' => 2500],
        ])));
        $resource = new \GoCardlessPro\Resources\OutboundPayment($apiResponse->body->outbound_payments, $apiResponse);

        $method = new \ReflectionMethod(GoCardlessService::class, 'resourceToArray');
        $array = $method->invoke(app(GoCardlessService::class), $resource);

        $this->assertSame('OUT_SDK_1', $array['id'] ?? null);
        $this->assertSame('pending_approval', $array['status'] ?? null);
    }

    public function test_a_withdrawal_is_sent_through_the_pro_sdk(): void
    {
        // The SDK's method is withdraw(). Calling a name it does not have
        // failed before any request left, so no withdrawal could be made.
        config([
            'services.gocardless.force_http_client' => false,
            'services.gocardless.outbound_payments_enabled' => true,
        ]);
        $gym = $this->connectedGym('GBP');

        $sent = [];
        $stack = \GuzzleHttp\HandlerStack::create(new \GuzzleHttp\Handler\MockHandler([
            new \GuzzleHttp\Psr7\Response(201, ['Content-Type' => 'application/json'], json_encode([
                'outbound_payments' => ['id' => 'OUT_WD_1', 'status' => 'pending_approval', 'amount' => 12500],
            ])),
        ]));
        $stack->push(\GuzzleHttp\Middleware::history($sent));
        $sdk = new \GoCardlessPro\Client([
            'access_token' => 'gym_token_' . $gym->id,
            'environment' => \GoCardlessPro\Environment::SANDBOX,
            'http_client' => new \GuzzleHttp\Client(['handler' => $stack, 'base_uri' => 'https://api-sandbox.gocardless.com']),
        ]);
        $this->app->instance(GoCardlessClientFactory::class, new class($sdk) extends GoCardlessClientFactory {
            public function __construct(private object $sdk) {}

            public function makeForConnection(GymPaymentConnection $connection): object
            {
                return $this->sdk;
            }
        });

        $result = app(GoCardlessService::class)->createWithdrawalOutboundPayment($gym, 12500, 'Move funds out', [
            'reference' => 'GYM PAYOUT',
        ]);

        $this->assertSame('OUT_WD_1', $result['id'] ?? null);
        $this->assertCount(1, $sent);
        $this->assertSame('/outbound_payments/withdrawal', $sent[0]['request']->getUri()->getPath());
        $body = json_decode((string) $sent[0]['request']->getBody(), true);
        $this->assertSame(12500, $body['data']['amount'] ?? null);
        $this->assertSame('GYM PAYOUT', $body['data']['reference'] ?? null);
        $this->assertSame('CR_REQ_1', $body['data']['links']['creditor'] ?? null);
    }

    public function test_a_withdrawal_is_sent_the_same_way_without_the_sdk(): void
    {
        config(['services.gocardless.outbound_payments_enabled' => true]);
        $gym = $this->connectedGym('GBP');

        Http::fake([
            'https://api-sandbox.gocardless.com/outbound_payments/withdrawal' => Http::response([
                'outbound_payments' => ['id' => 'OUT_WD_2', 'status' => 'pending_approval'],
            ], 201),
        ]);

        $result = app(GoCardlessService::class)->createWithdrawalOutboundPayment($gym, 12500, 'Move funds out');

        $this->assertSame('OUT_WD_2', $result['id'] ?? null);
        Http::assertSent(function (HttpRequest $request): bool {
            $body = json_decode($request->body(), true)['data'] ?? [];

            return $request->url() === 'https://api-sandbox.gocardless.com/outbound_payments/withdrawal'
                && ($body['amount'] ?? null) === 12500
                && ($body['links']['creditor'] ?? null) === 'CR_REQ_1';
        });
    }

    private function connectedGym(string $currency): Gym
    {
        $gym = Gym::factory()->create(['currency' => $currency]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'gym_token_' . $gym->id,
            'provider_creditor_id' => 'CR_REQ_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        return $gym;
    }
}
