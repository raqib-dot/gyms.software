<?php

namespace Tests\Feature;

use App\Exceptions\MembershipException;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsPlansPayload;
use Tests\TestCase;

/**
 * A gym that charges women and men differently sells a plan for each, and
 * says on the plan who it is for. Nobody is turned away over a gender the
 * gym never recorded.
 */
class GenderedMembershipPlansTest extends TestCase
{
    use RefreshDatabase, ReadsPlansPayload;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([\App\Http\Middleware\EnsureGymHasCurrentPlan::class]);
    }

    #[Test]
    public function an_owner_can_create_a_plan_for_women_and_one_for_men(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), $this->planInput(['name' => 'Ladies Monthly', 'price' => 29, 'audience' => 'women']))
            ->assertSuccessful();

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), $this->planInput(['name' => 'Mens Monthly', 'price' => 35, 'audience' => 'men']))
            ->assertSuccessful();

        $this->assertDatabaseHas('membership_plans', ['gym_id' => $gym->id, 'name' => 'Ladies Monthly', 'audience' => 'women', 'price' => 29]);
        $this->assertDatabaseHas('membership_plans', ['gym_id' => $gym->id, 'name' => 'Mens Monthly', 'audience' => 'men', 'price' => 35]);
    }

    #[Test]
    public function a_plan_saved_without_an_audience_is_open_to_anyone(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), $this->planInput(['name' => 'Standard Monthly']))
            ->assertSuccessful();

        $this->assertDatabaseHas('membership_plans', ['gym_id' => $gym->id, 'name' => 'Standard Monthly', 'audience' => 'anyone']);
    }

    #[Test]
    public function an_audience_the_app_does_not_recognise_is_rejected(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), $this->planInput(['audience' => 'grandparents']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['audience']);
    }

    #[Test]
    public function the_plans_page_ships_the_audience_so_the_dialog_and_the_card_can_show_it(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        MembershipPlan::factory()->women()->create(['gym_id' => $gym->id, 'name' => 'Ladies Monthly', 'price' => 29]);

        $payload = $this->plansPayload($this->actingAs($owner)->get(route('memberships.index')));

        $options = collect($payload['formOptions']['audiences'])->pluck('label', 'value')->all();
        $this->assertSame(['anyone' => 'Anyone', 'women' => 'Women only', 'men' => 'Men only'], $options);

        $row = collect($payload['board']['plans'])->firstWhere('name', 'Ladies Monthly');
        $this->assertSame('women', $row['audience']['key']);
        $this->assertSame('Women only', $row['audience']['label']);
        $this->assertSame('women', $row['form']['audience']);
    }

    #[Test]
    public function copying_a_plan_keeps_who_it_is_for(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->women()->create(['gym_id' => $gym->id, 'name' => 'Ladies Monthly']);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.duplicate', ['plan' => $plan->id]))
            ->assertSuccessful();

        $this->assertDatabaseHas('membership_plans', ['gym_id' => $gym->id, 'name' => 'Ladies Monthly (copy)', 'audience' => 'women']);
    }

    #[Test]
    public function the_sale_list_offers_a_member_the_plans_open_to_anyone_and_the_ones_for_them(): void
    {
        $gym = $this->gym();
        MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Standard']);
        MembershipPlan::factory()->women()->create(['gym_id' => $gym->id, 'name' => 'Ladies Monthly']);
        MembershipPlan::factory()->men()->create(['gym_id' => $gym->id, 'name' => 'Mens Monthly']);

        $offeredTo = fn (?string $gender): array => MembershipPlan::query()
            ->where('gym_id', $gym->id)
            ->forGender($gender)
            ->orderBy('name')
            ->pluck('name')
            ->all();

        $this->assertSame(['Ladies Monthly', 'Standard'], $offeredTo('Female'));
        $this->assertSame(['Mens Monthly', 'Standard'], $offeredTo('Male'));

        // A gym that never recorded the member's gender sees the whole list:
        // hiding plans from someone we cannot place leaves them nothing to buy.
        $this->assertSame(['Ladies Monthly', 'Mens Monthly', 'Standard'], $offeredTo(null));
    }

    #[Test]
    public function a_member_cannot_be_put_on_a_plan_that_is_not_for_them(): void
    {
        $gym = $this->gym();
        $member = User::factory()->member()->male()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $women = MembershipPlan::factory()->women()->create(['gym_id' => $gym->id, 'name' => 'Ladies Monthly']);

        $this->expectException(MembershipException::class);
        $this->expectExceptionMessage('This plan is for women only.');

        app(MembershipService::class)->createMembership($member, $women, ['payment_method' => 'cash']);
    }

    #[Test]
    public function a_member_with_no_gender_recorded_can_still_be_put_on_a_gendered_plan(): void
    {
        $gym = $this->gym();
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'gender' => null, 'approved_at' => now()]);
        $women = MembershipPlan::factory()->women()->create(['gym_id' => $gym->id, 'name' => 'Ladies Monthly']);

        $membership = app(MembershipService::class)->createMembership($member, $women, ['payment_method' => 'cash']);

        $this->assertSame($women->id, $membership->membership_plan_id);
    }

    #[Test]
    public function a_member_is_put_on_the_plan_meant_for_them(): void
    {
        $gym = $this->gym();
        $member = User::factory()->member()->female()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $women = MembershipPlan::factory()->women()->create(['gym_id' => $gym->id, 'name' => 'Ladies Monthly', 'price' => 29]);

        $membership = app(MembershipService::class)->createMembership($member, $women, ['payment_method' => 'cash']);

        $this->assertDatabaseHas('memberships', [
            'id' => $membership->id,
            'user_id' => $member->id,
            'membership_plan_id' => $women->id,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function planInput(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Ladies Monthly',
            'price' => 29,
            'billing_period' => 'monthly',
            'commitment_type' => 'rolling',
            'renewal_collection' => 'at_gym',
            'auto_renew' => false,
            'is_active' => true,
            'is_visible' => true,
        ], $overrides);
    }

    private function gym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'gendered-'.strtolower(Str::random(8)),
            'name' => 'Gendered plans test package',
            'description' => 'Test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'name' => 'Iron Paradise Fitness',
            'subdomain' => 'ironparadise-'.strtolower(Str::random(5)),
            'currency' => 'GBP',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ]);
    }
}
