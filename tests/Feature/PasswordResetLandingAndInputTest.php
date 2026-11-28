<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * After a good reset the person must land on a sign-in page that exists, even
 * when the link carries no surface (every link an admin sends from the admin
 * panel). And odd query strings on the reset pages must not answer with a 500.
 */
class PasswordResetLandingAndInputTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
            'cluster.node_role' => 'admin',
        ]);
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        // gyms.software only counts as the platform host once the admin node is registered.
        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);
    }

    private function gym(string $subdomain = 'flexfitness'): Gym
    {
        return Gym::factory()->create([
            'subdomain' => $subdomain,
            'custom_domain' => null,
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function resetWithoutSurface(User $user, string $origin = 'https://gyms.software', array $extra = []): \Illuminate\Testing\TestResponse
    {
        $token = Password::broker()->createToken($user);

        return $this->post($origin . '/reset-password', array_merge([
            'token' => $token,
            'email' => $user->email,
            'account' => (string) $user->uuid,
            'password' => 'BrandNew#2026x',
            'password_confirmation' => 'BrandNew#2026x',
        ], $extra));
    }

    #[Test]
    public function an_owner_reset_without_a_surface_lands_on_the_gym_sign_in_page(): void
    {
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $this->gym()->id,
            'email' => 'owner.landing@example.test',
        ]);

        $response = $this->resetWithoutSurface($owner);

        $response->assertRedirect('https://gyms.software/gym/login');
        $response->assertSessionHas('status');
        $this->assertTrue(Hash::check('BrandNew#2026x', (string) $owner->fresh()->password));

        $this->get('https://gyms.software/gym/login')->assertOk();
    }

    #[Test]
    public function a_software_admin_reset_without_a_surface_lands_on_the_admin_sign_in_page(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'email' => 'admin.landing@example.test',
        ]);

        $this->resetWithoutSurface($admin)
            ->assertRedirect('https://gyms.software/admin/login');

        $this->assertTrue(Hash::check('BrandNew#2026x', (string) $admin->fresh()->password));
    }

    #[Test]
    public function a_member_reset_without_a_surface_on_the_platform_host_goes_to_their_gym(): void
    {
        $member = User::factory()->member()->create([
            'gym_id' => $this->gym()->id,
            'email' => 'member.landing@example.test',
        ]);

        $this->resetWithoutSurface($member)
            ->assertRedirect('https://flexfitness.gyms.software/member/login');
    }

    #[Test]
    public function a_member_reset_without_a_surface_on_their_gym_host_stays_there(): void
    {
        config(['cluster.node_role' => 'client']);
        $member = User::factory()->member()->create([
            'gym_id' => $this->gym()->id,
            'email' => 'member.landing@example.test',
        ]);

        $this->resetWithoutSurface($member, 'http://flexfitness.gyms.software')
            ->assertRedirect('http://flexfitness.gyms.software/member/login');

        $this->assertTrue(Hash::check('BrandNew#2026x', (string) $member->fresh()->password));
    }

    #[Test]
    public function a_software_admin_reset_finished_on_a_gym_host_goes_to_the_platform_admin_sign_in(): void
    {
        // Admin sign-in does not exist on a gym's host, and the gym sign-in
        // page there cannot sign an admin in.
        config(['cluster.node_role' => 'client']);
        $this->gym();
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'email' => 'admin.gymhost@example.test',
        ]);

        $this->resetWithoutSurface($admin, 'http://flexfitness.gyms.software')
            ->assertRedirect('https://gyms.software/admin/login');

        $this->assertTrue(Hash::check('BrandNew#2026x', (string) $admin->fresh()->password));
    }

    #[Test]
    public function the_reset_page_survives_an_array_email_flashed_back_by_a_refused_post(): void
    {
        $this->withSession(['_old_input' => ['email' => ['someone@example.test']]])
            ->get('/reset-password/abc')
            ->assertOk();

        $this->post('/reset-password', [
            'token' => ['abc'],
            'email' => 'someone@example.test',
            'password' => 'BrandNew#2026x',
            'password_confirmation' => 'BrandNew#2026x',
        ])->assertRedirect()->assertSessionHasErrors('token');
    }

    #[Test]
    public function reset_page_links_with_array_values_do_not_error(): void
    {
        $query = 'email=someone%40example.test&surface=member';

        $this->get('/reset-password/abc?' . $query . '&account[]=x')
            ->assertRedirect(route('password.expired'));
        $this->get('/reset-password/abc?email=someone%40example.test&surface[]=member')
            ->assertRedirect(route('password.expired'));
        $this->get('/reset-password/abc?email[]=someone%40example.test')
            ->assertRedirect(route('password.expired'));

        $this->get('/reset-password-expired?email[]=x&surface[]=y')->assertOk();
        $this->get('/forgot-password?email[]=x&surface[]=y')->assertOk();
    }

    #[Test]
    public function reset_forms_posted_with_array_values_are_refused_without_changing_anything(): void
    {
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $this->gym()->id,
            'email' => 'owner.arrays@example.test',
            'password' => Hash::make('OwnerOld#2026'),
        ]);

        $this->post('/forgot-password', [
            'email' => 'owner.arrays@example.test',
            'surface' => ['member'],
        ])->assertRedirect()->assertSessionHasErrors('surface');

        $this->resetWithoutSurface($owner, 'https://gyms.software', ['account' => [(string) $owner->uuid]])
            ->assertRedirect()->assertSessionHasErrors('account');
        $this->resetWithoutSurface($owner, 'https://gyms.software', ['surface' => ['gym']])
            ->assertRedirect()->assertSessionHasErrors('surface');

        $this->assertTrue(Hash::check('OwnerOld#2026', (string) $owner->fresh()->password));
    }
}
