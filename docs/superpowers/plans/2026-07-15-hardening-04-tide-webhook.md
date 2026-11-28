# Tide Webhook Integrity Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Ensure Tide can mark a payment successful only after a signed, idempotent event exactly matches its reference, account, direction, amount, currency, and expected state.

**Architecture:** Parse the repository's current Tide payload into an immutable data object, persist its provider event ID, and reconcile through a service that locks the receipt and payment in one database transaction. The controller only verifies transport, maps response classes, and never mutates a payment itself.

**Tech Stack:** Laravel 12, Eloquent, MySQL transactions, HMAC-SHA256, PHPUnit

## Global Constraints

- Use `payment_provider`, `payment_reference`, `provider_payment_id`, and `processed_at`; remove all use of nonexistent Tide payment columns.
- Require `TIDE_WEBHOOK_SECRET` and `TIDE_ACCOUNT_ID`.
- Accept amounts only as decimal strings with exactly two fractional digits, then compare integer minor units.
- Store safe reconciliation fields, never secrets or raw payloads.
- Dispatch `PaymentSucceeded` once and only after transaction commit.
- Return 4xx for invalid signatures/payloads and 5xx only for retryable processing failures.

---

## File Structure

- Create `database/migrations/2026_07_15_000001_create_payment_webhook_receipts_table.php`.
- Create `database/migrations/tenant/2026_07_15_000001_create_payment_webhook_receipts_table.php`.
- Create `app/Models/PaymentWebhookReceipt.php`.
- Create `app/Data/TidePaymentReceived.php`.
- Create `app/Exceptions/TideWebhookConflict.php`.
- Create `app/Services/TideWebhookProcessor.php`.
- Modify `config/services.php`, `phpunit.xml`, and `app/Services/TideService.php`.
- Replace `app/Http/Controllers/Webhooks/TideWebhookController.php`.
- Create `tests/Feature/Webhooks/TideWebhookIntegrityTest.php`.

### Task 1: Persist provider event receipts

**Files:**
- Create: `database/migrations/2026_07_15_000001_create_payment_webhook_receipts_table.php`
- Create: `database/migrations/tenant/2026_07_15_000001_create_payment_webhook_receipts_table.php`
- Create: `app/Models/PaymentWebhookReceipt.php`
- Create: `tests/Feature/Webhooks/TideWebhookIntegrityTest.php`

**Interfaces:**
- Produces: unique receipt key `(provider, provider_event_id)` and final statuses `processed` or `needs_review`.

- [ ] **Step 1: Write the failing unique-event test**

Create the test file with these imports, database trait, setup, and first test. Later tasks add methods to the same class.

```php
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
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\Event;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class TideWebhookIntegrityTest extends TestCase
{
    use DatabaseMigrations;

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
}
```

- [ ] **Step 2: Verify the missing model/table failure**

Run: `php -d memory_limit=512M vendor/bin/phpunit tests/Feature/Webhooks/TideWebhookIntegrityTest.php --filter=provider_event_ids_are_unique --no-coverage`

Expected: FAIL because the receipt model/table is absent.

- [ ] **Step 3: Create the same schema in both migration trees**

```php
Schema::create('payment_webhook_receipts', function (Blueprint $table): void {
    $table->id();
    $table->string('provider', 32);
    $table->string('provider_event_id', 191);
    $table->char('payload_hash', 64);
    $table->string('event_type', 100);
    $table->string('status', 32)->default('received');
    $table->string('reason_code', 64)->nullable();
    $table->foreignId('payment_id')->nullable()->constrained()->nullOnDelete();
    $table->json('reconciliation_data')->nullable();
    $table->unsignedInteger('attempts')->default(0);
    $table->timestamp('processed_at')->nullable();
    $table->timestamps();
    $table->unique(['provider', 'provider_event_id'], 'payment_webhook_provider_event_unique');
    $table->index(['provider', 'status'], 'payment_webhook_provider_status_index');
});
```

Both `down()` methods call `Schema::dropIfExists('payment_webhook_receipts');`.

- [ ] **Step 4: Create the receipt model**

```php
final class PaymentWebhookReceipt extends Model
{
    protected $guarded = [];

    protected function casts(): array
    {
        return ['reconciliation_data' => 'array', 'attempts' => 'integer', 'processed_at' => 'datetime'];
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function isFinal(): bool
    {
        return in_array($this->status, ['processed', 'needs_review'], true);
    }
}
```

- [ ] **Step 5: Re-run the test and commit**

Run the command from Step 2; expected PASS.

```powershell
git add database/migrations/2026_07_15_000001_create_payment_webhook_receipts_table.php database/migrations/tenant/2026_07_15_000001_create_payment_webhook_receipts_table.php app/Models/PaymentWebhookReceipt.php tests/Feature/Webhooks/TideWebhookIntegrityTest.php
git commit -m "feat: persist payment webhook receipts"
```

### Task 2: Add the strict payload adapter

**Files:**
- Create: `app/Data/TidePaymentReceived.php`
- Modify: `tests/Feature/Webhooks/TideWebhookIntegrityTest.php`

**Interfaces:**
- Produces: `TidePaymentReceived::fromPayload(array $payload, string $rawBody): self`.

- [ ] **Step 1: Write failing normalization tests**

```php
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
```

- [ ] **Step 2: Run the adapter tests**

Run: `php -d memory_limit=512M vendor/bin/phpunit tests/Feature/Webhooks/TideWebhookIntegrityTest.php --filter=payload_adapter --no-coverage`

Expected: FAIL because the adapter is absent.

- [ ] **Step 3: Create the immutable adapter**

```php
final readonly class TidePaymentReceived
{
    public function __construct(
        public string $eventId, public string $transactionId, public string $reference,
        public int $amountMinor, public string $currency, public string $accountId,
        public string $direction, public string $payloadHash,
    ) {}

    public static function fromPayload(array $payload, string $rawBody): self
    {
        $data = Validator::make($payload, [
            'id' => ['required', 'string', 'max:191'],
            'event_type' => ['required', 'in:payment.received'],
            'data.transaction_id' => ['required', 'string', 'max:191'],
            'data.reference' => ['required', 'string', 'max:191'],
            'data.amount' => ['required', 'string', 'regex:/\A\d{1,12}\.\d{2}\z/'],
            'data.currency' => ['required', 'string', 'regex:/\A[A-Za-z]{3}\z/'],
            'data.account_id' => ['required', 'string', 'max:191'],
            'data.direction' => ['required', 'string', 'max:32'],
        ])->validate();
        [$whole, $fraction] = explode('.', $data['data']['amount'], 2);

        return new self(
            $data['id'], $data['data']['transaction_id'], $data['data']['reference'],
            ((int) $whole * 100) + (int) $fraction,
            strtoupper($data['data']['currency']), $data['data']['account_id'],
            strtolower($data['data']['direction']), hash('sha256', $rawBody),
        );
    }

    public function reconciliationData(): array
    {
        return [
            'transaction_id' => $this->transactionId, 'reference' => $this->reference,
            'amount_minor' => $this->amountMinor, 'currency' => $this->currency,
            'account_id' => $this->accountId, 'direction' => $this->direction,
        ];
    }
}
```

- [ ] **Step 4: Re-run the adapter tests and commit**

Expected: all normalization and rejection cases pass.

```powershell
git add app/Data/TidePaymentReceived.php tests/Feature/Webhooks/TideWebhookIntegrityTest.php
git commit -m "feat: validate Tide payment events"
```

### Task 3: Reconcile through a locked transaction

**Files:**
- Create: `app/Exceptions/TideWebhookConflict.php`
- Create: `app/Services/TideWebhookProcessor.php`
- Modify: `tests/Feature/Webhooks/TideWebhookIntegrityTest.php`

**Interfaces:**
- Consumes: `TidePaymentReceived` and `services.tide.account_id`.
- Produces: `process(TidePaymentReceived $event): PaymentWebhookReceipt`.

- [ ] **Step 1: Write failing success, mismatch, unmatched, and duplicate tests**

Add these complete methods to `TideWebhookIntegrityTest`:

```php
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
```

- [ ] **Step 2: Run the processor cases**

Run: `php -d memory_limit=512M vendor/bin/phpunit tests/Feature/Webhooks/TideWebhookIntegrityTest.php --filter=processor --no-coverage`

Expected: FAIL because the processor is absent.

- [ ] **Step 3: Implement receipt acquisition and row locking**

Create the conflict exception:

```php
<?php

namespace App\Exceptions;

use RuntimeException;

final class TideWebhookConflict extends RuntimeException {}
```

At the top of `process()`, fail retryably when the receiving account is not configured:

```php
if (trim((string) config('services.tide.account_id')) === '') {
    throw new RuntimeException('Tide receiving account is not configured.');
}
```

```php
$receipt = PaymentWebhookReceipt::query()->firstOrCreate(
    ['provider' => 'tide', 'provider_event_id' => $event->eventId],
    ['payload_hash' => $event->payloadHash, 'event_type' => 'payment.received',
     'status' => 'received', 'attempts' => 0,
     'reconciliation_data' => $event->reconciliationData()],
);
if (! hash_equals((string) $receipt->payload_hash, $event->payloadHash)) {
    throw new TideWebhookConflict('A Tide event ID was reused with different content.');
}

return DB::transaction(function () use ($receipt, $event): PaymentWebhookReceipt {
    $receipt = PaymentWebhookReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
    if ($receipt->isFinal()) return $receipt;
    $receipt->increment('attempts');

    $payment = Payment::withoutGlobalScopes()
        ->where('payment_provider', 'tide')
        ->where('payment_reference', $event->reference)
        ->whereIn('status', ['pending', 'processing'])
        ->lockForUpdate()->first();

    if ($payment === null) return $this->needsReview($receipt, 'payment_not_found');
    if (($reason = $this->mismatchReason($payment, $event)) !== null) {
        return $this->needsReview($receipt, $reason, $payment);
    }

    $payment->metadata = array_merge($payment->metadata ?? [], [
        'tide_transaction_id' => $event->transactionId,
        'tide_event_id' => $event->eventId,
        'tide_account_id' => $event->accountId,
    ]);
    $payment->save();
    $payment->markAsSuccessful($event->transactionId);
    if ($payment->membership_id !== null) $payment->membership()->update(['payment_status' => 'paid']);
    if ($payment->transaction_id !== null) $payment->transaction()->update(['payment_status' => 'paid']);

    $receipt->update(['status' => 'processed', 'reason_code' => null,
        'payment_id' => $payment->id, 'processed_at' => now()]);
    DB::afterCommit(fn () => event(new PaymentSucceeded($payment->fresh())));
    return $receipt->fresh();
}, 3);
```

Implement the comparison helpers exactly as follows so no floating-point comparison enters reconciliation:

```php
private function mismatchReason(Payment $payment, TidePaymentReceived $event): ?string
{
    $accountId = trim((string) config('services.tide.account_id'));
    if (! hash_equals($accountId, $event->accountId)) {
        return 'account_mismatch';
    }
    if ($event->direction !== 'credit') return 'direction_mismatch';
    if (strtoupper((string) $payment->currency) !== $event->currency) return 'currency_mismatch';

    $amount = (string) $payment->amount;
    if (preg_match('/\A\d{1,12}\.\d{2}\z/', $amount) !== 1) return 'amount_mismatch';
    [$whole, $fraction] = explode('.', $amount, 2);
    $paymentMinor = ((int) $whole * 100) + (int) $fraction;

    return $paymentMinor === $event->amountMinor ? null : 'amount_mismatch';
}

private function needsReview(
    PaymentWebhookReceipt $receipt,
    string $reason,
    ?Payment $payment = null,
): PaymentWebhookReceipt {
    $receipt->update([
        'status' => 'needs_review',
        'reason_code' => $reason,
        'payment_id' => $payment?->id,
        'processed_at' => now(),
    ]);
    Log::warning('Tide webhook requires reconciliation', [
        'provider_event_id' => $receipt->provider_event_id,
        'reason_code' => $reason,
        'reconciliation_data' => $receipt->reconciliation_data,
    ]);

    return $receipt->fresh();
}
```

Add exact imports for `Payment`, `PaymentWebhookReceipt`, `PaymentSucceeded`, `DB`, and `Log`. Do not import or call the controller from the processor.

- [ ] **Step 4: Run every processor case and commit**

Expected: success, mismatch, unmatched, and duplicate cases pass.

```powershell
git add app/Exceptions/TideWebhookConflict.php app/Services/TideWebhookProcessor.php tests/Feature/Webhooks/TideWebhookIntegrityTest.php
git commit -m "fix: reconcile Tide payments transactionally"
```

### Task 4: Replace controller transport and finish configuration

**Files:**
- Modify: `config/services.php:61-64`
- Modify: `phpunit.xml:64-67`
- Modify: `app/Services/TideService.php:410-480`
- Replace: `app/Http/Controllers/Webhooks/TideWebhookController.php`
- Modify: `tests/Feature/Webhooks/TideWebhookIntegrityTest.php`

**Interfaces:**
- Produces: 200 for processed/duplicate/review events, 401 for signature failure, 409 for a provider event-ID/content conflict, 422 for malformed payloads, and 503 for transient failures.

- [ ] **Step 1: Add failing HTTP response tests**

Add these complete transport tests and helper:

```php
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

public function test_unconfigured_account_and_transient_processor_errors_are_retryable(): void
{
    $payment = $this->pendingPayment();
    config()->set('services.tide.account_id', '');
    $this->postTide($this->payload())->assertStatus(503);
    $this->assertSame('pending', $payment->fresh()->status);

    config()->set('services.tide.account_id', 'account-test-1');
    $processor = $this->createMock(TideWebhookProcessor::class);
    $processor->method('process')->willThrowException(new RuntimeException('database unavailable'));
    $this->app->instance(TideWebhookProcessor::class, $processor);
    $this->postTide($this->payload(['id' => 'evt-transient']))->assertStatus(503);
    $this->assertSame('pending', $payment->fresh()->status);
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
```

- [ ] **Step 2: Add explicit Tide settings**

```php
'tide' => [
    'url' => env('TIDE_API_URL', 'https://api.tide.co/v1'),
    'api_key' => env('TIDE_API_KEY'),
    'account_id' => env('TIDE_ACCOUNT_ID'),
    'webhook_secret' => env('TIDE_WEBHOOK_SECRET'),
    'environment' => env('TIDE_ENV', 'sandbox'),
],
```

Add to `phpunit.xml`:

```xml
<env name="TIDE_ACCOUNT_ID" value="account-test-1"/>
<env name="TIDE_WEBHOOK_SECRET" value="tide-webhook-test-secret"/>
```

- [ ] **Step 3: Make signature verification safe and single-sourced**

```php
public function verifyWebhookSignature(string $payload, ?string $signature): bool
{
    $secret = trim((string) config('services.tide.webhook_secret'));
    if ($secret === '' || ! is_string($signature) || trim($signature) === '') return false;
    return hash_equals(hash_hmac('sha256', $payload, $secret), trim($signature));
}
```

Delete `TideService::processWebhook()` and its three protected mutation handlers.

- [ ] **Step 4: Replace the controller with transport-only logic**

```php
public function handle(Request $request): Response
{
    $rawBody = $request->getContent();
    if (! $this->tide->verifyWebhookSignature($rawBody, $request->header('X-Tide-Signature'))) {
        Log::warning('Tide webhook signature verification failed');
        return response('Invalid signature', 401);
    }

    try {
        $payload = json_decode($rawBody, true, flags: JSON_THROW_ON_ERROR);
        if (! is_array($payload)) throw new JsonException('Webhook payload must be an object.');
        $this->processor->process(TidePaymentReceived::fromPayload($payload, $rawBody));
        return response('OK', 200);
    } catch (TideWebhookConflict $exception) {
        Log::warning('Tide webhook event ID conflict');
        return response('Event conflict', 409);
    } catch (ValidationException|JsonException $exception) {
        Log::notice('Tide webhook payload rejected', ['exception' => $exception::class]);
        return response('Invalid payload', 422);
    } catch (Throwable $exception) {
        Log::error('Tide webhook processing failed', ['exception' => $exception::class]);
        return response('Retry later', 503);
    }
}
```

Inject the two services with:

```php
public function __construct(
    private readonly TideService $tide,
    private readonly TideWebhookProcessor $processor,
) {}
```

Add exact imports for `TidePaymentReceived`, `TideWebhookConflict`, `Controller`, `TideService`, `TideWebhookProcessor`, `JsonException`, `Throwable`, `ValidationException`, `Request`, `Response`, and `Log`. Never log the raw body or signature.

- [ ] **Step 5: Verify and commit**

Run:

```powershell
php artisan migrate --pretend
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/Webhooks/TideWebhookIntegrityTest.php --no-coverage
```

Expected: valid migration SQL and a fully passing Tide test file.

```powershell
git add config/services.php phpunit.xml app/Services/TideService.php app/Http/Controllers/Webhooks/TideWebhookController.php tests/Feature/Webhooks/TideWebhookIntegrityTest.php
git commit -m "fix: enforce Tide webhook payment integrity"
```
