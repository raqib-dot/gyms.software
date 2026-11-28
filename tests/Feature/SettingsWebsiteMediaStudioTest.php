<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\Fluent\AssertableJson;
use Tests\TestCase;

class SettingsWebsiteMediaStudioTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'admin',
            'app.url' => 'https://gyms.software',
        ]);
    }

    public function test_owner_can_fetch_catalog_and_library_payloads_for_media_studio(): void
    {
        $owner = $this->createOwnerWithWebsitePackage();

        $catalogResponse = $this->actingAs($owner)
            ->getJson(route('settings.website.media.catalog', [
                'template_key' => 'strength',
                'slot_id' => 'home.hero.primary',
            ]));

        $catalogResponse
            ->assertOk()
            ->assertJson(fn (AssertableJson $json) => $json
                ->where('slot.id', 'home.hero.primary')
                ->where('template_key', 'strength')
                ->has('assets')
                ->has('recommended')
                ->has('recommended.0')
            );

        $libraryResponse = $this->actingAs($owner)
            ->getJson(route('settings.website.media.library'));

        $libraryResponse
            ->assertOk()
            ->assertExactJson([
                'assets' => [],
            ]);
    }

    public function test_owner_can_stage_website_media_upload_and_receive_preview_metadata(): void
    {
        Storage::fake('public');

        $owner = $this->createOwnerWithWebsitePackage();

        $response = $this->actingAs($owner)
            ->postJson(route('settings.website.media.stage'), [
                'file' => $this->fakeLandscapePng('hero-shot.png'),
            ]);

        $response
            ->assertCreated()
            ->assertJson(fn (AssertableJson $json) => $json
                ->hasAll([
                    'token',
                    'preview_url',
                    'original_name',
                    'mime_type',
                    'width',
                    'height',
                    'orientation',
                ])
                ->where('original_name', 'hero-shot.png')
                ->where('orientation', 'landscape')
                ->etc()
            );

        $stagedFiles = Storage::disk('public')->allFiles("website/{$owner->gym_id}/staged");

        $this->assertNotEmpty($stagedFiles);
        $this->assertEmpty((array) data_get($owner->fresh()->gym->fresh()->settings, 'website.media.library', []));
    }

    public function test_final_save_promotes_staged_media_into_reusable_gym_library(): void
    {
        Storage::fake('public');

        $owner = $this->createOwnerWithWebsitePackage();

        $stageResponse = $this->actingAs($owner)
            ->postJson(route('settings.website.media.stage'), [
                'file' => $this->fakeLandscapePng('club-shot.png'),
            ]);

        $token = (string) $stageResponse->json('token');

        $response = $this->actingAs($owner)
            ->put(route('settings.website.update'), [
                'status' => 'draft',
                'template_key' => 'strength',
                'media' => [
                    'promote_tokens' => [$token],
                ],
            ]);

        $response
            ->assertRedirect(route('settings.website'))
            ->assertSessionHas('success');

        $gym = $owner->fresh()->gym->fresh();
        $library = (array) data_get($gym->settings, 'website.media.library', []);

        $this->assertCount(1, $library);
        $this->assertSame('club-shot.png', data_get($library, '0.original_name'));
        $this->assertSame('landscape', data_get($library, '0.orientation'));
        $this->assertStringStartsWith("website/{$gym->id}/library/", (string) data_get($library, '0.path'));

        Storage::disk('public')->assertExists((string) data_get($library, '0.path'));
        $this->assertCount(0, Storage::disk('public')->allFiles("website/{$gym->id}/staged"));
    }

    private function fakeLandscapePng(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAIAAAABCAIAAAB7QOjdAAAADElEQVR4nGP8zwACAAYIAQFazwZIAAAAAElFTkSuQmCC', true)
        );
    }

    private function createOwnerWithWebsitePackage(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-website-media',
            'name' => 'Website Media Package',
            'description' => 'Website package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 29.99,
            'billing_period' => 'monthly',
            'features' => [
                'website_enabled' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
    }
}
