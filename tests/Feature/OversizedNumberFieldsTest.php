<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use App\Models\PosOfflineDevice;
use App\Models\PosRegister;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A number too big (or too small) for its column used to pass validation and
 * fail in MySQL with "Out of range value", so the save answered with a 500.
 */
class OversizedNumberFieldsTest extends TestCase
{
    use RefreshDatabase;

    private const HUGE = 9223372036854775807;

    private Gym $gym;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);

        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Till package',
            'description' => 'Till package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['epos' => true],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
    }

    #[Test]
    public function a_plan_with_a_number_too_big_to_store_gets_a_field_error_on_the_plans_page(): void
    {
        foreach (['duration_days', 'class_bookings_per_period', 'visit_limit_per_period', 'max_access_per_day', 'trainer_sessions_per_period'] as $field) {
            $this->actingAs($this->owner)
                ->postJson(route('memberships.plans.store'), $this->planFields([$field => self::HUGE]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$field]);
        }

        $plan = $this->plan();

        foreach (['duration_days', 'class_bookings_per_period', 'visit_limit_per_period', 'max_access_per_day', 'trainer_sessions_per_period'] as $field) {
            $this->actingAs($this->owner)
                ->putJson(route('memberships.plans.update', $plan), $this->planFields([$field => self::HUGE]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$field]);
        }
    }

    #[Test]
    public function a_plan_with_a_number_too_big_to_store_gets_a_field_error_from_the_plans_api(): void
    {
        $fields = ['duration_days', 'class_bookings_per_period', 'visit_limit_per_period', 'max_access_per_day', 'trainer_sessions_per_period', 'display_order'];

        foreach ($fields as $field) {
            $this->actingAs($this->owner)
                ->postJson('/api/membership-plans', $this->planFields([$field => self::HUGE]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$field]);
        }

        $plan = $this->plan();

        foreach ($fields as $field) {
            $this->actingAs($this->owner)
                ->putJson('/api/membership-plans/'.$plan->id, $this->planFields([$field => self::HUGE]))
                ->assertUnprocessable()
                ->assertJsonValidationErrors([$field]);
        }
    }

    #[Test]
    public function a_support_ticket_with_a_negative_location_gets_a_field_error(): void
    {
        $this->actingAs($this->owner)
            ->postJson(route('support-tickets.store'), [
                'subject' => 'Printer will not print',
                'priority' => 'high',
                'message' => 'The receipt printer stopped this morning.',
                'gym_location_id' => -1,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['gym_location_id']);
    }

    #[Test]
    public function a_till_reporting_an_impossible_queue_length_still_gets_its_answer(): void
    {
        $till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $this->actingAs($this->owner)
            ->postJson('/pos/register/'.$till->id.'/sync', [
                'device_id' => 'dev-1',
                'pending_outbox_count' => self::HUGE,
                'events' => [],
            ])
            ->assertOk()
            ->assertJsonStructure(['acks', 'next_cursor']);

        $device = PosOfflineDevice::query()->where('pos_register_id', $till->id)->sole();
        $this->assertSame(PosOfflineDevice::STATUS_BEHIND, $device->sync_status);
        $this->assertGreaterThan(0, (int) $device->pending_outbox_count);
    }

    #[Test]
    public function admin_shop_numbers_too_big_to_store_get_field_errors(): void
    {
        $admin = $this->softwareAdmin();

        $this->actingAs($admin)
            ->postJson(route('admin.shop.hardware.categories.store'), [
                'name' => 'Scanners',
                'display_order' => self::HUGE,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['display_order']);

        $this->actingAs($admin)
            ->postJson(route('admin.shop.hardware.products.store'), [
                'name' => 'Desk Scanner',
                'price' => self::HUGE,
                'currency' => 'GBP',
                'display_order' => self::HUGE,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['price', 'display_order']);
    }

    #[Test]
    public function admin_addon_and_sms_charge_amounts_too_big_to_store_get_field_errors(): void
    {
        $admin = $this->softwareAdmin();

        $this->actingAs($admin)
            ->postJson(route('admin.addons.store'), [
                'key' => 'towel_service',
                'label' => 'Towel Service',
                'unit_amount_pence' => self::HUGE,
                'annual_unit_amount_pence' => self::HUGE,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['unit_amount_pence', 'annual_unit_amount_pence']);

        $this->actingAs($admin)
            ->putJson(route('admin.addons.update'), [
                'custom_website_unit_amount_pence' => self::HUGE,
                'custom_website_annual_unit_amount_pence' => self::HUGE,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['custom_website_unit_amount_pence', 'custom_website_annual_unit_amount_pence']);

        $this->actingAs($admin)
            ->postJson(route('admin.sms-packages.charges.store'), [
                'country_iso' => 'GB',
                'number_type' => 'mobile',
                'monthly_charge_pence' => self::HUGE,
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['monthly_charge_pence']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function planFields(array $overrides = []): array
    {
        return $overrides + [
            'name' => 'Monthly',
            'price' => 30,
            'billing_period' => 'monthly',
            'renewal_collection' => 'at_gym',
        ];
    }

    private function plan(): MembershipPlan
    {
        return MembershipPlan::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Existing',
            'price' => 30,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'is_active' => true,
        ]);
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }
}
