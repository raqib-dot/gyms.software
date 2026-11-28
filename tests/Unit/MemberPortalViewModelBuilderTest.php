<?php

namespace Tests\Unit;

use App\Models\CheckIn;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Services\QrCodeService;
use App\Support\MemberPortal\MemberPortalViewModelBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MemberPortalViewModelBuilderTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
        ]);
    }

    public function test_dashboard_view_model_uses_active_membership_and_builds_member_qr(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => true]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'pin_code' => User::encodePinForStorage('12345'),
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Unlimited',
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'start_date' => now()->subMonth()->toDateString(),
            'next_billing_date' => now()->addWeek()->toDateString(),
        ]);

        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'checked_in_at' => now()->subDays(2),
            'location' => 'Front Desk',
        ]);

        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'checked_in_at' => now()->subDay(),
            'location' => 'Main Entrance',
        ]);

        Payment::factory()->forMembership($membership)->succeeded()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'amount' => 55,
            'processed_at' => now()->subDays(5),
        ]);

        Payment::factory()->forMembership($membership)->pending()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'amount' => 55,
            'scheduled_date' => now()->addDay()->toDateString(),
        ]);

        $class = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'HIIT Blast',
        ]);

        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => now()->addDay()->setTime(18, 0),
            'ends_at' => now()->addDay()->setTime(19, 0),
            'location' => 'Studio A',
        ]);

        ClassBooking::factory()->create([
            'gym_id' => $gym->id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'status' => 'confirmed',
        ]);

        $payload = app(MemberPortalViewModelBuilder::class)->dashboard($member);

        $this->assertSame($gym->name, data_get($payload, 'gym.name'));
        $this->assertSame('Unlimited', data_get($payload, 'membership.plan_name'));
        $this->assertSame(Membership::STATUS_ACTIVE, data_get($payload, 'membership.status'));
        $this->assertTrue(data_get($payload, 'flags.has_active_membership'));
        $this->assertStringStartsWith('m1.', (string) data_get($payload, 'qr.payload'));
        $this->assertStringContainsString('<svg', (string) data_get($payload, 'qr.svg'));
        $this->assertTrue(data_get($payload, 'pin.is_set'));
        $this->assertSame('•••••', data_get($payload, 'pin.display'));
        $this->assertTrue(data_get($payload, 'pin.can_reveal'));
        $this->assertSame('12345', data_get($payload, 'pin.value'));
        $this->assertCount(2, data_get($payload, 'recent_visits'));
        $this->assertCount(2, data_get($payload, 'recent_payments'));
        $this->assertTrue(data_get($payload, 'flags.show_bookings_nav'));
        $this->assertCount(1, data_get($payload, 'upcoming_bookings'));
        $this->assertSame('HIIT Blast', data_get($payload, 'upcoming_bookings.0.class_name'));
        $this->assertSame('Add to Apple Wallet', data_get($payload, 'wallet.apple.label'));
        $this->assertFalse(data_get($payload, 'wallet.apple.is_available'));
        $this->assertNull(data_get($payload, 'wallet.apple.pass_url'));
        $this->assertSame('Add to Google Wallet', data_get($payload, 'wallet.google.label'));
        $this->assertFalse(data_get($payload, 'wallet.google.is_available'));
        $this->assertNull(data_get($payload, 'wallet.google.pass_url'));
        $this->assertSame('Wallet settings', data_get($payload, 'wallet.settings.label'));
        $this->assertFalse(data_get($payload, 'wallet.settings.is_available'));
        $this->assertSame('Wallet setup coming soon', data_get($payload, 'wallet.settings.placeholder_copy'));
    }

    public function test_dashboard_view_model_falls_back_to_latest_membership_and_hides_bookings_when_classes_are_disabled(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => false]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'pin_code' => null,
        ]);
        $member->forceFill(['pin_code' => null])->save();

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Recovery',
        ]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'start_date' => now()->subMonths(3)->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
        ]);

        $payload = app(MemberPortalViewModelBuilder::class)->dashboard($member);

        $this->assertSame(Membership::STATUS_EXPIRED, data_get($payload, 'membership.status'));
        $this->assertSame('Recovery', data_get($payload, 'membership.plan_name'));
        $this->assertFalse(data_get($payload, 'flags.has_active_membership'));
        $this->assertFalse(data_get($payload, 'flags.classes_enabled'));
        $this->assertFalse(data_get($payload, 'flags.show_bookings_nav'));
        $this->assertSame('Not set', data_get($payload, 'pin.display'));
        $this->assertEmpty(data_get($payload, 'upcoming_bookings'));
    }

    public function test_dashboard_view_model_gracefully_handles_missing_qr_svg(): void
    {
        $gym = $this->createGymWithPackage(['classes_enabled' => false]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        app()->instance(QrCodeService::class, new class extends QrCodeService {
            public function svg(string $data, int $size = 160, int $margin = 1): ?string
            {
                return null;
            }
        });

        $payload = app(MemberPortalViewModelBuilder::class)->dashboard($member);

        $this->assertStringStartsWith('m1.', (string) data_get($payload, 'qr.payload'));
        $this->assertNull(data_get($payload, 'qr.svg'));
    }

    public function test_dashboard_view_model_marks_wallet_links_as_available_when_configured(): void
    {
        config([
            'services.member_wallet.apple.enabled' => true,
            'services.member_wallet.apple.pass_url' => 'https://wallet.test/apple/member-pass.pkpass',
            'services.member_wallet.google.enabled' => true,
            'services.member_wallet.google.pass_url' => 'https://wallet.test/google/member-pass',
            'services.member_wallet.settings.enabled' => true,
            'services.member_wallet.settings.path' => '/member/profile',
        ]);

        $gym = $this->createGymWithPackage(['classes_enabled' => false]);
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);

        $payload = app(MemberPortalViewModelBuilder::class)->dashboard($member);

        $this->assertTrue(data_get($payload, 'wallet.apple.is_available'));
        $this->assertSame('https://wallet.test/apple/member-pass.pkpass', data_get($payload, 'wallet.apple.pass_url'));
        $this->assertTrue(data_get($payload, 'wallet.google.is_available'));
        $this->assertSame('https://wallet.test/google/member-pass', data_get($payload, 'wallet.google.pass_url'));
        $this->assertTrue(data_get($payload, 'wallet.settings.is_available'));
        $this->assertSame('/member/profile', data_get($payload, 'wallet.settings.path'));
    }

    private function createGymWithPackage(array $features): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-' . strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Member Portal Package',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ]);
    }
}
