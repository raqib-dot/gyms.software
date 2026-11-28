<?php

namespace Tests\Unit;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessClientFactory;
use App\Services\GoCardlessWebhookService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Tests\TestCase;

class GoCardlessWebhookServiceTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        Cache::flush();

        parent::tearDown();
    }

    public function test_mandate_cancelled_marks_the_billing_profile_as_action_required(): void
    {
        if (!$this->assertWebhookServiceExists()) {
            return;
        }

        $membership = $this->createMembershipScenario();
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_CANCELLED_1',
            'provider_subscription_id' => 'SB_CANCELLED_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => now()->addMonth()->toDateString(),
        ]);

        $this->makeWebhookService()->handleEvents([
            [
                'id' => 'EV_MANDATE_CANCELLED_1',
                'resource_type' => 'mandates',
                'action' => 'cancelled',
                'links' => [
                    'mandate' => 'MD_CANCELLED_1',
                ],
                'details' => [
                    'description' => 'Mandate cancelled by bank',
                ],
            ],
        ]);

        $this->assertTrue((bool) $profile->fresh()->action_required);
        $this->assertSame('cancelled', $profile->fresh()->mandate_status);
        $this->assertSame('Mandate cancelled by bank', $profile->fresh()->action_reason);
        $this->assertNull($membership->fresh()->gocardless_mandate_id);
    }

    public function test_subscription_cancelled_keeps_the_membership_automatic_but_drops_the_subscription(): void
    {
        if (!$this->assertWebhookServiceExists()) {
            return;
        }

        $membership = $this->createMembershipScenario();
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_SUBSCRIPTION_1',
            'provider_subscription_id' => 'SB_SUBSCRIPTION_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => now()->addMonth()->toDateString(),
        ]);

        $membership->update([
            'auto_renew' => true,
            'gocardless_mandate_id' => 'MD_SUBSCRIPTION_1',
            'gocardless_subscription_id' => 'SB_SUBSCRIPTION_1',
        ]);

        $this->makeWebhookService()->handleEvents([
            [
                'id' => 'EV_SUBSCRIPTION_CANCELLED_1',
                'resource_type' => 'subscriptions',
                'action' => 'cancelled',
                'links' => [
                    'subscription' => 'SB_SUBSCRIPTION_1',
                ],
                'details' => [
                    'description' => 'Subscription cancelled',
                ],
            ],
        ]);

        $this->assertSame('cancelled', $profile->fresh()->subscription_status);
        $this->assertTrue((bool) $profile->fresh()->action_required);
        $this->assertNull($profile->fresh()->next_billing_date);
        // The mandate is still good, so the nightly job carries on charging
        // it directly; a contract must not turn into a pay-at-gym membership.
        $this->assertTrue((bool) $membership->fresh()->auto_renew);
        $this->assertSame('MD_SUBSCRIPTION_1', $membership->fresh()->gocardless_mandate_id);
        $this->assertNull($membership->fresh()->gocardless_subscription_id);
    }

    public function test_duplicate_events_are_ignored_idempotently(): void
    {
        if (!$this->assertWebhookServiceExists()) {
            return;
        }

        $membership = $this->createMembershipScenario();
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_DUPLICATE_1',
            'mandate_status' => 'active',
            'subscription_status' => null,
            'next_billing_date' => now()->addMonth()->toDateString(),
        ]);

        $payment = Payment::factory()->forMembership($membership)->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'PM_DUPLICATE_1',
            'provider_mandate_id' => 'MD_DUPLICATE_1',
            'status' => 'pending',
            'processed_at' => null,
        ]);

        $event = [
            'id' => 'EV_DUPLICATE_1',
            'resource_type' => 'payments',
            'action' => 'confirmed',
            'links' => [
                'payment' => 'PM_DUPLICATE_1',
                'mandate' => 'MD_DUPLICATE_1',
            ],
        ];

        Carbon::setTestNow('2026-03-11 09:00:00');
        $this->makeWebhookService()->handleEvents([$event]);
        $firstProcessedAt = $payment->fresh()->processed_at;

        Carbon::setTestNow('2026-03-11 12:00:00');
        $this->makeWebhookService()->handleEvents([$event]);

        $this->assertTrue($payment->fresh()->processed_at?->equalTo($firstProcessedAt));
        $this->assertTrue($profile->fresh()->last_successful_payment_at?->equalTo($firstProcessedAt));
    }

    public function test_subscription_generated_payment_webhook_creates_local_payment_record_when_missing(): void
    {
        if (!$this->assertWebhookServiceExists()) {
            return;
        }

        $membership = $this->createMembershipScenario();
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_AUTO_1',
            'provider_mandate_id' => 'MD_AUTO_1',
            'provider_subscription_id' => 'SB_AUTO_1',
            'mandate_status' => 'active',
            'subscription_status' => 'active',
            'next_billing_date' => now()->addMonth()->toDateString(),
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $membership->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_AUTO_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        Carbon::setTestNow('2026-03-11 09:30:00');

        $this->makeWebhookService(new FakeGoCardlessWebhookClientFactory)->handleEvents([
            [
                'id' => 'EV_SUBSCRIPTION_PAYMENT_1',
                'resource_type' => 'payments',
                'action' => 'confirmed',
                'links' => [
                    'payment' => 'PM_AUTO_1',
                    'mandate' => 'MD_AUTO_1',
                    'subscription' => 'SB_AUTO_1',
                ],
                'details' => [
                    'description' => 'Payment confirmed',
                ],
            ],
        ]);

        $payment = Payment::query()
            ->where('payment_provider', 'gocardless')
            ->where('provider_payment_id', 'PM_AUTO_1')
            ->first();

        $this->assertNotNull($payment);
        $this->assertSame($membership->gym_id, $payment?->gym_id);
        $this->assertSame($membership->user_id, $payment?->user_id);
        $this->assertSame($membership->id, $payment?->membership_id);
        $this->assertSame('succeeded', $payment?->status);
        $this->assertSame('49.99', number_format((float) $payment?->amount, 2, '.', ''));
        $this->assertSame('active', $profile->fresh()?->subscription_status);
        $this->assertSame('2026-04-25', $profile->fresh()?->next_billing_date?->toDateString());
    }

    public function test_instalment_collections_leave_the_membership_due_date_alone(): void
    {
        Carbon::setTestNow('2026-11-01 09:00:00');

        $membership = $this->createMembershipScenario();
        $membership->forceFill(['next_billing_date' => '2026-11-10'])->save();
        $this->createInstalmentProfile($membership);

        $factory = new FakeGoCardlessInstalmentClientFactory;
        $factory->chargeDates = [
            'PM_INST_1' => '2026-11-01',
            'PM_INST_2' => '2026-12-01',
            'PM_INST_3' => '2027-01-01',
        ];

        $links = ['mandate' => 'MD_INST_1', 'instalment_schedule' => 'IS_INST_1'];
        $this->makeWebhookService($factory)->handleEvents([
            ['id' => 'EV_INST_C1', 'resource_type' => 'payments', 'action' => 'created', 'links' => ['payment' => 'PM_INST_1'] + $links],
            ['id' => 'EV_INST_C2', 'resource_type' => 'payments', 'action' => 'created', 'links' => ['payment' => 'PM_INST_2'] + $links],
            ['id' => 'EV_INST_C3', 'resource_type' => 'payments', 'action' => 'created', 'links' => ['payment' => 'PM_INST_3'] + $links],
            ['id' => 'EV_INST_OK1', 'resource_type' => 'payments', 'action' => 'confirmed', 'links' => ['payment' => 'PM_INST_1'] + $links],
        ]);

        // The membership fee is still due on its own date.
        $this->assertSame('2026-11-10', $membership->fresh()->next_billing_date?->toDateString());

        $rows = Payment::query()->where('payment_provider', 'gocardless')->orderBy('id')->get();
        $this->assertCount(3, $rows);

        foreach ($rows as $row) {
            $this->assertNull($row->membership_id);
            $this->assertFalse((bool) $row->is_recurring);
            $this->assertNull($row->billing_period_start);
            $this->assertNull($row->billing_period_end);
            $this->assertSame('100.00', number_format((float) $row->amount, 2, '.', ''));
            $this->assertSame('IS_INST_1', data_get($row->metadata, 'provider_instalment_schedule_id'));
            $this->assertNull(data_get($row->metadata, 'provider_subscription_id'));
        }

        $this->assertSame('succeeded', $rows[0]->status);
        $this->assertSame('pending', $rows[1]->status);
    }

    public function test_an_instalment_found_from_the_fetched_payment_does_not_withdraw_a_renewal_on_its_way(): void
    {
        Carbon::setTestNow('2026-11-03 09:00:00');

        $membership = $this->createMembershipScenario();
        $membership->forceFill(['next_billing_date' => '2026-12-01'])->save();
        $this->createInstalmentProfile($membership);

        // Not a GoCardless payment id, so nothing is sent to GoCardless.
        $renewal = Payment::factory()->forMembership($membership)->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'RENEWAL_OPEN_1',
            'provider_mandate_id' => 'MD_INST_1',
            'status' => 'pending',
            'processed_at' => null,
            'is_recurring' => true,
            'billing_period_start' => '2026-11-01',
            'billing_period_end' => '2026-11-30',
        ]);

        $factory = new FakeGoCardlessInstalmentClientFactory;
        $factory->chargeDates = ['PM_INST_9' => '2026-11-03'];

        // The event names only the mandate; the payment itself says it
        // belongs to an instalment plan.
        $this->makeWebhookService($factory)->handleEvents([
            ['id' => 'EV_INST_OK9', 'resource_type' => 'payments', 'action' => 'confirmed', 'links' => ['payment' => 'PM_INST_9', 'mandate' => 'MD_INST_1']],
        ]);

        $this->assertSame('pending', $renewal->fresh()->status);
        $this->assertSame('2026-12-01', $membership->fresh()->next_billing_date?->toDateString());

        $instalment = Payment::query()->where('provider_payment_id', 'PM_INST_9')->first();
        $this->assertNotNull($instalment);
        $this->assertNull($instalment->membership_id);
        $this->assertSame('succeeded', $instalment->status);
        $this->assertSame('IS_INST_1', data_get($instalment->metadata, 'provider_instalment_schedule_id'));
    }

    public function test_a_failed_instalment_does_not_mark_the_membership_unpaid(): void
    {
        Mail::fake();
        Notification::fake();
        Carbon::setTestNow('2026-11-04 09:00:00');

        $membership = $this->createMembershipScenario();
        $membership->forceFill(['next_billing_date' => '2026-11-10'])->save();
        $profile = $this->createInstalmentProfile($membership);

        $factory = new FakeGoCardlessInstalmentClientFactory;
        $factory->chargeDates = ['PM_INST_F1' => '2026-11-01', 'PM_INST_F2' => '2026-12-01'];

        $links = ['mandate' => 'MD_INST_1', 'instalment_schedule' => 'IS_INST_1'];
        $this->makeWebhookService($factory)->handleEvents([
            [
                'id' => 'EV_INST_FAIL1',
                'resource_type' => 'payments',
                'action' => 'failed',
                'links' => ['payment' => 'PM_INST_F1'] + $links,
                'details' => ['cause' => 'insufficient_funds', 'description' => 'Insufficient funds'],
            ],
            ['id' => 'EV_INST_FC2', 'resource_type' => 'payments', 'action' => 'created', 'links' => ['payment' => 'PM_INST_F2'] + $links],
            [
                'id' => 'EV_INST_CANCEL2',
                'resource_type' => 'payments',
                'action' => 'cancelled',
                'links' => ['payment' => 'PM_INST_F2'] + $links,
                'details' => ['origin' => 'bank', 'cause' => 'mandate_cancelled', 'description' => 'The mandate was cancelled at the bank'],
            ],
        ]);

        $fresh = $membership->fresh();
        $this->assertSame('ok', $fresh->billing_state);
        $this->assertNull($fresh->past_due_since);
        $this->assertSame('2026-11-10', $fresh->next_billing_date?->toDateString());

        $this->assertSame('failed', Payment::query()->where('provider_payment_id', 'PM_INST_F1')->value('status'));
        $this->assertSame('cancelled', Payment::query()->where('provider_payment_id', 'PM_INST_F2')->value('status'));
        $this->assertSame(0, Payment::query()->where('membership_id', $membership->id)->count());

        // The Direct Debit itself did fail, and staff still see that.
        $this->assertTrue((bool) $profile->fresh()->action_required);
    }

    private function createInstalmentProfile(Membership $membership): MemberBillingProfile
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $membership->gym_id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_INST_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        return MemberBillingProfile::query()->create([
            'gym_id' => $membership->gym_id,
            'user_id' => $membership->user_id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_INST_1',
            'provider_mandate_id' => 'MD_INST_1',
            'mandate_status' => 'active',
            'metadata' => [
                'instalment_schedules' => ['IS_INST_1' => ['id' => 'IS_INST_1', 'status' => 'active']],
            ],
        ]);
    }

    private function assertWebhookServiceExists(): bool
    {
        $class = GoCardlessWebhookService::class;
        $classExists = class_exists($class);

        $this->assertTrue($classExists, sprintf('Expected webhook service [%s] to exist.', $class));

        return $classExists;
    }

    private function createMembershipScenario(): Membership
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
        ]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 49.99,
            'billing_period' => 'monthly',
            'auto_renew' => true,
        ]);

        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
            'auto_renew' => true,
        ]);
    }

    private function makeWebhookService(?GoCardlessClientFactory $factory = null): GoCardlessWebhookService
    {
        return new GoCardlessWebhookService($factory);
    }
}

class FakeGoCardlessWebhookClientFactory extends GoCardlessClientFactory
{
    public function makeForConnection(GymPaymentConnection $connection): object
    {
        return new class {
            public function payments(): object
            {
                return new class {
                    public function get(string $paymentId): object
                    {
                        return (object) [
                            'id' => $paymentId,
                            'amount' => 4999,
                            'currency' => 'GBP',
                            'status' => 'confirmed',
                            'charge_date' => '2026-03-11',
                            'links' => (object) [
                                'mandate' => 'MD_AUTO_1',
                                'subscription' => 'SB_AUTO_1',
                            ],
                        ];
                    }
                };
            }

            public function subscriptions(): object
            {
                return new class {
                    public function get(string $subscriptionId): object
                    {
                        return (object) [
                            'id' => $subscriptionId,
                            'status' => 'active',
                            'next_payment_date' => '2026-04-25',
                        ];
                    }
                };
            }
        };
    }
}

class FakeGoCardlessInstalmentClientFactory extends GoCardlessClientFactory
{
    /** @var array<string, string> charge date by payment id */
    public array $chargeDates = [];

    public function makeForConnection(GymPaymentConnection $connection): object
    {
        return new class($this->chargeDates) {
            public function __construct(private array $chargeDates) {}

            public function payments(): object
            {
                return new class($this->chargeDates) {
                    public function __construct(private array $chargeDates) {}

                    public function get(string $paymentId): object
                    {
                        return (object) [
                            'id' => $paymentId,
                            'amount' => 10000,
                            'currency' => 'GBP',
                            'status' => 'pending_submission',
                            'charge_date' => $this->chargeDates[$paymentId] ?? '2026-11-01',
                            'links' => (object) [
                                'mandate' => 'MD_INST_1',
                                'instalment_schedule' => 'IS_INST_1',
                            ],
                        ];
                    }
                };
            }
        };
    }
}
