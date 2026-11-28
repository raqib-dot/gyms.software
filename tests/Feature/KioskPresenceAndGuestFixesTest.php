<?php

namespace Tests\Feature;

use App\Exceptions\CheckInException;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymNetwork;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\CheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Who the kiosk thinks is inside, and what a kiosk guest can sign in with.
 */
class KioskPresenceAndGuestFixesTest extends TestCase
{
    use RefreshDatabase;

    private const PIN = '24681';

    #[Test]
    public function signing_out_closes_every_visit_a_repeat_scan_left_open(): void
    {
        [$gym, $member] = $this->gymWithMember();

        /** @var CheckInService $service */
        $service = app(CheckInService::class);

        // 18:00 sign-in, then a second one a few seconds later because the
        // barrier did not open. Both are recorded as open visits.
        $first = $service->checkInByPin($gym->id, self::PIN);
        $this->travel(10)->seconds();
        $second = $service->checkInByPin($gym->id, self::PIN);
        $this->assertNotSame($first->id, $second->id);

        $this->travel(1)->hours();

        $checkOutLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
        ]);

        $this->postJson(
            '/api/kiosk/'.$checkOutLink->token().'/check-out/pin',
            ['pin' => self::PIN],
            ['X-Kiosk-Secret' => (string) $checkOutLink->secret(), 'X-Terminal-Id' => 'exit-1']
        )->assertOk()->assertJsonPath('success', true);

        $this->assertNotNull($first->fresh()->checked_out_at);
        $this->assertNotNull($second->fresh()->checked_out_at);
        $this->assertSame(0, (int) $service->getCurrentOccupancy($gym->id)['current_count']);

        // Back at 20:00: the PIN works, it is not "already signed in".
        $this->travel(1)->hours();
        $again = $service->checkInByPin($gym->id, self::PIN);
        $this->assertSame('success', $again->status);
    }

    #[Test]
    public function every_site_visitor_counts_towards_occupancy_and_capacity(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $gym->forceFill(['settings' => array_merge((array) $gym->settings, ['max_capacity' => 3])])->save();

        foreach (['Pat Plumber', 'Eli Electrician', 'Dee Delivery'] as $name) {
            CheckIn::createGuestCheckIn($gym->id, $name, null, null, null, null, 'Acme Ltd', 'Work', 'contractor');
        }

        /** @var CheckInService $service */
        $service = app(CheckInService::class);

        $this->assertSame(3, (int) $service->getCurrentOccupancy($gym->id)['current_count']);

        // Three visitors fill a gym whose limit is three.
        try {
            $service->checkInByPin($gym->id, self::PIN);
            $this->fail('A full gym should turn the member away.');
        } catch (CheckInException $e) {
            $this->assertSame(
                CheckInException::gymAtCapacity()->getMessage(),
                $e->getMessage()
            );
        }
    }

    #[Test]
    public function staff_can_reset_a_member_from_a_linked_gym_who_is_stuck_as_signed_in_here(): void
    {
        $package = $this->kioskPackage();
        $network = GymNetwork::query()->create([
            'name' => 'Two-site network',
            'share_dataset' => false,
            'gym_package_id' => $package->id,
        ]);

        $homeGym = $this->kioskGym($package, ['gym_network_id' => $network->id]);
        $visitedGym = $this->kioskGym($package, ['gym_network_id' => $network->id]);
        $member = $this->memberWithMembership($homeGym);
        // The plan lets the member train at every gym in the network.
        MembershipPlan::query()->where('gym_id', $homeGym->id)->update(['allows_linked_gym_access' => true]);
        $visitedOwner = User::factory()->gymOwner()->create(['gym_id' => $visitedGym->id]);

        /** @var CheckInService $service */
        $service = app(CheckInService::class);
        $visit = $service->checkInByPin($visitedGym->id, self::PIN);
        $this->assertSame((int) $visitedGym->id, (int) $visit->gym_id);

        $this->travel(10)->minutes();

        $this->actingAs($visitedOwner)
            ->postJson('/dashboard/monitoring/members/'.$member->id.'/reset-presence')
            ->assertOk()
            ->assertJson(['success' => true, 'data' => ['visits_closed' => 1]]);

        $this->assertNotNull($visit->fresh()->checked_out_at);
    }

    #[Test]
    public function a_member_with_no_visit_at_this_gym_is_still_not_found(): void
    {
        $package = $this->kioskPackage();
        $gym = $this->kioskGym($package);
        $otherGym = $this->kioskGym($package);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $stranger = $this->memberWithMembership($otherGym);

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/members/'.$stranger->id.'/reset-presence')
            ->assertNotFound();
    }

    #[Test]
    public function a_turned_away_attempt_here_does_not_make_another_gyms_member_resettable(): void
    {
        $package = $this->kioskPackage();
        $gym = $this->kioskGym($package);
        $otherGym = $this->kioskGym($package);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $stranger = $this->memberWithMembership($otherGym);

        // A failed attempt at this gym that carries the stranger's id.
        CheckIn::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $stranger->id,
            'check_in_method' => 'pin',
            'status' => 'failed',
            'failure_reason' => 'passback_denied',
            'checked_in_at' => now(),
            'is_valid' => false,
        ]);

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/members/'.$stranger->id.'/reset-presence')
            ->assertNotFound();
    }

    #[Test]
    public function a_member_whose_email_is_typed_on_the_guest_form_is_not_let_in_as_a_guest(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $member->forceFill(['email' => 'marcus@example.test'])->save();
        $member->holdAtDesk(null, 'See the manager');

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $this->postJson('/api/kiosk/'.$link->token().'/check-in/guest', [
            'first_name' => 'Marcus',
            'last_name' => 'Thorne',
            'email' => 'MARCUS@example.test',
            'transactional_consent' => 1,
            'waiver_accepted' => 1,
        ], ['X-Kiosk-Secret' => (string) $link->secret()])
            ->assertStatus(403)
            ->assertJsonPath('success', false);

        $this->assertFalse(
            CheckIn::query()->where('gym_id', $gym->id)->where('user_id', $member->id)->successful()->exists(),
            'the guest form recorded a visit on the member\'s own account'
        );
        $this->assertSame(0, (int) app(CheckInService::class)->getCurrentOccupancy($gym->id)['current_count']);
    }

    #[Test]
    public function a_member_with_a_lapsed_membership_cannot_sign_in_as_a_guest_either(): void
    {
        [$gym, $member] = $this->gymWithMember();
        $member->forceFill(['email' => 'lapsed@example.test'])->save();
        Membership::query()->where('user_id', $member->id)->update([
            'status' => Membership::STATUS_EXPIRED,
            'end_date' => now()->subDays(3)->toDateString(),
        ]);

        $this->expectException(CheckInException::class);

        app(CheckInService::class)->guestCheckIn($gym->id, [
            'name' => 'Lapsed Member',
            'email' => 'lapsed@example.test',
            'transactional_consent' => true,
        ]);
    }

    #[Test]
    public function a_returning_guest_with_the_same_email_is_still_welcome(): void
    {
        [$gym] = $this->gymWithMember();
        $service = app(CheckInService::class);

        $first = $service->guestCheckIn($gym->id, ['name' => 'Gary Guest', 'email' => 'gary@example.test']);
        $second = $service->guestCheckIn($gym->id, ['name' => 'Gary Guest', 'email' => 'gary@example.test']);

        $this->assertSame((int) $first->user_id, (int) $second->user_id);
        $this->assertSame('success', $second->status);
    }

    #[Test]
    public function a_guest_host_from_another_gym_is_refused(): void
    {
        [$gym] = $this->gymWithMember();
        $otherGym = $this->kioskGym($this->kioskPackage());
        $outsider = $this->memberWithMembership($otherGym);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
        ]);

        $this->postJson('/api/kiosk/'.$link->token().'/check-in/guest', [
            'first_name' => 'Visiting',
            'last_name' => 'Friend',
            'transactional_consent' => 1,
            'waiver_accepted' => 1,
            'host_member_id' => $outsider->id,
        ], ['X-Kiosk-Secret' => (string) $link->secret()])
            ->assertStatus(422);
    }

    #[Test]
    public function a_kiosk_guest_account_does_not_get_a_password_anyone_can_guess(): void
    {
        [$gym] = $this->gymWithMember();

        app(CheckInService::class)->guestCheckIn($gym->id, [
            'name' => 'Gina Guest',
            'email' => 'gina.guest@example.test',
        ]);

        $guest = User::query()->where('gym_id', $gym->id)->where('email', 'gina.guest@example.test')->firstOrFail();

        $this->assertFalse(Hash::check('temporary-guest-password', (string) $guest->password));
    }

    #[Test]
    public function the_migration_replaces_the_shared_guest_password_and_leaves_real_ones_alone(): void
    {
        [$gym, $member] = $this->gymWithMember();

        $guest = User::factory()->member()->create(['gym_id' => $gym->id]);
        DB::table('users')->where('id', $guest->id)->update(['password' => bcrypt('temporary-guest-password')]);
        CheckIn::createGuestCheckIn($gym->id, 'Old Guest', null, null, null, $guest->id);

        // A guest who set their own password keeps it.
        $keeper = User::factory()->member()->create(['gym_id' => $gym->id]);
        DB::table('users')->where('id', $keeper->id)->update(['password' => bcrypt('their-own-password')]);
        CheckIn::createGuestCheckIn($gym->id, 'Keeper Guest', null, null, null, $keeper->id);

        // A member who never came in as a guest is not touched at all.
        DB::table('users')->where('id', $member->id)->update(['password' => bcrypt('temporary-guest-password')]);

        $migration = require database_path('migrations/2026_09_26_120000_replace_shared_kiosk_guest_passwords.php');
        $migration->up();

        $this->assertFalse(Hash::check('temporary-guest-password', (string) DB::table('users')->where('id', $guest->id)->value('password')));
        $this->assertTrue(Hash::check('their-own-password', (string) DB::table('users')->where('id', $keeper->id)->value('password')));
        $this->assertTrue(Hash::check('temporary-guest-password', (string) DB::table('users')->where('id', $member->id)->value('password')));
    }

    /**
     * @return array{Gym, User}
     */
    private function gymWithMember(): array
    {
        $gym = $this->kioskGym($this->kioskPackage());

        return [$gym, $this->memberWithMembership($gym)];
    }

    private function kioskPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Presence package',
            'description' => 'Presence package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'kiosk' => true,
                'kiosk_pin' => true,
            ],
            'limits' => [],
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function kioskGym(GymPackage $package, array $attributes = []): Gym
    {
        return Gym::factory()->create(array_merge([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'kiosk_settings' => [
                'enabled' => true,
                'check_in_methods' => ['pin'],
            ],
        ], $attributes));
    }

    private function memberWithMembership(Gym $gym): User
    {
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'pin_code' => User::encodePinForStorage(self::PIN),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'has_24_7_access' => true,
            'visit_limit_per_period' => null,
            'max_access_per_day' => null,
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subDays(5)->toDateString(),
            'next_billing_date' => now()->addDays(20)->toDateString(),
            'check_ins_this_period' => 0,
        ]);

        return $member;
    }
}
