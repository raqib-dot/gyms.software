<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Plans made on the Plans page or through the API were always saved in GBP,
 * and a currency change in Settings left existing plans behind. The owner saw
 * prices in the gym's currency while members were charged in the plan's, so
 * a euro gym charged its members in pounds.
 *
 * Plans that members already pay on are not moved: their renewals, mandates
 * and saved cards are charged in the plan's currency, and a GBP Direct Debit
 * mandate cannot be charged in euros.
 */
class MembershipPlanGymCurrencyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
    }

    #[Test]
    public function a_plan_made_on_the_plans_page_is_priced_in_the_gyms_currency(): void
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), [
                'name' => 'Dublin Annual',
                'price' => 50,
                'billing_period' => 'yearly',
            ])
            ->assertSuccessful();

        $this->assertSame('EUR', MembershipPlan::query()->where('name', 'Dublin Annual')->value('currency'));
    }

    #[Test]
    public function a_plan_made_through_the_api_is_priced_in_the_gyms_currency(): void
    {
        $gym = Gym::factory()->create(['currency' => 'USD']);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id, 'approved_at' => now()]);

        $this->actingAs($owner)
            ->postJson('/api/membership-plans', [
                'name' => 'Boston Annual',
                'price' => 50,
                'billing_period' => 'yearly',
            ])
            ->assertCreated();

        $this->assertSame('USD', MembershipPlan::query()->where('name', 'Boston Annual')->value('currency'));
    }

    #[Test]
    public function changing_the_gyms_currency_moves_its_plans_and_no_one_elses(): void
    {
        $gym = Gym::factory()->create(['currency' => 'GBP']);
        $other = Gym::factory()->create(['currency' => 'GBP']);
        $live = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'currency' => 'GBP']);
        $deleted = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'currency' => 'GBP']);
        $deleted->delete();
        $otherPlan = MembershipPlan::factory()->create(['gym_id' => $other->id, 'currency' => 'GBP']);

        $gym->update(['currency' => 'EUR']);

        $this->assertSame('EUR', $live->fresh()->currency);
        // A member can still be renewing on a plan that was taken off sale.
        $this->assertSame('EUR', MembershipPlan::withTrashed()->find($deleted->id)->currency);
        $this->assertSame('GBP', $otherPlan->fresh()->currency);
    }

    #[Test]
    public function saving_other_gym_details_leaves_plans_alone(): void
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        // Set by hand to show a save that does not touch the currency writes
        // nothing to the plans.
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'currency' => 'GBP']);

        $gym->update(['name' => 'Renamed Gym']);

        $this->assertSame('GBP', $plan->fresh()->currency);
    }

    #[Test]
    public function changing_the_currency_keeps_plans_that_members_are_renewing_on(): void
    {
        Log::spy();

        $gym = Gym::factory()->create(['currency' => 'GBP']);
        $paidOn = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'currency' => 'GBP']);
        $unused = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'currency' => 'GBP']);
        $this->renewingMember($gym, $paidOn);

        $gym->update(['currency' => 'EUR']);

        // The member's next renewal would otherwise ask their GBP mandate or
        // card for euros. Every GBP plan at the gym waits for a person to
        // agree the switch with the owner.
        $this->assertSame('GBP', $paidOn->fresh()->currency);
        $this->assertSame('GBP', $unused->fresh()->currency);
        $this->assertHeldForReview($gym, [$paidOn->id, $unused->id]);
    }

    #[Test]
    public function the_repair_moves_plans_already_saved_in_the_wrong_currency_once(): void
    {
        $euroGym = Gym::factory()->create(['currency' => 'EUR']);
        $ukGym = Gym::factory()->create(['currency' => 'GBP']);
        $wrong = MembershipPlan::factory()->create(['gym_id' => $euroGym->id]);
        $right = MembershipPlan::factory()->create(['gym_id' => $ukGym->id]);
        // Written straight to the table, as the old code left them, so the
        // model's own currency handling plays no part.
        DB::table('membership_plans')->whereIn('id', [$wrong->id, $right->id])->update(['currency' => 'GBP']);

        $migration = $this->repair();
        $migration->up();

        $this->assertSame('EUR', $wrong->fresh()->currency);
        $this->assertSame('GBP', $right->fresh()->currency);

        $stamp = $wrong->fresh()->updated_at;
        $this->travel(5)->minutes();
        $migration->up();

        $this->assertEquals($stamp, $wrong->fresh()->updated_at);
    }

    #[Test]
    public function the_repair_leaves_a_gym_with_members_renewing_in_the_old_currency_for_review(): void
    {
        Log::spy();

        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $plan = $this->planSavedInPounds($gym);
        $this->renewingMember($gym, $plan);

        $this->repair()->up();

        $this->assertSame('GBP', $plan->fresh()->currency);
        $this->assertHeldForReview($gym, [$plan->id]);
    }

    #[Test]
    public function the_repair_leaves_a_gym_that_took_payments_in_the_old_currency_recently_for_review(): void
    {
        Log::spy();

        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $plan = $this->planSavedInPounds($gym);
        // A one-off plan: nobody renews on it, but the gym is still taking
        // pounds.
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'currency' => 'GBP',
            'status' => 'succeeded',
        ]);

        $this->repair()->up();

        $this->assertSame('GBP', $plan->fresh()->currency);
        $this->assertHeldForReview($gym, [$plan->id]);
    }

    #[Test]
    public function the_repair_leaves_plans_whose_members_have_a_live_direct_debit_mandate_for_review(): void
    {
        Log::spy();

        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $plan = $this->planSavedInPounds($gym);
        // Not set to renew here, but the mandate is live and GoCardless
        // cannot take euros on a Bacs mandate.
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => false,
        ]);
        DB::table('member_billing_profiles')->insert([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'user_id' => $membership->user_id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_TEST_1',
            'mandate_status' => 'active',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $this->repair()->up();

        $this->assertSame('GBP', $plan->fresh()->currency);
        $this->assertHeldForReview($gym, [$plan->id]);
    }

    #[Test]
    public function the_repair_still_moves_a_gym_whose_old_currency_payments_are_long_past_and_ended(): void
    {
        $gym = Gym::factory()->create(['currency' => 'EUR']);
        $plan = $this->planSavedInPounds($gym);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'auto_renew' => false,
        ]);
        $old = Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $membership->user_id,
            'membership_id' => $membership->id,
            'currency' => 'GBP',
            'status' => 'succeeded',
        ]);
        DB::table('payments')->where('id', $old->id)->update(['created_at' => now()->subDays(200)]);
        // A failed attempt collected nothing.
        Payment::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $membership->user_id,
            'currency' => 'GBP',
            'status' => 'failed',
        ]);

        $this->repair()->up();

        $this->assertSame('EUR', $plan->fresh()->currency);
    }

    #[Test]
    public function the_tenant_copy_of_the_repair_moves_plans_the_same_way(): void
    {
        Log::spy();

        $euroGym = Gym::factory()->create(['currency' => 'EUR']);
        $collecting = Gym::factory()->create(['currency' => 'EUR']);
        $wrong = $this->planSavedInPounds($euroGym);
        $paidOn = $this->planSavedInPounds($collecting);
        $this->renewingMember($collecting, $paidOn);

        $migration = require database_path('migrations/tenant/2026_09_27_120000_move_membership_plans_onto_gym_currency.php');
        $migration->up();

        $this->assertSame('EUR', $wrong->fresh()->currency);
        $this->assertSame('GBP', $paidOn->fresh()->currency);
        $this->assertHeldForReview($collecting, [$paidOn->id]);
    }

    #[Test]
    public function the_tenant_copy_of_the_repair_reads_gym_currencies_from_the_node_when_the_gyms_own_database_has_no_gyms_table(): void
    {
        Log::spy();

        // A gym on its own database: its plans and memberships live there,
        // and the gyms table only on the node's database.
        $euroGym = Gym::factory()->create(['currency' => 'EUR']);
        $collecting = Gym::factory()->create(['currency' => 'EUR']);

        $central = config('database.connections.mysql');
        $tenantDatabase = substr((string) $central['database'], 0, 40).'_tenant_currency';
        $server = new \PDO(
            sprintf('mysql:host=%s;port=%s', $central['host'], $central['port']),
            (string) $central['username'],
            (string) $central['password'],
        );
        $server->exec("DROP DATABASE IF EXISTS `{$tenantDatabase}`");
        $server->exec("CREATE DATABASE `{$tenantDatabase}`");
        config(['database.connections.tenant_currency_test' => array_merge($central, ['database' => $tenantDatabase])]);

        $previousDefault = DB::getDefaultConnection();

        try {
            $schema = Schema::connection('tenant_currency_test');
            $schema->create('membership_plans', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id');
                $table->string('currency', 3)->nullable();
                $table->timestamps();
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

            $tenant = DB::connection('tenant_currency_test');
            $wrongId = $tenant->table('membership_plans')->insertGetId([
                'gym_id' => $euroGym->id, 'currency' => 'GBP', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $paidOnId = $tenant->table('membership_plans')->insertGetId([
                'gym_id' => $collecting->id, 'currency' => 'GBP', 'created_at' => now(), 'updated_at' => now(),
            ]);
            $tenant->table('memberships')->insert([
                'gym_id' => $collecting->id,
                'membership_plan_id' => $paidOnId,
                'user_id' => 1,
                'status' => 'active',
                'auto_renew' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            // tenant:migrate points the default connection at the gym's database.
            DB::setDefaultConnection('tenant_currency_test');
            $migration = require database_path('migrations/tenant/2026_09_27_120000_move_membership_plans_onto_gym_currency.php');
            $migration->up();
            DB::setDefaultConnection($previousDefault);

            $this->assertSame('EUR', $tenant->table('membership_plans')->where('id', $wrongId)->value('currency'));
            // The renewing member is in the gym's own database, and holds its plans.
            $this->assertSame('GBP', $tenant->table('membership_plans')->where('id', $paidOnId)->value('currency'));
            $this->assertHeldForReview($collecting, [$paidOnId]);
        } finally {
            DB::setDefaultConnection($previousDefault);
            DB::purge('tenant_currency_test');
            $server->exec("DROP DATABASE IF EXISTS `{$tenantDatabase}`");
        }
    }

    private function repair(): object
    {
        return require database_path('migrations/2026_09_27_120000_move_membership_plans_onto_gym_currency.php');
    }

    private function planSavedInPounds(Gym $gym): MembershipPlan
    {
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        // Written straight to the table, as the old code left it.
        DB::table('membership_plans')->where('id', $plan->id)->update(['currency' => 'GBP']);

        return $plan;
    }

    private function renewingMember(Gym $gym, MembershipPlan $plan): Membership
    {
        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
        ]);
    }

    /**
     * @param  list<int>  $planIds
     */
    private function assertHeldForReview(Gym $gym, array $planIds): void
    {
        sort($planIds);

        Log::shouldHaveReceived('warning')
            ->withArgs(function (string $message, array $context = []) use ($gym, $planIds): bool {
                $logged = array_map('intval', (array) ($context['plan_ids'] ?? []));
                sort($logged);

                return str_contains($message, 'Needs manual review')
                    && (int) ($context['gym_id'] ?? 0) === (int) $gym->id
                    && ($context['plan_currency'] ?? null) === 'GBP'
                    && $logged === $planIds;
            })
            ->atLeast()->once();
    }
}
