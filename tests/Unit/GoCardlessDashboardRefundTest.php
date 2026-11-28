<?php

namespace Tests\Unit;

use App\Events\PaymentSucceeded;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\GoCardlessClientFactory;
use App\Services\GoCardlessProfileSyncService;
use App\Services\GoCardlessService;
use App\Services\GoCardlessWebhookService;
use App\Services\PaymentService;
use App\Services\TenantContext;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Mockery;
use Tests\TestCase;

/**
 * A refund a gym makes from its GoCardless dashboard is booked like one made
 * in the app: the payment shows it and a negative ledger row is written.
 */
class GoCardlessDashboardRefundTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // GoCardless dates are UTC; write and read them back in UTC.
        TenantContext::applyGymTimezone('UTC');
    }

    protected function tearDown(): void
    {
        Cache::flush();

        parent::tearDown();
    }

    public function test_a_refund_made_in_the_gocardless_dashboard_is_booked_once(): void
    {
        $payment = $this->collectedPayment();
        $service = $this->service(new DashboardRefundClientFactory(2000, 'PM_DASH_1'));

        $service->handleEvents([$this->refundEvent('EV_DASH_1', 'RF_DASH_1', 'created')]);

        $payment->refresh();
        $this->assertSame(20.0, (float) $payment->refund_amount);
        $this->assertSame('succeeded', $payment->status);
        $this->assertContains('RF_DASH_1', (array) data_get($payment->metadata, 'provider_refund_ids'));
        $this->assertSame(1, $this->refundRows($payment)->count());
        $this->assertSame(-20.0, (float) $this->refundRows($payment)->first()->amount);

        // Later events for the same refund book nothing more.
        $service->handleEvents([
            $this->refundEvent('EV_DASH_2', 'RF_DASH_1', 'paid'),
            $this->refundEvent('EV_DASH_3', 'RF_DASH_1', 'refund_settled'),
        ]);

        $this->assertSame(20.0, (float) $payment->fresh()->refund_amount);
        $this->assertSame(1, $this->refundRows($payment)->count());

        // If the money comes back, the booked refund is undone as before.
        $service->handleEvents([$this->refundEvent('EV_DASH_4', 'RF_DASH_1', 'failed')]);

        $this->assertSame(0.0, (float) $payment->fresh()->refund_amount);
        $this->assertSame('failed', $this->refundRows($payment)->first()->status);
    }

    public function test_a_full_refund_marks_the_payment_refunded_and_never_books_more_than_was_paid(): void
    {
        $payment = $this->collectedPayment();
        $service = $this->service(new DashboardRefundClientFactory(9999, 'PM_DASH_1'));
        Log::spy();

        $service->handleEvents([$this->refundEvent('EV_FULL_1', 'RF_FULL_1', 'created')]);

        $payment->refresh();
        $this->assertSame('refunded', $payment->status);
        $this->assertSame(49.99, (float) $payment->refund_amount);
        $this->assertSame(-49.99, (float) $this->refundRows($payment)->first()->amount);

        // The app and GoCardless disagree by 50.00. That must be visible.
        Log::shouldHaveReceived('warning')
            ->withArgs(fn (string $message, array $context = []): bool => str_contains($message, 'more than the payment has left')
                && (float) ($context['provider_amount'] ?? 0) === 99.99
                && (float) ($context['left_on_payment'] ?? 0) === 49.99)
            ->once();
    }

    public function test_a_full_refund_before_payout_stays_refunded_when_gocardless_pays_the_payment_out(): void
    {
        // GoCardless lets a gym refund a confirmed payment before it is paid
        // out, and paid_out still follows. It set the payment back to
        // succeeded and told the owner again that it was paid.
        Event::fake([PaymentSucceeded::class]);
        $payment = $this->collectedPayment();
        $payment->forceFill(['is_recurring' => true])->save();
        $service = $this->service(new DashboardRefundClientFactory(4999, 'PM_DASH_1'));

        $service->handleEvents([
            $this->refundEvent('EV_PAYOUT_1', 'RF_PAYOUT_1', 'created'),
            $this->paymentEvent('EV_PAYOUT_2', 'paid_out'),
            // An earlier step arriving late does not undo the refund either.
            $this->paymentEvent('EV_PAYOUT_3', 'submitted'),
        ]);

        $payment->refresh();
        $this->assertSame('refunded', $payment->status);
        $this->assertSame(49.99, (float) $payment->refund_amount);
        $this->assertSame(1, $this->refundRows($payment)->count());
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    public function test_a_full_refund_made_in_the_app_before_payout_stays_refunded_when_gocardless_pays_the_payment_out(): void
    {
        Event::fake([PaymentSucceeded::class]);
        $payment = $this->collectedPayment();
        $payment->forceFill(['is_recurring' => true])->save();
        $this->useAppRefunds('RF_APP_FULL');

        app(PaymentService::class)->refundPaymentRecord($payment, 49.99, 'Member left');
        $this->assertSame('refunded', $payment->fresh()->status);

        $this->service(new DashboardRefundClientFactory(4999, 'PM_DASH_1'))->handleEvents([
            $this->refundEvent('EV_APP_FULL_1', 'RF_APP_FULL', 'created'),
            $this->paymentEvent('EV_APP_FULL_2', 'paid_out'),
        ]);

        $payment->refresh();
        $this->assertSame('refunded', $payment->status);
        $this->assertSame(49.99, (float) $payment->refund_amount);
        $this->assertSame(1, $this->refundRows($payment)->count());
        Event::assertNotDispatched(PaymentSucceeded::class);
    }

    public function test_the_repair_marks_payments_refunded_in_full_but_left_succeeded_as_refunded(): void
    {
        // The gym's own database runs its own copy of the repair.
        foreach ([
            'database/migrations/2026_09_27_190500_mark_gocardless_payments_refunded_in_full_as_refunded.php',
            'database/migrations/tenant/2026_09_27_190500_mark_gocardless_payments_refunded_in_full_as_refunded.php',
        ] as $path) {
            $wrong = $this->collectedPayment();
            $wrong->forceFill([
                'refund_amount' => 49.99,
                'metadata' => [
                    'provider_refund_ids' => ['RF_WRONG_1'],
                    'provider_refund_statuses' => ['RF_WRONG_1' => 'paid'],
                    'refund_events' => [['amount' => 49.99, 'provider_refund_id' => 'RF_WRONG_1', 'provider_status' => 'paid']],
                ],
            ])->save();
            $partial = $this->collectedPayment();
            $partial->forceFill([
                'refund_amount' => 20.00,
                'metadata' => ['provider_refund_ids' => ['RF_PART_1']],
            ])->save();
            // A bounced refund whose amount could not be read took nothing
            // off: the money came back, so the payment is not refunded.
            $bounced = $this->collectedPayment();
            $bounced->forceFill([
                'refund_amount' => 49.99,
                'metadata' => [
                    'provider_refund_ids' => ['RF_BOUNCE_1'],
                    'provider_refund_statuses' => ['RF_BOUNCE_1' => 'failed'],
                ],
            ])->save();
            // Every refund the app books notes itself on the payment.
            $unnoted = $this->collectedPayment();
            $unnoted->forceFill(['refund_amount' => 49.99, 'metadata' => []])->save();

            $repair = require base_path($path);
            $repair->up();
            $repair->up();

            $this->assertSame('refunded', $wrong->fresh()->status, $path);
            $this->assertSame(49.99, (float) $wrong->fresh()->refund_amount, $path);
            $this->assertSame('succeeded', $partial->fresh()->status, $path);
            $this->assertSame('succeeded', $bounced->fresh()->status, $path);
            $this->assertSame('succeeded', $unnoted->fresh()->status, $path);
        }
    }

    public function test_a_refund_whose_amount_cannot_be_read_is_not_booked_and_its_failure_undoes_nothing(): void
    {
        $payment = $this->collectedPayment();
        $payment->forceFill([
            'refund_amount' => 10.00,
            'metadata' => [
                'provider_refund_ids' => ['RF_APP_1'],
                'refund_events' => [['amount' => 10.00, 'provider_refund_id' => 'RF_APP_1']],
            ],
        ])->save();
        $service = $this->service(null);

        $service->handleEvents([
            $this->refundEvent('EV_UNKNOWN_1', 'RF_UNKNOWN_1', 'created'),
            $this->refundEvent('EV_UNKNOWN_2', 'RF_UNKNOWN_1', 'failed'),
        ]);

        // The refund made in the app is still there.
        $this->assertSame(10.0, (float) $payment->fresh()->refund_amount);
        $this->assertSame(0, $this->refundRows($payment)->count());
    }

    public function test_the_repair_command_books_dashboard_refunds_that_were_only_noted(): void
    {
        $payment = $this->collectedPayment();
        $payment->forceFill([
            'metadata' => ['provider_refund_statuses' => ['RF_OLD_1' => 'paid']],
        ])->save();
        $this->app->instance(GoCardlessClientFactory::class, new DashboardRefundClientFactory(1500, 'PM_DASH_1'));

        // The dry run shows what would be booked, and books nothing.
        $this->artisan('payments:book-gocardless-refunds', ['--dry-run' => true])
            ->expectsOutputToContain('refund RF_OLD_1, £15.00 on 2026-09-20, would be booked')
            ->expectsOutputToContain('past report periods can change')
            ->assertSuccessful();
        $this->assertSame(0.0, (float) $payment->fresh()->refund_amount);

        $this->artisan('payments:book-gocardless-refunds')->assertSuccessful();
        $this->assertSame(15.0, (float) $payment->fresh()->refund_amount);

        // Running it again books nothing twice.
        $this->artisan('payments:book-gocardless-refunds')->assertSuccessful();
        $this->assertSame(15.0, (float) $payment->fresh()->refund_amount);
        $this->assertSame(1, $this->refundRows($payment)->count());
    }

    public function test_the_refund_is_dated_when_gocardless_made_it(): void
    {
        $payment = $this->collectedPayment();
        $service = $this->service(new DashboardRefundClientFactory(2000, 'PM_DASH_1'));

        $service->handleEvents([$this->refundEvent('EV_DATE_1', 'RF_DATE_1', 'paid')]);

        // The payment and its ledger row carry the same day.
        $made = Carbon::parse('2026-09-20T10:00:00Z')->getTimestamp();
        $this->assertSame($made, $payment->fresh()->refunded_at?->getTimestamp());
        $this->assertSame($made, $this->refundRows($payment)->first()->refunded_at?->getTimestamp());
    }

    public function test_a_refund_made_in_the_app_is_not_booked_again_by_its_webhook(): void
    {
        $payment = $this->collectedPayment();
        $this->useAppRefunds('RF_APP_1');

        app(PaymentService::class)->refundPaymentRecord($payment, 20.00, 'Member moved away');
        $this->assertSame(20.0, (float) $payment->fresh()->refund_amount);

        $service = $this->service(new DashboardRefundClientFactory(2000, 'PM_DASH_1'));
        $service->handleEvents([
            $this->refundEvent('EV_APP_1', 'RF_APP_1', 'created'),
            $this->refundEvent('EV_APP_2', 'RF_APP_1', 'paid'),
        ]);

        $payment->refresh();
        $this->assertSame(20.0, (float) $payment->refund_amount);
        $this->assertSame(1, $this->refundRows($payment)->count());
        $this->assertSame('paid', data_get($payment->metadata, 'provider_refund_statuses.RF_APP_1'));
    }

    public function test_a_refund_of_a_till_sale_keeps_the_provider_refund_id_so_its_webhook_books_nothing_more(): void
    {
        $payment = $this->collectedPayment();
        $sale = Transaction::factory()->create([
            'gym_id' => $payment->gym_id,
            'user_id' => $payment->user_id,
            'subtotal' => 49.99,
            'total_amount' => 49.99,
            'currency' => 'GBP',
        ]);
        $payment->forceFill(['transaction_id' => $sale->id])->save();
        $this->useAppRefunds('RF_TXN_1');

        app(PaymentService::class)->processRefund($sale->id, 20.00, 'Wrong item');

        $this->assertContains('RF_TXN_1', (array) data_get($payment->fresh()->metadata, 'provider_refund_ids'));

        $this->service(new DashboardRefundClientFactory(2000, 'PM_DASH_1'))->handleEvents([
            $this->refundEvent('EV_TXN_1', 'RF_TXN_1', 'created'),
            $this->refundEvent('EV_TXN_2', 'RF_TXN_1', 'paid'),
        ]);

        $this->assertSame(20.0, (float) $payment->fresh()->refund_amount);
        $this->assertSame(0, $this->refundRows($payment)->count());
    }

    public function test_a_refund_saved_in_the_app_while_a_webhook_is_handled_keeps_its_id(): void
    {
        // The webhook reads the payment, then an in-app refund on the same
        // payment saves its refund id, then the webhook saves the status.
        // Saving the copy read first wiped that id, and GoCardless's next
        // event for it then booked the same refund a second time.
        $payment = $this->collectedPayment();
        $payment->forceFill([
            'refund_amount' => 10.00,
            'metadata' => [
                'provider_refund_ids' => ['RF_APP_1'],
                'refund_events' => [['amount' => 10.00, 'provider_refund_id' => 'RF_APP_1']],
            ],
        ])->save();

        $armed = true;
        DB::listen(function (QueryExecuted $query) use (&$armed, $payment): void {
            if (! $armed || ! str_starts_with(strtolower(ltrim($query->sql)), 'select') || ! str_contains($query->sql, 'provider_refund_ids')) {
                return;
            }

            $armed = false;
            $metadata = json_decode((string) DB::table('payments')->where('id', $payment->id)->value('metadata'), true);
            $metadata['provider_refund_ids'][] = 'RF_APP_2';
            DB::table('payments')->where('id', $payment->id)->update(['metadata' => json_encode($metadata)]);
        });

        $this->service(null)->handleEvents([$this->refundEvent('EV_RACE_1', 'RF_APP_1', 'paid')]);

        $this->assertFalse($armed);
        $metadata = $payment->fresh()->metadata;
        $this->assertSame(['RF_APP_1', 'RF_APP_2'], $metadata['provider_refund_ids']);
        $this->assertSame('paid', data_get($metadata, 'provider_refund_statuses.RF_APP_1'));
    }

    public function test_the_repair_command_lists_the_refunds_it_did_not_book(): void
    {
        $payment = $this->collectedPayment();
        $payment->forceFill([
            'metadata' => ['provider_refund_statuses' => ['RF_ELSEWHERE_1' => 'paid']],
        ])->save();
        // GoCardless says this refund belongs to another payment.
        $this->app->instance(GoCardlessClientFactory::class, new DashboardRefundClientFactory(1500, 'PM_SOMEONE_ELSE'));

        $this->artisan('payments:book-gocardless-refunds')
            ->expectsOutputToContain('refund RF_ELSEWHERE_1 not booked, GoCardless says it belongs to a different payment')
            ->expectsOutputToContain('0 refund(s) booked.')
            ->expectsOutputToContain('1 refund(s) not booked.')
            ->assertSuccessful();

        $this->assertSame(0.0, (float) $payment->fresh()->refund_amount);
    }

    public function test_a_dry_run_takes_each_refund_off_what_is_left_in_turn(): void
    {
        // Two refunds of 30.00 on a 49.99 payment: the second can only book
        // the 19.99 left, as the real run would.
        $payment = $this->collectedPayment();
        $payment->forceFill([
            'metadata' => ['provider_refund_statuses' => ['RF_TWO_1' => 'paid', 'RF_TWO_2' => 'paid']],
        ])->save();
        $this->app->instance(GoCardlessClientFactory::class, new DashboardRefundClientFactory(3000, 'PM_DASH_1'));

        $this->artisan('payments:book-gocardless-refunds', ['--dry-run' => true])
            ->expectsOutputToContain('refund RF_TWO_1, £30.00 on 2026-09-20, would be booked')
            ->expectsOutputToContain('refund RF_TWO_2, £19.99 on 2026-09-20, would be booked')
            ->assertSuccessful();

        $this->artisan('payments:book-gocardless-refunds')->assertSuccessful();
        $this->assertSame(49.99, (float) $payment->fresh()->refund_amount);
        $this->assertSame([-30.0, -19.99], $this->refundRows($payment)->pluck('amount')->map(fn ($amount): float => (float) $amount)->all());
    }

    /**
     * Refunds made in the app go to GoCardless and come back with this id.
     */
    private function useAppRefunds(string $refundId): void
    {
        $goCardless = Mockery::mock(GoCardlessService::class);
        $goCardless->shouldReceive('refundGymPayment')->andReturn(['success' => true, 'refund_id' => $refundId]);
        $this->app->instance(PaymentService::class, new PaymentService($goCardless));
    }

    private function collectedPayment(): Payment
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 49.99,
            'billing_period' => 'monthly',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_organisation_id' => 'OR_DASH_1',
            'provider_creditor_id' => 'CR_DASH_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        return Payment::factory()->forMembership($membership)->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'PM_DASH_1',
            'amount' => 49.99,
            'currency' => 'GBP',
            'status' => 'succeeded',
            'processed_at' => now()->subDays(3),
            'refund_amount' => 0,
            'metadata' => [],
        ]);
    }

    private function refundRows(Payment $payment)
    {
        return Payment::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $payment->gym_id)
            ->where('amount', '<', 0)
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function refundEvent(string $id, string $refundId, string $action): array
    {
        return [
            'id' => $id,
            'resource_type' => 'refunds',
            'action' => $action,
            'created_at' => '2026-09-20T10:00:00.000Z',
            'links' => ['refund' => $refundId, 'payment' => 'PM_DASH_1'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function paymentEvent(string $id, string $action): array
    {
        return [
            'id' => $id,
            'resource_type' => 'payments',
            'action' => $action,
            'created_at' => '2026-09-21T10:00:00.000Z',
            'links' => ['payment' => 'PM_DASH_1'],
        ];
    }

    private function service(?GoCardlessClientFactory $factory): GoCardlessWebhookService
    {
        return new GoCardlessWebhookService($factory, new class(new GoCardlessClientFactory) extends GoCardlessProfileSyncService {
            public function syncProfile(MemberBillingProfile $profile): void
            {
                // No provider round-trip in these tests.
            }
        });
    }
}

class DashboardRefundClientFactory extends GoCardlessClientFactory
{
    public function __construct(
        private readonly int $amountMinor,
        private readonly string $paymentId,
    ) {}

    public function makeForConnection(GymPaymentConnection $connection): object
    {
        return new class($this->amountMinor, $this->paymentId) {
            public function __construct(
                private readonly int $amountMinor,
                private readonly string $paymentId,
            ) {}

            public function refunds(): object
            {
                return new class($this->amountMinor, $this->paymentId) {
                    public function __construct(
                        private readonly int $amountMinor,
                        private readonly string $paymentId,
                    ) {}

                    public function get(string $id): object
                    {
                        return (object) [
                            'id' => $id,
                            'amount' => $this->amountMinor,
                            'currency' => 'GBP',
                            'created_at' => '2026-09-20T10:00:00.000Z',
                            'links' => (object) ['payment' => $this->paymentId],
                        ];
                    }
                };
            }
        };
    }
}
