<?php

namespace Tests\Feature\Admin;

use App\Models\EmailPackage;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Admin saves must survive a text field sent as an array (role[]=x,
 * section[]=x). Casting that to a string raised "Array to string conversion"
 * and the request answered with a 500 instead of the usual refusal.
 */
class AdminArrayBodyInputTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        Http::fake();
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    public function test_array_role_is_refused_when_creating_or_editing_a_user(): void
    {
        $admin = $this->softwareAdmin();
        $member = User::factory()->create([
            'gym_id' => Gym::factory()->create()->id,
            'role' => User::ROLE_MEMBER,
        ]);

        $payload = [
            'name' => 'Array Role',
            'email' => 'array-role@example.com',
            'role' => ['member'],
            'password' => 'TempPass123',
        ];

        $this->actingAs($admin)
            ->postJson('/api/super-admin/users', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');

        $this->actingAs($admin)
            ->patchJson("/api/super-admin/users/{$member->id}", $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');

        $this->actingAs($admin)
            ->putJson(route('admin.users.update', $member), $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors('role');

        $this->assertSame(User::ROLE_MEMBER, $member->fresh()->role);
        $this->assertDatabaseMissing('users', ['email' => 'array-role@example.com']);
    }

    public function test_array_section_is_refused_on_every_settings_save(): void
    {
        $admin = $this->softwareAdmin();

        foreach ([
            'admin.settings.localization.update',
            'admin.settings.email.update',
            'admin.settings.sms.update',
            'admin.settings.billing.update',
            'admin.settings.system.maintenance-settings.update',
        ] as $route) {
            $this->actingAs($admin)
                ->putJson(route($route), ['section' => ['provider']])
                ->assertStatus(422)
                ->assertJsonPath('message', 'Unknown settings section.');
        }
    }

    public function test_array_credentials_do_not_break_the_integration_tests(): void
    {
        $admin = $this->softwareAdmin();
        config()->set('services.stripe.secret', '');

        $this->actingAs($admin)
            ->post(route('admin.settings.integrations.twilio.test'), [
                'account_sid' => ['AC123'],
                'auth_token' => ['token'],
            ])
            ->assertRedirect(route('admin.settings.integrations'))
            ->assertSessionHas('error', 'Twilio test failed: Account SID and Auth Token are required.');

        $this->actingAs($admin)
            ->post(route('admin.settings.test-integration', ['integration' => 'stripe']), [
                'stripe_publishable_key' => ['pk_test_x'],
                'stripe_secret_key' => ['sk_test_x'],
            ])
            ->assertRedirect(route('admin.settings.integrations'))
            ->assertSessionHas('error', 'Stripe test failed: Secret Key is missing.');

        $this->actingAs($admin)
            ->postJson(route('admin.settings.integrations-hub.test', ['integration' => 'stripe']), [
                'stripe_publishable_key' => ['pk_test_x'],
                'stripe_secret_key' => ['sk_test_x'],
            ])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Stripe test failed: Secret Key is missing.');

        Http::assertNothingSent();
    }

    public function test_array_confirm_name_does_not_delete_a_draft_email_package(): void
    {
        $admin = $this->softwareAdmin();
        $package = EmailPackage::query()->create([
            'slug' => 'draft-email',
            'name' => 'Draft Email',
            'monthly_email_limit' => 5000,
            'price' => 19.00,
            'currency' => 'GBP',
            'billing_period' => 'monthly',
            'status' => EmailPackage::STATUS_DRAFT,
        ]);

        $this->actingAs($admin)
            ->deleteJson(route('admin.email-packages.destroy', $package), ['confirm_name' => ['Draft Email']])
            ->assertStatus(422)
            ->assertJsonValidationErrors('confirm_name');

        $this->assertDatabaseHas('email_packages', ['id' => $package->id]);
    }
}
