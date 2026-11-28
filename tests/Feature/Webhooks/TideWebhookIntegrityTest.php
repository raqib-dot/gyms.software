<?php

namespace Tests\Feature\Webhooks;

use App\Data\TidePaymentReceived;
use App\Events\PaymentSucceeded;
use App\Exceptions\TideWebhookConflict;
use App\Models\Gym;
use App\Models\Payment;
use App\Models\PaymentWebhookReceipt;
use App\Models\User;
use App\Services\TideWebhookProcessor;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TideWebhookIntegrityTest extends TestCase
{
    use DatabaseTruncation;

    protected function setUp(): void
    {
        parent::setUp();
        config()->set('services.tide.account_id', 'account-test-1');
        config()->set('services.tide.webhook_secret', 'tide-webhook-test-secret');
    }

    public function test_provider_event_ids_are_unique(): void
    {
        PaymentWebhookReceipt::query()->create([
            'provider' => 'tide', 'provider_event_id' => 'evt-1',
            'payload_hash' => str_repeat('a', 64), 'event_type' => 'payment.received',
            'status' => 'received', 'attempts' => 0,
        ]);

        $this->expectException(\Illuminate\Database\QueryException::class);

        PaymentWebhookReceipt::query()->create([
            'provider' => 'tide', 'provider_event_id' => 'evt-1',
            'payload_hash' => str_repeat('b', 64), 'event_type' => 'payment.received',
            'status' => 'received', 'attempts' => 0,
        ]);
    }

    public function test_payload_adapter_normalizes_exact_decimal_money(): void
    {
        $raw = json_encode($this->payload(), JSON_THROW_ON_ERROR);
        $event = TidePaymentReceived::fromPayload(json_decode($raw, true, flags: JSON_THROW_ON_ERROR), $raw);

        $this->assertSame(4999, $event->amountMinor);
        $this->assertSame('GBP', $event->currency);
        $this->assertSame(hash('sha256', $raw), $event->payloadHash);
    }

    #[DataProvider('invalidAmounts')]
    public function test_payload_adapter_rejects_ambiguous_amounts(mixed $amount): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);
        TidePaymentReceived::fromPayload($this->payload(['data' => ['amount' => $amount]]), '{}');
    }

    public static function invalidAmounts(): array
    {
        return [[49], [49.9], ['49'], ['49.999'], [-1], ['not-money']];
    }

    public function test_processor_succeeds_once_for_an_exact_match(): void
    {
        Event::fake([PaymentSucceeded::class]);
        $payment = $this->pendingPayment();
        $processor = app(TideWebhookProcessor::class);
        $event = $this->event();

        $first = $processor->process($event);
        $second = $processor->process($event);

        $this->assertSame('processed', $first->status);
        $this->assertSame($first->id, $second->id);
        $payment->refresh();
        $this->assertSame('succeeded', $payment->status);
        $this->assertSame('txn-1', $payment->provider_payment_id);
        $this->assertSame(1, PaymentWebhookReceipt::query()->count());
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }

    #[DataProvider('semanticMismatches')]
    public function test_processor_records_semantic_mismatches_without_mutation(
        array $overrides,
        string $reason,
    ): void {
        Event::fake([PaymentSucceeded::class]);
        $payment = $this->pendingPayment();

        $receipt = app(TideWebhookProcessor::class)->process($this->event($overrides));

        $this->assertSame('needs_review', $receipt->status);
        $this->assertSame($reason, $receipt->reason_code);
        $this->assertSame('pending', $payment->fresh()->status);
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    public static function semanticMismatches(): array
    {
        return [
            'account' => [['data' => ['account_id' => 'other-account']], 'account_mismatch'],
            'direction' => [['data' => ['direction' => 'debit']], 'direction_mismatch'],
            'currency' => [['data' => ['currency' => 'USD']], 'currency_mismatch'],
            'amount' => [['data' => ['amount' => '50.00']], 'amount_mismatch'],
        ];
    }

    public function test_processor_records_an_unknown_reference_for_review(): void
    {
        $receipt = app(TideWebhookProcessor::class)->process(
            $this->event(['data' => ['reference' => 'PAY-NOT-FOUND']]),
        );

        $this->assertSame('needs_review', $receipt->status);
        $this->assertSame('payment_not_found', $receipt->reason_code);
        $this->assertNull($receipt->payment_id);
    }

    public function test_reused_event_id_with_different_content_is_a_conflict(): void
    {
        $this->pendingPayment();
        $processor = app(TideWebhookProcessor::class);
        $processor->process($this->event());

        $this->expectException(TideWebhookConflict::class);
        $processor->process($this->event(['data' => ['amount' => '50.00']]));
    }

    public function test_http_transport_maps_signature_payload_and_duplicate_results(): void
    {
        Event::fake([PaymentSucceeded::class]);
        $this->pendingPayment();
        $payload = $this->payload();

        $this->postTide($payload)->assertOk();
        $this->postTide($payload)->assertOk();
        $this->postTide($payload, 'wrong-secret')->assertUnauthorized();
        $this->postTide(['id' => 'evt-invalid'])->assertStatus(422);

        $this->assertSame(1, PaymentWebhookReceipt::query()->count());
        Event::assertDispatchedTimes(PaymentSucceeded::class, 1);
    }

    public function test_http_transport_rejects_unconfigured_signature_secret(): void
    {
        config()->set('services.tide.webhook_secret', '');
        $this->postTide($this->payload())->assertUnauthorized();
    }

    public function test_http_transport_returns_conflict_for_reused_event_content(): void
    {
        $this->pendingPayment();
        $this->postTide($this->payload())->assertOk();
        $this->postTide($this->payload(['data' => ['amount' => '50.00']]))->assertStatus(409);
    }

    public function test_unconfigured_account_is_retryable(): void
    {
        $payment = $this->pendingPayment();
        config()->set('services.tide.account_id', '');
        $this->postTide($this->payload())->assertStatus(503);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    public function test_transient_processor_errors_are_retryable(): void
    {
        $payment = $this->pendingPayment();
        $processor = $this->createMock(TideWebhookProcessor::class);
        $processor->method('process')->willThrowException(new RuntimeException('database unavailable'));
        $this->app->instance(TideWebhookProcessor::class, $processor);
        $this->postTide($this->payload(['id' => 'evt-transient']))->assertStatus(503);
        $this->assertSame('pending', $payment->fresh()->status);
    }

    private function payload(array $overrides = []): array
    {
        return array_replace_recursive([
            'id' => 'evt-1',
            'event_type' => 'payment.received',
            'data' => [
                'transaction_id' => 'txn-1',
                'reference' => 'PAY-TIDE-1',
                'amount' => '49.99',
                'currency' => 'gbp',
                'account_id' => 'account-test-1',
                'direction' => 'credit',
            ],
        ], $overrides);
    }

    private function event(array $overrides = []): TidePaymentReceived
    {
        $payload = $this->payload($overrides);
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);

        return TidePaymentReceived::fromPayload($payload, $raw);
    }

    private function pendingPayment(): Payment
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create(['gym_id' => $gym->id]);

        return Payment::factory()->pending()->create([
            'gym_id' => $gym->id,
            'user_id' => $user->id,
            'payment_provider' => 'tide',
            'payment_reference' => 'PAY-TIDE-1',
            'amount' => '49.99',
            'currency' => 'GBP',
        ]);
    }

    private function postTide(array $payload, string $secret = 'tide-webhook-test-secret'): TestResponse
    {
        $raw = json_encode($payload, JSON_THROW_ON_ERROR);
        $signature = hash_hmac('sha256', $raw, $secret);

        return $this->call(
            'POST',
            '/api/webhooks/tide',
            [],
            [],
            [],
            ['CONTENT_TYPE' => 'application/json', 'HTTP_X_TIDE_SIGNATURE' => $signature],
            $raw,
        );
    }
}
