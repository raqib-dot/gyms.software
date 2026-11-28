<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\TenantContext;
use App\Support\Billing\MembershipPlanCurrencySync;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsPlansPayload;
use Tests\TestCase;

/**
 * What happens to plans that do not follow a gym's new currency, and plans
 * kept somewhere other than the current connection.
 *
 * - A gym on its own database keeps its plans there. An admin edit, or the
 *   admin's change reaching the hosting node, runs with no gym open, and the
 *   plans on the gym's database were never moved.
 * - Plans that members still pay on are held back. The admin was not told
 *   which, and there was no way to move them once the owner agreed.
 */
class MembershipPlanCurrencyReviewTest extends TestCase
{
    use RefreshDatabase, ReadsPlansPayload;

    private const GYM_DB_CONNECTIONS = ['plan_currency_review_tenant', 'plan_currency_review_tenant_2'];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
        Http::preventStrayRequests();
    }

    #[Test]
    public function a_currency_change_with_no_gym_open_moves_the_plans_in_the_gyms_own_database(): void
    {
        $this->withGymDatabases(1, function (array $databases): void {
            $free = Gym::factory()->create(['currency' => 'GBP', 'tenant_database' => $databases[0]]);
            $collecting = Gym::factory()->create(['currency' => 'GBP', 'tenant_database' => $databases[0]]);

            $tenant = DB::connection(self::GYM_DB_CONNECTIONS[0]);
            $freePlanId = $this->tenantPlan($tenant, $free, 'Free Plan');
            $paidOnId = $this->tenantPlan($tenant, $collecting, 'Paid On');
            $tenant->table('memberships')->insert([
                'gym_id' => $collecting->id,
                'membership_plan_id' => $paidOnId,
                'user_id' => 1,
                'status' => 'active',
                'auto_renew' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            config(['tenancy.mode' => 'multi_db']);

            // As an admin edit or the hosting node's copy of it: no gym open.
            $free->update(['currency' => 'EUR']);
            $collecting->update(['currency' => 'EUR']);

            $this->assertSame('EUR', $tenant->table('membership_plans')->where('id', $freePlanId)->value('currency'));
            $this->assertSame('GBP', $tenant->table('membership_plans')->where('id', $paidOnId)->value('currency'));

            $kept = collect(MembershipPlanCurrencySync::plansOffGymCurrency($collecting->fresh()));
            $this->assertSame([$paidOnId], $kept->pluck('id')->all());
            $this->assertSame('Paid On', $kept->first()['name']);
        });
    }

    #[Test]
    public function an_owners_own_save_moves_the_plans_on_the_connection_already_open_on_the_gym(): void
    {
        $this->withGymDatabases(1, function (array $databases): void {
            $gym = Gym::factory()->create(['currency' => 'GBP', 'tenant_database' => $databases[0]]);
            $planId = $this->tenantPlan(DB::connection(self::GYM_DB_CONNECTIONS[0]), $gym, 'Owner Plan');

            config(['tenancy.mode' => 'multi_db']);
            TenantContext::setCurrentGym((int) $gym->id);

            try {
                // The owner saving their own settings: the gym's context is open.
                $gym->update(['currency' => 'EUR']);

                $this->assertSame('EUR', DB::connection('tenant')->table('membership_plans')->where('id', $planId)->value('currency'));
                // The open tenant connection did the work: no connection of
                // its own was set up for the gym's database.
                $this->assertNull(config('database.connections.plan_currency_gym_dataset'));
                $this->assertSame($databases[0], DB::connection('tenant')->getDatabaseName());
            } finally {
                TenantContext::clearCurrentGym();
            }
        });
    }

    #[Test]
    public function changing_another_gyms_currency_leaves_the_open_gym_where_it_was(): void
    {
        $this->withGymDatabases(2, function (array $databases): void {
            $open = Gym::factory()->create(['currency' => 'GBP', 'tenant_database' => $databases[0]]);
            $other = Gym::factory()->create(['currency' => 'GBP', 'tenant_database' => $databases[1]]);
            $openPlanId = $this->tenantPlan(DB::connection(self::GYM_DB_CONNECTIONS[0]), $open, 'Open Gym Plan');
            $otherPlanId = $this->tenantPlan(DB::connection(self::GYM_DB_CONNECTIONS[1]), $other, 'Other Gym Plan');

            config(['tenancy.mode' => 'multi_db']);
            TenantContext::setCurrentGym((int) $open->id);

            try {
                $other->update(['currency' => 'EUR']);

                // The other gym's plans moved in the other gym's database.
                $this->assertSame('EUR', DB::connection(self::GYM_DB_CONNECTIONS[1])->table('membership_plans')->where('id', $otherPlanId)->value('currency'));

                // The open gym still reads its own database, untouched.
                $this->assertSame('tenant', app('tenant_connection_name'));
                $this->assertSame($databases[0], config('database.connections.tenant.database'));
                $this->assertSame($databases[0], DB::connection('tenant')->getDatabaseName());
                $this->assertSame(['Open Gym Plan'], MembershipPlan::query()->pluck('name')->all());
                $this->assertSame('GBP', DB::connection('tenant')->table('membership_plans')->where('id', $openPlanId)->value('currency'));
            } finally {
                TenantContext::clearCurrentGym();
            }
        });
    }

    #[Test]
    public function the_admin_node_leaves_plans_alone_for_a_gym_hosted_on_another_node(): void
    {
        config(['cluster.node_role' => 'admin']);
        $node = $this->clientNode();
        $gym = Gym::factory()->create(['currency' => 'GBP', 'server_node_id' => $node->id]);
        // A copy left behind on the admin node, for example after the gym
        // moved. The hosting node owns the real plans.
        $stale = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'currency' => 'GBP']);

        $gym->update(['currency' => 'EUR']);

        $this->assertSame('GBP', $stale->fresh()->currency);
    }

    #[Test]
    public function the_admin_is_told_which_plans_kept_the_old_currency(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['currency' => 'GBP', 'subscription_status' => 'active']);
        $paidOn = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Peak Monthly', 'currency' => 'GBP']);
        Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $paidOn->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
        ]);

        $response = $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->adminPayload($gym, ['currency' => 'EUR']))
            ->assertOk();

        $this->assertSame('EUR', $gym->fresh()->currency);
        $this->assertSame('GBP', $paidOn->fresh()->currency);

        $warning = $this->planWarning($response->json('warnings'));
        $this->assertNotNull($warning, 'The admin should be told which plans kept the old currency.');
        $this->assertStringContainsString('still charge in their old currency, because the gym is still collecting in it: Peak Monthly (GBP)', $warning);
        // A dry run first, to check what moves, then --force.
        $this->assertStringContainsString("membership-plans:follow-gym-currency {$gym->id} --dry-run on this server", $warning);
        $this->assertStringContainsString('then run it again with --force', $warning);
        $this->assertStringNotContainsString('did not move', $warning);
    }

    #[Test]
    public function the_admin_is_told_when_plans_did_not_move_although_nothing_holds_them(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['currency' => 'GBP', 'subscription_status' => 'active']);
        MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Quiet Plan', 'currency' => 'GBP']);

        // As when moving the plans failed while the gym saved: that failure is
        // logged and not raised, so the plans simply stay where they were.
        Event::fake(['eloquent.updated: '.Gym::class]);

        $response = $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->adminPayload($gym, ['currency' => 'EUR']))
            ->assertOk();

        $warning = $this->planWarning($response->json('warnings'));
        $this->assertNotNull($warning);
        // Not reported as held because members pay on it: nobody does.
        $this->assertStringNotContainsString('still collecting', $warning);
        $this->assertStringContainsString('did not move to EUR, although nothing is collecting in their old currency: Quiet Plan (GBP)', $warning);
        $this->assertStringContainsString("Run php artisan membership-plans:follow-gym-currency {$gym->id} on this server to move them.", $warning);
    }

    #[Test]
    public function the_admin_sees_no_plan_warning_when_every_plan_moved(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['currency' => 'GBP', 'subscription_status' => 'active']);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'currency' => 'GBP']);

        $response = $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->adminPayload($gym, ['currency' => 'EUR']))
            ->assertOk();

        $this->assertSame('EUR', $plan->fresh()->currency);
        $this->assertNull($this->planWarning($response->json('warnings')));
    }

    #[Test]
    public function the_admin_is_told_how_to_check_the_plans_on_the_hosting_node(): void
    {
        [$admin, $gym] = $this->remoteHostedGym();
        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response(['success' => true], 200),
        ]);

        $response = $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->adminPayload($gym, ['currency' => 'EUR']))
            ->assertOk();

        $warning = $this->planWarning($response->json('warnings'));
        $this->assertNotNull($warning);
        $this->assertStringContainsString('Membership plans move to EUR on europe-1', $warning);
        $this->assertStringContainsString("membership-plans:follow-gym-currency {$gym->uuid} --dry-run on europe-1", $warning);
    }

    #[Test]
    public function the_admin_is_not_told_plans_moved_when_the_change_did_not_reach_the_hosting_node(): void
    {
        [$admin, $gym] = $this->remoteHostedGym();
        Http::fake([
            'https://europe-1.example.test/api/internal/tenants/provision*' => Http::response(['success' => false, 'message' => 'Node is down'], 503),
        ]);

        $response = $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->adminPayload($gym, ['currency' => 'EUR']))
            ->assertOk();

        $warnings = $response->json('warnings');
        $this->assertNotNull(collect($warnings)->first(fn ($line): bool => str_contains((string) $line, 'sync to europe-1 failed')));

        $warning = $this->planWarning($warnings);
        $this->assertNotNull($warning);
        $this->assertStringNotContainsString('move to EUR', $warning);
        $this->assertStringContainsString('The membership plans on europe-1 are still in the old currency, because this change did not reach europe-1.', $warning);
    }

    #[Test]
    public function the_command_lists_held_plans_without_moving_them_on_a_dry_run(): void
    {
        [$gym, $paidOn, $unused] = $this->gymWithHeldPlans();

        $this->artisan('membership-plans:follow-gym-currency', ['gym' => (string) $gym->id, '--dry-run' => true])
            ->expectsOutputToContain('would be kept, members still pay in GBP')
            ->expectsOutputToContain('renewing memberships 1')
            // What forcing would do, before anyone forces it.
            ->expectsOutputToContain('If the plans in GBP are moved with --force:')
            ->expectsOutputToContain('1 member renewing with no card or mandate saved: nothing is charged automatically.')
            ->assertSuccessful();

        $this->assertSame('GBP', $paidOn->fresh()->currency);
        $this->assertSame('GBP', $unused->fresh()->currency);
    }

    #[Test]
    public function the_command_moves_held_plans_only_with_force(): void
    {
        [$gym, $paidOn, $unused] = $this->gymWithHeldPlans();

        // Members renewing on the plan, paying every way there is. The one
        // gymWithHeldPlans() made has nothing saved.
        $pm = ['metadata' => json_encode(['payment_method_id' => 'pm_saved'])];
        $this->renewingMember($gym, $paidOn, ['stripe' => $pm]);
        $this->renewingMember($gym, $paidOn, ['stripe' => $pm]);
        $this->renewingMember($gym, $paidOn, ['gocardless' => ['provider_mandate_id' => 'MD1', 'mandate_status' => 'active']]);
        // From before billing profiles: the mandate id on the membership.
        $this->renewingMember($gym, $paidOn, [], ['gocardless_mandate_id' => 'MD_LEGACY']);
        // A subscription that has ended leaves the gym charging the mandate.
        $this->renewingMember($gym, $paidOn, ['gocardless' => [
            'provider_mandate_id' => 'MD2', 'mandate_status' => 'active',
            'provider_subscription_id' => 'SB_ENDED', 'subscription_status' => 'cancelled',
        ]]);
        $this->renewingMember($gym, $paidOn, ['stripe' => $pm + ['provider_subscription_id' => 'sub_1', 'subscription_status' => 'active']]);
        $this->renewingMember($gym, $paidOn, ['gocardless' => [
            'provider_mandate_id' => 'MD3', 'mandate_status' => 'active',
            'provider_subscription_id' => 'SB1', 'subscription_status' => 'active',
        ]]);
        // A cancelled mandate can take nothing.
        $this->renewingMember($gym, $paidOn, ['gocardless' => ['provider_mandate_id' => 'MD4', 'mandate_status' => 'cancelled']]);

        // Without --force it does what the automatic move does: nothing here.
        $this->artisan('membership-plans:follow-gym-currency', ['gym' => (string) $gym->uuid])
            ->assertSuccessful();
        $this->assertSame('GBP', $paidOn->fresh()->currency);

        $this->artisan('membership-plans:follow-gym-currency', ['gym' => (string) $gym->uuid, '--force' => true])
            ->expectsOutputToContain('moved')
            ->expectsOutputToContain('What moving the plans from GBP means for members\' money:')
            ->expectsOutputToContain('New sign-ups on these plans now pay in EUR.')
            // The gym charges these itself, from the plan's currency: from
            // the next renewal it is euros.
            ->expectsOutputToContain('2 members renewing on a saved card: the card is charged in EUR from the next renewal.')
            ->expectsOutputToContain('3 members renewing on a Direct Debit mandate: the next charge is in EUR, which a mandate set up in GBP cannot take. '
                .'GoCardless refuses it, and the member goes into payment failed and is stopped at the kiosk. '
                ."Replace the mandate before the member's next due date.")
            // Only subscriptions already running at the provider stay in pounds.
            ->expectsOutputToContain('1 member with a card subscription running at Stripe: it keeps charging in GBP until it is set up again, and is then charged in EUR.')
            ->expectsOutputToContain('1 member with a Direct Debit subscription running at GoCardless: it keeps charging in GBP until it is set up again.')
            ->expectsOutputToContain('2 members renewing with no card or mandate saved: nothing is charged automatically.')
            // The sweep retries a failed payment at that payment's amount and currency.
            ->expectsOutputToContain('A payment that failed before the move is retried in GBP, the currency it was first charged in.')
            ->doesntExpectOutputToContain('Card and Direct Debit subscriptions set up before now keep charging in GBP')
            ->doesntExpectOutputToContain('Renewals on these plans are now charged in')
            ->assertSuccessful();

        $this->assertSame('EUR', $paidOn->fresh()->currency);
        $this->assertSame('EUR', MembershipPlan::withTrashed()->find($unused->id)->currency);
    }

    #[Test]
    public function the_command_shows_checkouts_in_progress_and_force_waits_for_them(): void
    {
        [$gym, $paidOn] = $this->gymWithHeldPlans();
        $this->pendingCheckout($gym, $paidOn, ['expires_at' => now()->addDays(3)]);
        // Neither of these is in progress any more.
        $this->pendingCheckout($gym, $paidOn, ['expires_at' => now()->subHour()]);
        $this->pendingCheckout($gym, $paidOn, ['created_at' => now()->subDays(2), 'updated_at' => now()->subDays(2)]);

        $this->artisan('membership-plans:follow-gym-currency', ['gym' => (string) $gym->id, '--dry-run' => true])
            ->expectsOutputToContain('Checkouts in progress on these plans: 1.')
            ->assertSuccessful();

        $this->artisan('membership-plans:follow-gym-currency', ['gym' => (string) $gym->id, '--force' => true])
            ->expectsOutputToContain('1 checkout on these plans is still in progress, so nothing was moved.')
            ->assertFailed();

        $this->assertSame('GBP', $paidOn->fresh()->currency);
    }

    #[Test]
    public function a_run_without_force_waits_for_checkouts_on_the_plans_it_would_move(): void
    {
        // Nobody pays on this plan, so it would move without --force. A card
        // is on the kiosk's card reader for it right now.
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        DB::table('membership_plans')->where('id', $plan->id)->update(['currency' => 'GBP']);
        $this->pendingCheckout($gym, $plan, [
            'provider' => 'stripe_terminal',
            'status' => 'processing',
            'expires_at' => now()->addMinutes(10),
        ]);

        $this->artisan('membership-plans:follow-gym-currency', ['gym' => (string) $gym->id, '--dry-run' => true])
            // One line, so one expectation: each line meets only one.
            ->expectsOutputToContain('Checkouts in progress on these plans: 1. Nothing moves while a plan that would move has one. '
                .'Kiosk sign-ups paying on the card page or by PayPal are not counted, so move plans when the gym is closed.')
            ->assertSuccessful();

        $this->artisan('membership-plans:follow-gym-currency', ['gym' => (string) $gym->id])
            ->expectsOutputToContain('1 checkout on these plans is still in progress, so nothing was moved.')
            ->assertFailed();
        $this->assertSame('GBP', $plan->fresh()->currency);

        $this->artisan('membership-plans:follow-gym-currency', ['--all' => true])
            ->expectsOutputToContain('Moved nothing at 1 gym with a checkout in progress: run this again later.')
            ->assertFailed();
        $this->assertSame('GBP', $plan->fresh()->currency);
    }

    #[Test]
    public function a_checkout_on_a_plan_that_is_kept_back_does_not_stop_the_run(): void
    {
        [$gym, $paidOn] = $this->gymWithHeldPlans();
        $this->pendingCheckout($gym, $paidOn);

        // Nothing moves here anyway: the plan is kept for the members on it.
        $this->artisan('membership-plans:follow-gym-currency', ['gym' => (string) $gym->id])
            ->expectsOutputToContain('kept, members still pay in GBP')
            ->assertSuccessful();

        $this->assertSame('GBP', $paidOn->fresh()->currency);
    }

    #[Test]
    public function the_command_will_not_force_every_gym_at_once(): void
    {
        [, $paidOn] = $this->gymWithHeldPlans();

        $this->artisan('membership-plans:follow-gym-currency', ['--all' => true, '--force' => true])
            ->assertFailed();

        $this->assertSame('GBP', $paidOn->fresh()->currency);
    }

    #[Test]
    public function checking_every_gym_says_which_gyms_it_skipped(): void
    {
        config(['cluster.node_role' => 'admin']);
        $node = $this->clientNode();
        Gym::factory()->create(['currency' => 'GBP', 'server_node_id' => $node->id]);

        $this->artisan('membership-plans:follow-gym-currency', ['--all' => true, '--dry-run' => true])
            ->expectsOutputToContain('Skipped 1 gym hosted on other servers: run this there.')
            ->doesntExpectOutputToContain('Every gym\'s plans are already in the gym\'s currency.')
            ->assertSuccessful();
    }

    #[Test]
    public function the_plans_page_shows_a_held_plan_in_the_currency_it_charges(): void
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $held = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Held Plan', 'price' => 30, 'joining_fee' => 15]);
        $moved = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Euro Plan', 'price' => 40]);
        DB::table('membership_plans')->where('id', $held->id)->update(['currency' => 'GBP']);
        DB::table('membership_plans')->where('id', $moved->id)->update(['currency' => 'EUR']);

        $board = $this->plansPayload($this->actingAs($owner)->get(route('memberships.index'))->assertOk())['board'];

        $heldRow = $this->planRow($board, 'Held Plan');
        $this->assertSame('£30.00', $heldRow['price']['formatted']);
        $this->assertSame('£15.00', $heldRow['joining_fee']);
        $this->assertSame('€40.00', $this->planRow($board, 'Euro Plan')['price']['formatted']);
    }

    #[Test]
    public function the_plans_page_never_adds_up_income_in_two_currencies(): void
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $held = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Held Plan', 'price' => 30, 'billing_period' => 'monthly', 'billing_interval' => 1]);
        $moved = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Euro Plan', 'price' => 40, 'billing_period' => 'monthly', 'billing_interval' => 1]);
        DB::table('membership_plans')->where('id', $held->id)->update(['currency' => 'GBP']);
        DB::table('membership_plans')->where('id', $moved->id)->update(['currency' => 'EUR']);
        foreach ([[$held, 30], [$held, 30], [$moved, 40]] as [$plan, $paid]) {
            Membership::factory()->create([
                'gym_id' => $gym->id,
                'membership_plan_id' => $plan->id,
                'status' => Membership::STATUS_ACTIVE,
                'price_paid' => $paid,
            ]);
        }

        $this->actingAs($owner);
        AuditLog::log($held->fresh(), AuditLog::EVENT_UPDATED, ['price' => '25.00'], ['price' => '30.00']);

        $board = $this->plansPayload($this->get(route('memberships.index'))->assertOk())['board'];

        // Each plan's own income, in the currency its members pay in.
        $heldRow = $this->planRow($board, 'Held Plan');
        $this->assertSame('£60.00', $heldRow['income']['formatted']);
        $this->assertSame('£60.00', $heldRow['performance']['share']['formatted']);
        $this->assertSame('€40.00', $this->planRow($board, 'Euro Plan')['income']['formatted']);

        // Totals per currency, the gym's own first, never one sum.
        $this->assertSame('€40.00 + £60.00', $this->planMetric($board, 'income')['value']);
        $this->assertSame('€40.00, £30.00', $this->planMetric($board, 'average')['value']);
        $this->assertSame('€40.00 + £60.00', $board['breakdown']['totals']['income']);

        $bars = collect($board['breakdown']['bars'])->keyBy('name');
        $this->assertSame('£60.00', $bars['Held Plan']['income']['label']);
        $this->assertSame('€40.00', $bars['Euro Plan']['income']['label']);

        $this->assertSame('Held Plan', $board['top']['name']);
        $this->assertSame('£60.00', $board['top']['income']);

        // The plan's history reads its prices in its own currency too.
        $this->assertSame('Price £25.00 → £30.00', collect($board['changes'])->firstWhere('plan_name', 'Held Plan')['headline']);
    }

    #[Test]
    public function a_copy_of_a_plan_kept_in_the_old_currency_is_priced_in_the_gyms(): void
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $held = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Held Plan', 'price' => 30]);
        DB::table('membership_plans')->where('id', $held->id)->update(['currency' => 'GBP']);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.duplicate', $held))
            ->assertOk();

        // Nobody pays on the copy in pounds, and the currency only follows
        // the gym when the gym changes it, so it starts in the gym's.
        $copy = MembershipPlan::query()->where('gym_id', $gym->id)->where('name', 'Held Plan (copy)')->firstOrFail();
        $this->assertSame('EUR', $copy->currency);
        $this->assertSame('GBP', $held->fresh()->currency);
    }

    /**
     * A euro gym whose plans are still in pounds, with a member renewing on
     * one of them, so both are held.
     *
     * @return array{0: Gym, 1: MembershipPlan, 2: MembershipPlan}
     */
    private function gymWithHeldPlans(): array
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $paidOn = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $unused = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        $unused->delete();
        // Written straight to the table, as a held change leaves them.
        DB::table('membership_plans')->whereIn('id', [$paidOn->id, $unused->id])->update(['currency' => 'GBP']);
        Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $paidOn->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
        ]);

        return [$gym, $paidOn, $unused];
    }

    /**
     * A member renewing on $plan, with billing profiles by provider.
     *
     * @param  array<string, array<string, mixed>>  $profiles  by provider
     * @param  array<string, mixed>  $membership
     */
    private function renewingMember(Gym $gym, MembershipPlan $plan, array $profiles, array $membership = []): void
    {
        $created = Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
        ], $membership));

        foreach ($profiles as $provider => $profile) {
            DB::table('member_billing_profiles')->insert(array_merge([
                'uuid' => (string) Str::uuid(),
                'gym_id' => $gym->id,
                'user_id' => $created->user_id,
                'provider' => $provider,
                'payment_mode' => $provider === 'stripe' ? 'card' : 'direct_debit',
                'created_at' => now(),
                'updated_at' => now(),
            ], $profile));
        }
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function pendingCheckout(Gym $gym, MembershipPlan $plan, array $overrides = []): void
    {
        DB::table('billing_intents')->insert(array_merge([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'provider' => 'gocardless',
            'flow_type' => 'new_member',
            'status' => 'pending',
            'amount' => 30,
            'currency' => 'GBP',
            'expires_at' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ], $overrides));
    }

    /**
     * The plan currency line among the save warnings, if any.
     */
    private function planWarning(mixed $warnings): ?string
    {
        return collect(is_array($warnings) ? $warnings : [])
            ->first(fn ($line): bool => str_contains(strtolower((string) $line), 'membership plans'));
    }

    /**
     * A software admin on the admin node, and a gym hosted on the client node
     * "europe-1".
     *
     * @return array{0: User, 1: Gym}
     */
    private function remoteHostedGym(): array
    {
        $adminNode = ServerNode::query()->create([
            'uuid' => 'admin-node-uuid',
            'name' => 'Admin Node',
            'url' => 'https://admin.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
        config([
            'cluster.node_role' => 'admin',
            'cluster.node_id' => (string) $adminNode->uuid,
            'cluster.admin_node_uuid' => (string) $adminNode->uuid,
            'cluster.admin_url' => (string) $adminNode->url,
        ]);

        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['currency' => 'GBP', 'subscription_status' => 'active', 'server_node_id' => $node->id]);

        return [$admin, $gym];
    }

    private function clientNode(): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Client Node',
            'url' => 'https://client-node.test',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }

    private function tenantPlan(\Illuminate\Database\ConnectionInterface $tenant, Gym $gym, string $name): int
    {
        return (int) $tenant->table('membership_plans')->insertGetId([
            'gym_id' => $gym->id,
            'name' => $name,
            'currency' => 'GBP',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }

    /**
     * Databases of the gyms' own, with just the tables the move reads, on the
     * same server as the test database. The n-th is reachable on the n-th of
     * GYM_DB_CONNECTIONS.
     *
     * @param  callable(list<string>): void  $test
     */
    private function withGymDatabases(int $count, callable $test): void
    {
        $central = config('database.connections.mysql');
        $server = new \PDO(
            sprintf('mysql:host=%s;port=%s', $central['host'], $central['port']),
            (string) $central['username'],
            (string) $central['password'],
        );

        $databases = [];
        for ($i = 0; $i < $count; $i++) {
            $databases[] = substr((string) $central['database'], 0, 40).'_plan_review'.($i === 0 ? '' : '_'.($i + 1));
        }

        $tenantConnection = (string) config('tenancy.tenant_connection', 'tenant');
        $previousTenant = config("database.connections.{$tenantConnection}");
        $previousMode = config('tenancy.mode');
        config(["database.connections.{$tenantConnection}" => array_merge($central, ['database' => $central['database']])]);

        try {
            foreach ($databases as $i => $database) {
                $server->exec("DROP DATABASE IF EXISTS `{$database}`");
                $server->exec("CREATE DATABASE `{$database}`");
                config(['database.connections.'.self::GYM_DB_CONNECTIONS[$i] => array_merge($central, ['database' => $database])]);

                $schema = Schema::connection(self::GYM_DB_CONNECTIONS[$i]);
                $schema->create('membership_plans', function (Blueprint $table): void {
                    $table->id();
                    $table->unsignedBigInteger('gym_id');
                    $table->string('name')->nullable();
                    $table->string('currency', 3)->nullable();
                    $table->timestamps();
                    $table->softDeletes();
                });
                $schema->create('memberships', function (Blueprint $table): void {
                    $table->id();
                    $table->unsignedBigInteger('gym_id');
                    $table->unsignedBigInteger('membership_plan_id');
                    $table->unsignedBigInteger('user_id');
                    $table->string('status');
                    $table->boolean('auto_renew')->default(false);
                    $table->timestamps();
                });
            }

            $test($databases);
        } finally {
            config(['tenancy.mode' => $previousMode, "database.connections.{$tenantConnection}" => $previousTenant]);
            DB::purge($tenantConnection);
            foreach (self::GYM_DB_CONNECTIONS as $connection) {
                DB::purge($connection);
            }
            DB::purge('plan_currency_gym_dataset');
            foreach ($databases as $database) {
                $server->exec("DROP DATABASE IF EXISTS `{$database}`");
            }
        }
    }

    private function adminPayload(Gym $gym, array $overrides = []): array
    {
        return array_merge([
            'name' => $gym->name,
            'email' => $gym->email,
            'phone' => $gym->phone,
            'address_line_1' => $gym->address_line_1,
            'city' => $gym->city,
            'postcode' => $gym->postcode,
            'country' => $gym->country,
            'timezone' => $gym->timezone ?: 'Europe/London',
            'currency' => $gym->currency ?: 'GBP',
            'subscription_status' => $gym->subscription_status,
            'is_active' => $gym->is_active ? 1 : 0,
            'tenant_database' => $gym->tenant_database,
            'linked_gym_ids' => [$gym->id],
            'share_dataset' => false,
            'gym_package_id' => $gym->gym_package_id,
        ], $overrides);
    }
}
