<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\User;
use App\Services\StripeTerminalSplashScreenService;
use Illuminate\Cache\TaggableStore;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SettingsGymLogoUploadTest extends TestCase
{
    use RefreshDatabase;

    private function fakePngLogo(string $name = 'logo.png'): UploadedFile
    {
        // 1x1 transparent PNG (no GD dependency).
        $png = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/w8AAn8B9p8y3wAAAABJRU5ErkJggg=='
        );

        return UploadedFile::fake()->createWithContent($name, $png);
    }

    #[Test]
    public function gym_owner_can_upload_a_logo_for_their_gym(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $logo = $this->fakePngLogo();

        $response = $this->actingAs($owner)
            ->from('/settings/gym')
            ->put('/settings/gym', [
                'name' => 'Example Gym',
                'email' => 'gym@example.com',
                'address_line_1' => '1 Test Street',
                'city' => 'London',
                'postcode' => 'SW1A 1AA',
                'country' => 'GB',
                'timezone' => 'Europe/London',
                'currency' => 'GBP',
                'locale' => 'en',
                'logo' => $logo,
            ]);

        $response->assertRedirect('/settings/gym');
        $response->assertSessionHas('success');

        $gym->refresh();

        $this->assertNotNull($gym->logo_path);
        Storage::disk('local')->assertExists($gym->logo_path);

        $this->actingAs($owner)
            ->get($gym->logo_url)
            ->assertOk();
    }

    #[Test]
    public function gym_owner_can_remove_their_gym_logo(): void
    {
        Storage::fake('local');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        // First upload a logo.
        $upload = $this->actingAs($owner)
            ->from('/settings/gym')
            ->put('/settings/gym', [
                'name' => 'Example Gym',
                'email' => 'gym@example.com',
                'address_line_1' => '1 Test Street',
                'city' => 'London',
                'postcode' => 'SW1A 1AA',
                'country' => 'GB',
                'timezone' => 'Europe/London',
                'currency' => 'GBP',
                'locale' => 'en',
                'logo' => $this->fakePngLogo(),
            ]);

        $upload->assertSessionHas('success');

        $gym->refresh();
        $this->assertNotNull($gym->logo_path);
        $existingPath = $gym->logo_path;
        Storage::disk('local')->assertExists($existingPath);

        // Then remove it.
        $remove = $this->actingAs($owner)
            ->from('/settings/gym')
            ->put('/settings/gym', [
                'name' => 'Example Gym',
                'email' => 'gym@example.com',
                'address_line_1' => '1 Test Street',
                'city' => 'London',
                'postcode' => 'SW1A 1AA',
                'country' => 'GB',
                'timezone' => 'Europe/London',
                'currency' => 'GBP',
                'locale' => 'en',
                'remove_logo' => 1,
            ]);

        $remove->assertRedirect('/settings/gym');
        $remove->assertSessionHas('success');

        $gym->refresh();
        $this->assertNull($gym->logo_path);
        Storage::disk('local')->assertMissing($existingPath);
    }

    #[Test]
    public function dark_and_light_logos_are_saved_under_the_uploaded_name_with_a_suffix(): void
    {
        Storage::fake('local');

        [$gym, $owner] = $this->gymWithOwner();

        $this->actingAs($owner)
            ->putJson('/settings/gym', $this->gymForm([
                'logo' => $this->fakePngLogo('Flex Logo.png'),
                'logo_light' => $this->fakePngLogo('Flex Logo White.PNG'),
            ]))
            ->assertOk()
            ->assertJsonPath('settings.gym.lightLogoUrl', route('gyms.logo.light', $gym));

        $gym->refresh();

        $this->assertSame("gyms/{$gym->id}/flex-logo-dark.png", $gym->logo_path);
        $this->assertSame("gyms/{$gym->id}/flex-logo-white-light.png", $gym->logo_light_path);
        Storage::disk('local')->assertExists($gym->logo_path);
        Storage::disk('local')->assertExists($gym->logo_light_path);
    }

    #[Test]
    public function a_new_dark_logo_replaces_the_old_file_and_leaves_the_light_one(): void
    {
        Storage::fake('local');

        [$gym, $owner] = $this->gymWithOwner();

        $this->actingAs($owner)->putJson('/settings/gym', $this->gymForm([
            'logo' => $this->fakePngLogo('first.png'),
            'logo_light' => $this->fakePngLogo('white.png'),
        ]))->assertOk();

        $this->actingAs($owner)->putJson('/settings/gym', $this->gymForm([
            'logo' => $this->fakePngLogo('second.png'),
        ]))->assertOk();

        $gym->refresh();

        $this->assertSame("gyms/{$gym->id}/second-dark.png", $gym->logo_path);
        Storage::disk('local')->assertMissing("gyms/{$gym->id}/first-dark.png");
        Storage::disk('local')->assertExists("gyms/{$gym->id}/white-light.png");
        $this->assertSame("gyms/{$gym->id}/white-light.png", $gym->logo_light_path);
    }

    #[Test]
    public function a_new_logo_with_the_same_name_reaches_the_card_readers_and_the_public_link(): void
    {
        Storage::fake('local');

        [$gym, $owner] = $this->gymWithOwner();

        // Settle the gym's details first, so the logo is the only change below.
        $this->actingAs($owner)->putJson('/settings/gym', $this->gymForm())->assertOk();

        $path = "gyms/{$gym->id}/logo-dark.png";
        Storage::disk('local')->put($path, 'old-logo-bytes');
        $gym->forceFill(['logo_path' => $path])->saveQuietly();

        $this->travel(5)->minutes();
        $before = $gym->fresh();

        // The readers' idle screens are redrawn after the request.
        $this->mock(StripeTerminalSplashScreenService::class, function ($mock): void {
            $mock->shouldReceive('applyLogo')->once()->andReturn(0);
        });

        $this->actingAs($owner)->putJson('/settings/gym', $this->gymForm([
            'logo' => $this->fakePngLogo('logo.png'),
        ]))->assertOk();

        $after = $gym->fresh();

        $this->assertSame($path, $after->logo_path);
        $this->assertNotSame('old-logo-bytes', Storage::disk('local')->get($path));
        $this->assertTrue($after->updated_at->greaterThan($before->updated_at));
        $this->assertNotSame($before->public_logo_url, $after->public_logo_url);
    }

    #[Test]
    public function removing_the_light_logo_keeps_the_dark_one(): void
    {
        Storage::fake('local');

        [$gym, $owner] = $this->gymWithOwner();

        $this->actingAs($owner)->putJson('/settings/gym', $this->gymForm([
            'logo' => $this->fakePngLogo('mark.png'),
            'logo_light' => $this->fakePngLogo('mark.png'),
        ]))->assertOk();

        $this->actingAs($owner)->putJson('/settings/gym', $this->gymForm([
            'remove_logo_light' => 1,
        ]))->assertOk();

        $gym->refresh();

        $this->assertNull($gym->logo_light_path);
        Storage::disk('local')->assertMissing("gyms/{$gym->id}/mark-light.png");
        $this->assertSame("gyms/{$gym->id}/mark-dark.png", $gym->logo_path);
        Storage::disk('local')->assertExists($gym->logo_path);
    }

    #[Test]
    public function the_logo_for_dark_backgrounds_falls_back_to_the_main_logo(): void
    {
        Storage::fake('local');

        [$gym] = $this->gymWithOwner();
        Storage::disk('local')->put("gyms/{$gym->id}/logo.png", 'main-logo-bytes');
        $gym->forceFill(['logo_path' => "gyms/{$gym->id}/logo.png"])->save();

        $this->assertSame($gym->public_logo_url, $gym->public_light_logo_url);
        $this->assertSame($gym->logo_url, $gym->light_logo_url);

        $this->get(route('gyms.logo.light.public', $gym))
            ->assertOk()
            ->assertStreamedContent('main-logo-bytes');

        Storage::disk('local')->put("gyms/{$gym->id}/logo-light.png", 'light-logo-bytes');
        $gym->forceFill(['logo_light_path' => "gyms/{$gym->id}/logo-light.png"])->save();

        $this->assertStringContainsString('/public-logo-light', (string) $gym->fresh()->public_light_logo_url);
        $this->get(route('gyms.logo.light.public', $gym))
            ->assertOk()
            ->assertStreamedContent('light-logo-bytes');
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymWithOwner(): array
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function gymForm(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Example Gym',
            'email' => 'gym@example.com',
            'address_line_1' => '1 Test Street',
            'city' => 'London',
            'postcode' => 'SW1A 1AA',
            'country' => 'GB',
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'locale' => 'en',
        ], $overrides);
    }

    #[Test]
    public function gym_owner_can_update_timezone_and_dashboard_cache_is_cleared(): void
    {
        $gym = Gym::factory()->create([
            'timezone' => 'Europe/London',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $cacheKey = "dashboard_stats_{$gym->id}";
        $store = Cache::getStore();
        if ($store instanceof TaggableStore) {
            Cache::tags(['reporting', 'dashboard'])->put($cacheKey, ['cached' => true], 300);
        } else {
            Cache::put($cacheKey, ['cached' => true], 300);
        }

        $response = $this->actingAs($owner)
            ->from('/settings/gym')
            ->put('/settings/gym', [
                'name' => 'Example Gym',
                'email' => 'gym@example.com',
                'address_line_1' => '1 Test Street',
                'city' => 'London',
                'postcode' => 'SW1A 1AA',
                'country' => 'GB',
                'timezone' => 'America/Los_Angeles',
                'currency' => 'GBP',
                'locale' => 'en',
            ]);

        $response->assertRedirect('/settings/gym');
        $response->assertSessionHas('success');

        $gym->refresh();
        $this->assertSame('America/Los_Angeles', $gym->timezone);
        $this->assertSame('America/Los_Angeles', config('app.timezone'));

        if ($store instanceof TaggableStore) {
            $this->assertNull(Cache::tags(['reporting', 'dashboard'])->get($cacheKey));
        } else {
            $this->assertNull(Cache::get($cacheKey));
        }
    }
}
