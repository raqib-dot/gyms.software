<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A name, till code or subdomain sent as a list is refused as a validation
 * error (422). The duplicate checks on those fields used to turn the list
 * into text and bring the save down with a server error.
 */
class ArrayValueInNameAndCodeFieldsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_pos_product_category_or_till_sent_with_a_list_for_its_name_or_code_is_refused(): void
    {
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
        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
        $owner = User::factory()->create(['gym_id' => $gym->id, 'role' => User::ROLE_GYM_OWNER]);

        $this->actingAs($owner)->postJson('/pos/products', [
            'name' => ['Flapjack'],
            'price' => 1.50,
            'tax_rate' => 0,
        ])->assertStatus(422)->assertJsonValidationErrors('name');

        $this->actingAs($owner)->postJson('/pos/products/categories', [
            'name' => ['Snacks'],
        ])->assertStatus(422)->assertJsonValidationErrors('name');

        $this->actingAs($owner)->postJson('/pos/settings/registers', [
            'name' => 'Front desk',
            'code' => ['FD1'],
            'stripe_terminal_reader_id' => null,
        ])->assertStatus(422)->assertJsonValidationErrors('code');
    }

    #[Test]
    public function a_gym_saved_by_an_admin_with_a_list_for_its_subdomain_is_refused(): void
    {
        config()->set('cluster.node_role', 'admin');
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['subscription_status' => 'active']);

        $this->actingAs($admin)->putJson(route('admin.gyms.update', $gym), [
            'name' => $gym->name,
            'subdomain' => ['ironworks'],
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'is_active' => 1,
            'linked_gym_ids' => [$gym->id],
            'share_dataset' => false,
        ])->assertStatus(422)->assertJsonValidationErrors('subdomain');
    }
}
