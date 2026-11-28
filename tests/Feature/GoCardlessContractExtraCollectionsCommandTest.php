<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\GoCardlessClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * GoCardless subscriptions set up before the billing day fix still take a
 * 13th payment from members who joined on the 29th to 31st. Staff need the
 * list to decide what to do with each one.
 */
class GoCardlessContractExtraCollectionsCommandTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, array<int, string>> subscription id => upcoming charge dates */
    private array $upcoming = [];

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
        ]);

        $test = $this;
        $this->app->instance(GoCardlessClientFactory::class, new class($test) extends GoCardlessClientFactory {
            public function __construct(private GoCardlessContractExtraCollectionsCommandTest $test) {}

            public function makeForConnection(GymPaymentConnection $connection): object
            {
                $test = $this->test;

                return new class($test) {
                    public function __construct(private GoCardlessContractExtraCollectionsCommandTest $test) {}

                    public function subscriptions(): object
                    {
                        $test = $this->test;

                        return new class($test) {
                            public function __construct(private GoCardlessContractExtraCollectionsCommandTest $test) {}

                            public function get(string $id): object
                            {
                                return (object) [
                                    'id' => $id,
                                    'status' => 'active',
                                    'upcoming_payments' => array_map(
                                        static fn (string $date): object => (object) ['charge_date' => $date, 'amount' => 3999],
                                        $this->test->upcomingFor($id),
                                    ),
                                ];
                            }
                        };
                    }
                };
            }
        });
    }

    /** @return array<int, string> */
    public function upcomingFor(string $subscriptionId): array
    {
        return $this->upcoming[$subscriptionId] ?? [];
    }

    #[Test]
    public function it_lists_a_13th_collection_still_to_come_and_one_already_on_its_way(): void
    {
        $this->travelTo(Carbon::parse('2027-01-10 09:00:00'));
        $gym = Gym::factory()->create(['currency' => 'GBP', 'is_active' => true]);
        $this->connectGoCardless($gym);

        // Old subscription: twelve collections from 28 Feb, the last on 28 Jan.
        $old = $this->contractMember($gym, startDate: '2026-01-31', subscriptionId: 'SB_OLD');
        $this->upcoming['SB_OLD'] = ['2027-01-28'];

        // Set up after the fix: its last collection is 28 Dec.
        $new = $this->contractMember($gym, startDate: '2026-01-30', subscriptionId: 'SB_NEW');
        $this->upcoming['SB_NEW'] = [];

        // Its webhook already wrote the 13th payment down.
        $recorded = $this->contractMember($gym, startDate: '2026-01-29', subscriptionId: 'SB_RECORDED');
        $this->upcoming['SB_RECORDED'] = ['2027-01-28'];
        Payment::query()->create([
            'gym_id' => $gym->id,
            'membership_id' => $recorded->id,
            'user_id' => $recorded->user_id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => 'PM_THIRTEENTH',
            'amount' => 39.99,
            'currency' => 'GBP',
            'status' => 'pending',
            'scheduled_date' => '2027-01-28',
            'is_recurring' => true,
            'billing_period_start' => '2027-01-28 00:00:00',
            'billing_period_end' => '2027-02-27 23:59:59',
            'metadata' => ['source' => 'gocardless_webhook', 'provider_subscription_id' => 'SB_RECORDED'],
        ]);

        // Joined mid-month: never collected past the end.
        $midMonth = $this->contractMember($gym, startDate: '2026-01-15', subscriptionId: 'SB_MID');
        $this->upcoming['SB_MID'] = ['2027-01-15'];

        $this->artisan('gocardless:contract-extra-collections')
            ->expectsOutputToContain('2 Direct Debit payment(s) are for a month after the contract ends.')
            ->expectsOutputToContain('SB_OLD')
            ->expectsOutputToContain('SB_RECORDED')
            ->doesntExpectOutputToContain('SB_NEW')
            ->doesntExpectOutputToContain('SB_MID')
            ->assertSuccessful();

        $this->assertSame(1, Payment::query()->count(), 'Read-only: nothing is written.');
        $this->assertNotNull($old->fresh()->next_billing_date);
        $this->assertNotNull($new->fresh()->next_billing_date);
        $this->assertNotNull($midMonth->fresh()->next_billing_date);
    }

    #[Test]
    public function it_says_so_when_there_is_nothing_to_list(): void
    {
        $this->travelTo(Carbon::parse('2027-01-10 09:00:00'));
        $gym = Gym::factory()->create(['currency' => 'GBP', 'is_active' => true]);
        $this->connectGoCardless($gym);
        $this->contractMember($gym, startDate: '2026-01-31', subscriptionId: 'SB_NEW');
        $this->upcoming['SB_NEW'] = [];

        $this->artisan('gocardless:contract-extra-collections')
            ->expectsOutputToContain('No Direct Debit payments are due after a contract ends.')
            ->assertSuccessful();
    }

    private function contractMember(Gym $gym, string $startDate, string $subscriptionId): Membership
    {
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => '12 month contract',
            'price' => 39.99,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => 'end',
            'auto_renew' => true,
        ]);

        $start = Carbon::parse($startDate);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'payment_method' => 'direct_debit',
            'price_paid' => 39.99,
            'start_date' => $startDate,
            // The Direct Debit sign-up never saved one: the start day counts.
            'billing_day' => null,
            'next_billing_date' => '2027-01-28',
            'contract_ends_at' => $start->copy()->addMonthsNoOverflow(12)->toDateString(),
            'gocardless_subscription_id' => $subscriptionId,
            'end_date' => null,
        ]);

        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_customer_id' => 'CU_'.$subscriptionId,
            'provider_mandate_id' => 'MD_'.$subscriptionId,
            'provider_subscription_id' => $subscriptionId,
            'mandate_status' => 'active',
            'subscription_status' => 'active',
        ]);

        return $membership;
    }

    private function connectGoCardless(Gym $gym): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_EXTRA_1',
            'metadata' => ['creditor_verification_status' => 'successful'],
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }
}
