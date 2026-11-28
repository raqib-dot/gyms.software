<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\StripeConnectedAccountService;
use App\Services\StripeMemberBillingService;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\Test;
use Tests\Support\FakeStripeHttpClient;
use Tests\TestCase;

/**
 * Yen and won went to Stripe a hundred times too high until that was fixed,
 * and what was made before the fix is still wrong at Stripe. Support needs a
 * list to put right with each owner, and the list must change nothing.
 */
class ReportStripeMemberBillingCommandTest extends TestCase
{
    use RefreshDatabase;

    private FakeStripeHttpClient $stripe;

    protected function setUp(): void
    {
        parent::setUp();

        $this->stripe = FakeStripeHttpClient::install();
        GymPaymentConnection::flushStorageReadyMemo();
        MemberBillingProfile::flushStorageReadyMemo();
        config()->set('services.stripe.secret', 'sk_test_platform');
    }

    protected function tearDown(): void
    {
        FakeStripeHttpClient::uninstall();

        parent::tearDown();
    }

    #[Test]
    public function it_lists_yen_billing_that_stripe_charges_too_much_for_and_changes_nothing(): void
    {
        [$gym, $member, $membership, $plan] = $this->yenMember();

        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_yen',
            'provider_subscription_id' => 'sub_yen_old',
            'subscription_status' => 'active',
        ]);

        $overcharged = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'pi_yen_over',
            'amount' => 5000,
            'currency' => 'JPY',
            'status' => 'succeeded',
        ]);
        $fine = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'payment_method' => 'card',
            'payment_provider' => 'stripe',
            'provider_payment_id' => 'cs_yen_recorded',
            'amount' => 5000,
            'currency' => 'JPY',
            'status' => 'succeeded',
        ]);

        $this->stripe->stub('GET', '/v1/subscriptions/sub_yen_old', [
            'id' => 'sub_yen_old',
            'object' => 'subscription',
            'status' => 'active',
            'metadata' => ['membership_plan_id' => (string) $plan->id],
            'items' => [
                'object' => 'list',
                'data' => [[
                    'id' => 'si_yen',
                    'object' => 'subscription_item',
                    'quantity' => 1,
                    'price' => [
                        'id' => 'price_yen',
                        'object' => 'price',
                        'currency' => 'jpy',
                        'unit_amount' => 500000,
                        'recurring' => ['interval' => 'month', 'interval_count' => 1],
                    ],
                ]],
            ],
        ]);
        $this->stripe->stub('GET', '/v1/payment_intents/pi_yen_over', [
            'id' => 'pi_yen_over',
            'object' => 'payment_intent',
            'amount' => 500000,
            'amount_received' => 500000,
            'currency' => 'jpy',
        ]);
        $this->stripe->stub('GET', '/v1/checkout/sessions/cs_yen_recorded', [
            'id' => 'cs_yen_recorded',
            'object' => 'checkout.session',
            'amount_total' => 5000,
            'currency' => 'jpy',
        ]);
        $this->stripe->stub('GET', '/v1/checkout/sessions', [
            'object' => 'list',
            'url' => '/v1/checkout/sessions',
            'has_more' => false,
            'data' => [
                [
                    'id' => 'cs_yen_turned_away',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'status' => 'complete',
                    'currency' => 'jpy',
                    'amount_total' => 500000,
                    'payment_intent' => 'pi_yen_turned_away',
                    'created' => now()->subDay()->getTimestamp(),
                    'metadata' => ['member_id' => (string) $member->id, 'source' => 'kiosk_checkin_renewal'],
                ],
                [
                    'id' => 'cs_yen_recorded',
                    'object' => 'checkout.session',
                    'payment_status' => 'paid',
                    'status' => 'complete',
                    'currency' => 'jpy',
                    'amount_total' => 5000,
                    'created' => now()->subDays(2)->getTimestamp(),
                    'metadata' => [],
                ],
                [
                    'id' => 'cs_card_setup',
                    'object' => 'checkout.session',
                    'payment_status' => 'no_payment_required',
                    'status' => 'complete',
                    'currency' => null,
                    'amount_total' => null,
                    'created' => now()->subDays(3)->getTimestamp(),
                    'metadata' => [],
                ],
            ],
        ]);

        // A pound gym is not affected, and Stripe is never asked about it.
        $poundGym = Gym::factory()->create(['currency' => 'GBP']);
        $this->connectStripe($poundGym, 'acct_pounds');

        $profileBefore = $profile->fresh()->toArray();
        $paymentBefore = $overcharged->fresh()->toArray();

        $exitCode = Artisan::call('billing:stripe-member-report');
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('sub_yen_old', $output);
        $this->assertStringContainsString('Charging 100 times the plan price', $output);
        $this->assertStringContainsString('pi_yen_over', $output);
        $this->assertStringContainsString('Stripe took 100 times the amount recorded', $output);
        $this->assertStringContainsString('cs_yen_turned_away', $output);
        $this->assertStringContainsString('kiosk_checkin_renewal', $output);
        $this->assertStringNotContainsString('cs_card_setup', $output);
        $this->assertStringContainsString('Nothing was changed', $output);

        // A payment that matches Stripe, and its checkout, are left out
        // without --all.
        $this->assertSame('cs_yen_recorded', $fine->provider_payment_id);
        $this->assertStringNotContainsString('cs_yen_recorded', $output);

        // Read only: nothing written at Stripe or here.
        foreach ($this->stripe->requests as $request) {
            $this->assertSame('GET', $request['method'], $request['method'].' '.$request['path']);
            $this->assertNotSame('acct_pounds', $this->accountHeader($request));
        }
        $this->assertSame($profileBefore, $profile->fresh()->toArray());
        $this->assertSame($paymentBefore, $overcharged->fresh()->toArray());
    }

    #[Test]
    public function it_lists_members_left_on_an_old_stripe_account_without_asking_stripe_when_offline(): void
    {
        [$gym, $member] = $this->yenMember();

        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_subscription_id' => 'sub_left_behind',
            'subscription_status' => 'active',
            'action_required' => true,
            'metadata' => [
                StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY => [[
                    'account_id' => 'acct_gone',
                    'customer_id' => 'cus_gone',
                    'card_brand' => 'visa',
                    'card_last4' => '4242',
                    'subscription_id' => 'sub_left_behind',
                    'set_aside_at' => '2026-09-20T10:00:00+00:00',
                ]],
            ],
        ]);

        // Put back when the gym moved back to that account: in use again.
        [$backGym, $backMember] = $this->yenMember();
        MemberBillingProfile::query()->create([
            'gym_id' => $backGym->id,
            'user_id' => $backMember->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'provider_customer_id' => 'cus_back',
            'metadata' => [
                'payment_method_id' => 'pm_back',
                StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY => [[
                    'account_id' => 'acct_back_again',
                    'customer_id' => 'cus_back',
                    'payment_method_id' => 'pm_back',
                    'reason' => StripeMemberBillingService::SET_ASIDE_ACCOUNT_CHANGE,
                    'set_aside_at' => '2026-09-20T10:00:00+00:00',
                    'restored_at' => '2026-09-21T10:00:00+00:00',
                ]],
            ],
        ]);

        $exitCode = Artisan::call('billing:stripe-member-report', ['--offline' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('acct_gone', $output);
        $this->assertStringContainsString('cus_gone', $output);
        $this->assertStringContainsString('visa 4242', $output);
        $this->assertStringContainsString('Not checked (--offline)', $output);
        $this->assertStringNotContainsString('acct_back_again', $output);
        // The gym is still connected, so the command needs every option, or
        // it refuses.
        $this->assertStringContainsString(
            'php artisan members:mark-billing-stopped '.$member->id.' --gym='.$gym->id.' --subscription=sub_left_behind --force --apply',
            $output
        );
        $this->assertSame([], $this->stripe->requests);
    }

    #[Test]
    public function a_gym_on_a_database_of_its_own_that_cannot_be_read_is_listed_as_not_checked(): void
    {
        config()->set('tenancy.mode', 'multi_db');

        $gym = Gym::factory()->create(['currency' => 'JPY', 'name' => 'Own Database Gym']);
        $gym->forceFill(['tenant_database' => 'gym_report_missing_schema'])->save();
        $this->connectStripe($gym, 'acct_own_database');

        Artisan::call('billing:stripe-member-report', ['--offline' => true]);
        $output = Artisan::output();

        // Not an all-clear for a gym nobody looked at.
        $this->assertStringContainsString('Not checked', $output);
        $this->assertStringContainsString($gym->id.' Own Database Gym', $output);
        $this->assertStringContainsString('gym_report_missing_schema does not exist on this node', $output);
    }

    #[Test]
    public function a_gym_on_a_database_of_its_own_is_read_from_that_database(): void
    {
        config()->set('tenancy.mode', 'multi_db');
        $schema = (string) DB::connection()->getDatabaseName();

        [$gym, $member] = $this->yenMember();
        $gym->forceFill(['tenant_database' => $schema])->save();
        MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'stripe',
            'payment_mode' => 'card',
            'metadata' => [
                StripeMemberBillingService::PROFILE_PREVIOUS_ACCOUNTS_KEY => [[
                    'account_id' => 'acct_own_db_before',
                    'customer_id' => 'cus_own_db_before',
                    'reason' => StripeMemberBillingService::SET_ASIDE_ACCOUNT_CHANGE,
                    'set_aside_at' => '2026-09-20T10:00:00+00:00',
                ]],
            ],
        ]);

        $tenantQueries = [];
        Event::listen(QueryExecuted::class, function (QueryExecuted $query) use (&$tenantQueries): void {
            if ($query->connectionName === 'tenant') {
                $tenantQueries[] = $query->connection->getDatabaseName();
            }
        });

        Artisan::call('billing:stripe-member-report', ['--offline' => true]);
        $output = Artisan::output();

        $this->assertNotSame([], $tenantQueries, 'The gym\'s own database was never read.');
        $this->assertSame([$schema], array_values(array_unique($tenantQueries)));
        $this->assertStringContainsString('acct_own_db_before', $output);
        $this->assertStringNotContainsString('Not checked:', $output);
        $this->assertFalse(app()->has('tenant_connection_name'));
    }

    /**
     * @return array{0: Gym, 1: User, 2: Membership, 3: MembershipPlan}
     */
    private function yenMember(): array
    {
        $gym = Gym::factory()->create(['currency' => 'JPY']);
        $this->connectStripe($gym, 'acct_yen_'.$gym->id);

        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 5000,
            'currency' => 'JPY',
            'billing_period' => 'monthly',
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'card',
            'auto_renew' => true,
            'currency' => 'JPY',
            'start_date' => now()->subMonth()->toDateString(),
        ]);

        return [$gym, $member, $membership, $plan];
    }

    private function connectStripe(Gym $gym, string $accountId): void
    {
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'stripe',
            'connection_type' => StripeConnectedAccountService::CONNECTION_TYPE_OAUTH,
            'environment' => 'sandbox',
            'status' => 'connected',
            'provider_account_id' => $accountId,
            'access_token' => 'sk_test_gym_token',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);
    }

    /**
     * @param  array{headers: array<int, string>}  $request
     */
    private function accountHeader(array $request): ?string
    {
        foreach ($request['headers'] as $header) {
            if (stripos($header, 'Stripe-Account:') === 0) {
                return trim(substr($header, strlen('Stripe-Account:')));
            }
        }

        return null;
    }
}
