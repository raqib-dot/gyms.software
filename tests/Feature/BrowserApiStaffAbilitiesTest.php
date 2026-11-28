<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The browser API let every staff account do what only some roles may do on
 * the web pages. A coach could change the owner's email through the member
 * routes and then reset the owner's password to it, and could read the
 * till's ledger. Two of its write routes answered 500 every time.
 */
class BrowserApiStaffAbilitiesTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    protected function setUp(): void
    {
        parent::setUp();

        $this->gym = Gym::factory()->create();
    }

    #[Test]
    public function a_coach_cannot_touch_the_owners_account_or_change_members(): void
    {
        $owner = $this->staff(User::ROLE_GYM_OWNER);
        $coach = $this->staff(User::ROLE_GYM_COACH);
        $member = User::factory()->member()->create(['gym_id' => $this->gym->id]);
        $ownerEmail = $owner->email;
        $memberEmail = $member->email;
        $memberPin = $member->fresh()->pin_code;

        // The takeover: point the owner's email at the coach, then reset.
        $this->actingAs($coach)
            ->putJson('/api/members/'.$owner->id, ['email' => 'coach-controlled@example.com'])
            ->assertNotFound();
        $this->assertSame($ownerEmail, $owner->fresh()->email);

        $this->actingAs($coach)->getJson('/api/members/'.$owner->id)->assertNotFound();
        $this->actingAs($coach)->getJson('/api/members/'.$owner->id.'/check-ins')->assertNotFound();

        // A coach can look a member up, but not change, add or let one in.
        $this->actingAs($coach)->getJson('/api/members/'.$member->id)->assertOk()->assertJsonPath('data.id', $member->id);
        $this->actingAs($coach)
            ->putJson('/api/members/'.$member->id, ['email' => 'coach-controlled@example.com', 'pin_code' => '48213'])
            ->assertForbidden();
        $this->assertSame($memberEmail, $member->fresh()->email);
        $this->assertSame($memberPin, $member->fresh()->pin_code);

        $this->actingAs($coach)->postJson('/api/members', [
            'first_name' => 'Casey',
            'last_name' => 'Jones',
            'email' => 'casey.jones@example.com',
            'transactional_consent' => true,
        ])->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'casey.jones@example.com']);

        $this->actingAs($coach)->postJson('/api/members/'.$member->id.'/check-in')->assertForbidden();
    }

    #[Test]
    public function the_member_routes_only_reach_members(): void
    {
        $owner = $this->staff(User::ROLE_GYM_OWNER);
        $manager = $this->staff(User::ROLE_GYM_MANAGER);

        $this->actingAs($manager)
            ->putJson('/api/members/'.$owner->id, ['email' => 'manager@example.com'])
            ->assertNotFound();

        // Deleting here runs the member deletion. It is not for staff, and
        // never for the person signed in.
        $this->actingAs($owner)->deleteJson('/api/members/'.$manager->id)->assertNotFound();
        $this->actingAs($owner)->deleteJson('/api/members/'.$owner->id)->assertNotFound();
        $this->assertNotSoftDeleted($manager);
        $this->assertNotSoftDeleted($owner);
    }

    #[Test]
    public function front_desk_can_edit_a_member_and_the_address_is_saved(): void
    {
        $desk = $this->staff(User::ROLE_GYM_FRONT_DESK);
        $member = User::factory()->member()->create(['gym_id' => $this->gym->id]);

        $this->actingAs($desk)
            ->putJson('/api/members/'.$member->id, ['address' => '12 High Street', 'postcode' => 'AB1 2CD'])
            ->assertOk();

        $member->refresh();
        $this->assertSame('12 High Street', $member->address_line_1);
        $this->assertSame('AB1 2CD', $member->postcode);

        $createdId = $this->actingAs($desk)->postJson('/api/members', [
            'first_name' => 'Sam',
            'last_name' => 'Rivers',
            'email' => 'sam.rivers@example.com',
            'address' => '4 Mill Lane',
            'city' => 'Leeds',
            'transactional_consent' => true,
        ])->assertCreated()->json('data.id');

        $created = User::query()->findOrFail($createdId);
        $this->assertSame('4 Mill Lane', $created->address_line_1);
        $this->assertSame('Leeds', $created->city);
        $this->assertSame('member', $created->role);
    }

    #[Test]
    public function a_pin_someone_else_already_uses_is_refused(): void
    {
        $desk = $this->staff(User::ROLE_GYM_FRONT_DESK);
        $holder = User::factory()->member()->create([
            'gym_id' => $this->gym->id,
            'pin_code' => User::encodePinForStorage('48213'),
        ]);
        $other = User::factory()->member()->create(['gym_id' => $this->gym->id]);
        $otherPin = $other->fresh()->pin_code;

        $this->actingAs($desk)
            ->putJson('/api/members/'.$other->id, ['pin_code' => '48213'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('pin_code');
        $this->assertSame($otherPin, $other->fresh()->pin_code);

        // Saving a member's own PIN again is fine.
        $this->actingAs($desk)->putJson('/api/members/'.$holder->id, ['pin_code' => '48213'])->assertOk();
    }

    #[Test]
    public function adding_a_member_stops_at_the_package_limit(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'api-limit-'.strtolower(Str::random(8)),
            'name' => 'API limit package',
            'description' => 'API limit package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => ['max_members' => 1],
        ]);
        $this->gym->update([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
        $this->assertSame(1, $this->gym->fresh()->packageLimit('max_members'));

        $owner = $this->staff(User::ROLE_GYM_OWNER);
        User::factory()->member()->create(['gym_id' => $this->gym->id]);

        $this->actingAs($owner)->postJson('/api/members', [
            'first_name' => 'Over',
            'last_name' => 'Limit',
            'email' => 'over.limit@example.com',
            'transactional_consent' => true,
        ])->assertStatus(422);

        $this->assertDatabaseMissing('users', ['email' => 'over.limit@example.com']);
    }

    #[Test]
    public function front_desk_can_check_a_member_in(): void
    {
        $desk = $this->staff(User::ROLE_GYM_FRONT_DESK);
        $member = User::factory()->member()->create(['gym_id' => $this->gym->id, 'is_active' => true]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'is_active' => true,
            'is_visible' => true,
            'has_24_7_access' => true,
            'visit_limit_per_period' => null,
            'max_access_per_day' => null,
        ]);
        Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(7)->toDateString(),
            'next_billing_date' => now()->addDays(21)->toDateString(),
            'check_ins_this_period' => 0,
        ]);

        // This used to call a method CheckInService never had and answer 500.
        $this->actingAs($desk)->postJson('/api/members/'.$member->id.'/check-in')->assertOk();

        $this->assertTrue(
            CheckIn::query()->where('user_id', $member->id)->where('gym_id', $this->gym->id)->exists()
        );
    }

    #[Test]
    public function the_till_ledger_and_stock_are_kept_from_coaches(): void
    {
        $coach = $this->staff(User::ROLE_GYM_COACH);
        $desk = $this->staff(User::ROLE_GYM_FRONT_DESK);
        $transaction = Transaction::factory()->create(['gym_id' => $this->gym->id]);

        foreach ([
            '/api/transactions',
            '/api/transactions?per_page=100000',
            '/api/transactions/'.$transaction->id,
            '/api/products',
            '/api/products/barcode/5012345678900',
        ] as $uri) {
            $this->actingAs($coach)->getJson($uri)->assertForbidden();
        }

        // Staff who see the money keep the ledger, a page at a time.
        $this->actingAs($desk)
            ->getJson('/api/transactions?per_page=100000')
            ->assertOk()
            ->assertJsonPath('data.per_page', 100)
            ->assertJsonPath('data.data.0.id', $transaction->id);
        $this->actingAs($desk)->getJson('/api/transactions/'.$transaction->id)->assertOk();
    }

    #[Test]
    public function the_till_write_routes_that_always_failed_are_gone(): void
    {
        $owner = $this->staff(User::ROLE_GYM_OWNER);
        $transaction = Transaction::factory()->create(['gym_id' => $this->gym->id]);

        $this->actingAs($owner)->postJson('/api/transactions', ['items' => []])->assertStatus(405);
        $this->actingAs($owner)
            ->postJson('/api/transactions/'.$transaction->id.'/pay', ['payment_method' => 'card'])
            ->assertNotFound();

        $this->assertSame('pending', $transaction->fresh()->payment_status);
    }

    private function staff(string $role): User
    {
        return User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => $role,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
