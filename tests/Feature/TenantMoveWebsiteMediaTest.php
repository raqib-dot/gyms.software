<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Services\CloudflareSaasService;
use App\Services\TenantFileTransferService;
use App\Services\TenantMigrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym's public website files live in a folder named after its id on its
 * node (storage/app/public/website/<id>/), and the website settings name them
 * there, often by a full URL on the node's own host. Moves left the folder
 * behind: when Flex Fitness Gym moved from node 9 onto the admin node, its
 * social image and favicons answered 404, and its hero picture still loaded
 * from node 9. A move now carries the folder into the gym's own folder on the
 * target and points the settings at the copies.
 */
class TenantMoveWebsiteMediaTest extends TestCase
{
    use RefreshDatabase;

    private const OLD_NODE = 'https://man-flexfitness.gyms.software';

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        Storage::fake('public');
    }

    #[Test]
    public function the_source_sends_everything_in_the_gyms_website_folder_in_pages(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $folder = 'website/'.$gym->id;
        Storage::disk('public')->put($folder.'/library/upload-01.png', 'hero-bytes');
        Storage::disk('public')->put($folder.'/branding/20260925/favicon-16x16.png', 'icon-bytes');
        Storage::disk('public')->put($folder.'/branding/20260925/site.webmanifest', '{}');

        // Another gym's folder stays where it is.
        $other = Gym::factory()->create();
        Storage::disk('public')->put('website/'.$other->id.'/library/theirs.png', 'theirs');

        $page = $this->postJson('/api/internal/tenants/export-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'website_media',
        ])->assertOk()->json();

        $this->assertTrue($page['success']);
        $this->assertSame([
            $folder.'/branding/20260925/favicon-16x16.png',
            $folder.'/branding/20260925/site.webmanifest',
            $folder.'/library/upload-01.png',
        ], array_column($page['files'], 'path'));
        $this->assertSame(['public'], array_values(array_unique(array_column($page['files'], 'disk'))));
        $this->assertSame('hero-bytes', base64_decode($page['files'][2]['data']));
        $this->assertSame(sha1('hero-bytes'), $page['files'][2]['sha1']);
        $this->assertNull($page['next_after_id']);

        // A budget smaller than one file still sends one file per page, and
        // every page starts after the last.
        $service = app(TenantFileTransferService::class);
        $paths = [];
        $afterId = 0;
        do {
            $page = $service->exportPage($gym, 'website_media', $afterId, 1);
            $paths = array_merge($paths, array_column($page['files'], 'path'));
            $this->assertTrue($page['next_after_id'] === null || $page['next_after_id'] > $afterId);
            $afterId = (int) $page['next_after_id'];
        } while ($page['next_after_id'] !== null);
        $this->assertCount(3, $paths);
        $this->assertSame([], $service->exportPage(Gym::factory()->create(), 'website_media', 0)['files']);
    }

    #[Test]
    public function the_target_puts_the_files_in_the_gyms_own_folder_and_points_the_website_settings_at_them(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $old = (int) $gym->id + 1000;
        $new = (int) $gym->id;
        $this->setSettings($gym, $this->flexSettings($old));

        foreach ([1, 2] as $run) {
            $result = $this->postJson('/api/internal/tenants/import-files', [
                'gym_uuid' => $gym->uuid,
                'kind' => 'website_media',
                'entries' => $this->flexEntries($old),
            ])->assertOk()->json();

            $this->assertSame(5, $result['copied'], "run {$run}");
            $this->assertSame([], $result['failed'], "run {$run}");

            if ($run === 1) {
                $this->assertEqualsCanonicalizing([
                    'website.seo.image',
                    'website.seo.favicon_path',
                    'website.media.library.0.path',
                    'website.media.library.0.preview_url',
                    'website.images.home.hero.path',
                    'website.images.home.hero.url',
                    'website.custom_sections.0.html',
                ], $result['settings_changed']);
            } else {
                // Already pointed at the copies, which are already in place.
                $this->assertSame([], $result['settings_changed']);
                $this->assertSame(['in_place'], array_values(array_unique(array_column($result['files'], 'action'))));
            }
        }

        $disk = Storage::disk('public');
        $this->assertSame('hero-bytes', $disk->get("website/{$new}/library/upload-01.png"));
        $this->assertSame('og-bytes', $disk->get("website/{$new}/seo/flex-og.jpg"));
        $this->assertSame('icon-bytes', $disk->get("website/{$new}/branding/20260925/favicon-16x16.png"));
        $this->assertSame('home-bytes', $disk->get("website/{$new}/home-hero.jpg"));
        $this->assertSame([], $disk->allFiles("website/{$old}"));

        // The manifest names the favicons in the new folder.
        $manifest = json_decode($disk->get("website/{$new}/branding/20260925/site.webmanifest"), true);
        $this->assertSame('Flex Fitness Gym', $manifest['name']);
        $this->assertSame("/storage/website/{$new}/branding/20260925/favicon-192x192.png", $manifest['icons'][0]['src']);

        $settings = $gym->fresh()->settings;
        $this->assertSame("/storage/website/{$new}/seo/flex-og.jpg", data_get($settings, 'website.seo.image'));
        $this->assertSame('Flex Fitness Gym in Birmingham', data_get($settings, 'website.seo.image_alt'));
        $this->assertSame("/storage/website/{$new}/branding/20260925", data_get($settings, 'website.seo.favicon_path'));
        $this->assertSame("website/{$new}/library/upload-01.png", data_get($settings, 'website.media.library.0.path'));
        $this->assertSame("/storage/website/{$new}/library/upload-01.png", data_get($settings, 'website.media.library.0.preview_url'));
        $this->assertSame("website/{$new}/home-hero.jpg", data_get($settings, 'website.images.home.hero.path'));
        $this->assertSame("/storage/website/{$new}/home-hero.jpg", data_get($settings, 'website.images.home.hero.url'));
        $this->assertSame(
            "<p>Our floor</p><img src=\"/storage/website/{$new}/library/upload-01.png\" alt=\"\">",
            data_get($settings, 'website.custom_sections.0.html')
        );

        // A file the source did not have keeps the address it had, and nothing
        // outside the website settings changes.
        $this->assertSame("website/{$old}/library/upload-02.png", data_get($settings, 'website.media.library.1.path'));
        $this->assertSame(self::OLD_NODE."/storage/website/{$old}/library/upload-02.png", data_get($settings, 'website.media.library.1.preview_url'));
        $this->assertSame('/storage/website/77/shared.png', data_get($settings, 'website.content.home.badge'));
        $this->assertSame("website/{$old}/library/upload-01.png", data_get($settings, 'notes.old_path'));
        $this->assertSame('upload-01', $settings['website']['media']['assignments']['home.hero.primary']['asset_id']);
    }

    #[Test]
    public function the_target_never_writes_over_a_different_website_file_with_the_same_name(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $old = (int) $gym->id + 1000;
        $new = (int) $gym->id;
        $this->setSettings($gym, $this->flexSettings($old));
        Storage::disk('public')->put("website/{$new}/home-hero.jpg", 'a-newer-upload');

        $result = $this->postJson('/api/internal/tenants/import-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'website_media',
            'entries' => [$this->entry("website/{$old}/home-hero.jpg", 'home-bytes')],
        ])->assertOk()->json();

        $this->assertSame(1, $result['copied']);
        $moved = "website/{$new}/home-hero-".substr(sha1('home-bytes'), 0, 12).'.jpg';
        $this->assertSame($moved, $result['files'][0]['destination']);
        $this->assertSame('a-newer-upload', Storage::disk('public')->get("website/{$new}/home-hero.jpg"));
        $this->assertSame('home-bytes', Storage::disk('public')->get($moved));
        $this->assertSame($moved, data_get($gym->fresh()->settings, 'website.images.home.hero.path'));
        $this->assertSame('/storage/'.$moved, data_get($gym->fresh()->settings, 'website.images.home.hero.url'));
    }

    #[Test]
    public function the_target_turns_down_files_that_are_not_website_files(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $damaged = $this->entry('website/5/library/a.png', 'real-bytes');
        $damaged['sha1'] = sha1('something else');

        $result = $this->postJson('/api/internal/tenants/import-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'website_media',
            'entries' => [
                $damaged,
                $this->entry('gyms/5/logo.png', 'real-bytes'),
                $this->entry('website/abc/a.png', 'real-bytes'),
                $this->entry('website/5/../../../.env', 'real-bytes'),
            ],
        ])->assertOk()->json();

        $this->assertSame(0, $result['copied']);
        $this->assertSame([
            'The file did not arrive intact.',
            "The file is not in a gym's website folder.",
            "The file is not in a gym's website folder.",
            'The file path is not valid.',
        ], array_column($result['failed'], 'reason'));
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    #[Test]
    public function a_dry_run_on_the_target_writes_nothing_and_says_what_would_change(): void
    {
        $this->withoutMiddleware(ValidateInternalApiRequest::class);

        $gym = Gym::factory()->create();
        $old = (int) $gym->id + 1000;
        $new = (int) $gym->id;
        $settings = $this->flexSettings($old);
        $this->setSettings($gym, $settings);

        $result = $this->postJson('/api/internal/tenants/import-files', [
            'gym_uuid' => $gym->uuid,
            'kind' => 'website_media',
            'entries' => $this->flexEntries($old),
            'dry_run' => true,
        ])->assertOk()->json();

        $this->assertSame(5, $result['copied']);
        $this->assertSame(['copy'], array_values(array_unique(array_column($result['files'], 'action'))));
        $this->assertContains("website/{$new}/seo/flex-og.jpg", array_column($result['files'], 'destination'));
        $this->assertContains('website.seo.favicon_path', $result['settings_changed']);
        $this->assertContains('website.media.library.0.preview_url', $result['settings_changed']);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertEquals($settings, $gym->fresh()->settings);
    }

    #[Test]
    public function a_gym_moving_from_a_client_node_onto_the_admin_node_brings_its_website_files(): void
    {
        [$admin, $source] = $this->cluster();
        $gym = Gym::factory()->create(['server_node_id' => null]);
        $old = 1;
        $this->setSettings($gym, $this->flexSettings($old));
        $this->fakeNodes(source: $source, sourceEntries: $this->flexEntries($old));

        $result = app(TenantMigrationService::class)->copyGymFiles($gym, $source, $admin);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(['sent' => 5, 'copied' => 5, 'missing_on_source' => 0], $result['counts']['website_media']);
        $this->assertContains('website.seo.image', $result['settings_changed']);

        $new = (int) $gym->id;
        $this->assertSame('og-bytes', Storage::disk('public')->get("website/{$new}/seo/flex-og.jpg"));
        $settings = $gym->fresh()->settings;
        $this->assertSame("/storage/website/{$new}/library/upload-01.png", data_get($settings, 'website.media.library.0.preview_url'));
        $this->assertSame("/storage/website/{$new}/branding/20260925", data_get($settings, 'website.seo.favicon_path'));
        $this->assertStringNotContainsString(self::OLD_NODE.'/storage/website/'.$old.'/library/upload-01', json_encode($settings));
    }

    #[Test]
    public function a_gym_moving_off_the_admin_node_sends_its_website_folder_with_the_move(): void
    {
        [, $target] = $this->cluster();
        $gym = Gym::factory()->create(['subdomain' => 'ironworks', 'server_node_id' => null]);
        $folder = 'website/'.$gym->id;
        Storage::disk('public')->put($folder.'/library/upload-01.png', 'hero-bytes');
        Storage::disk('public')->put($folder.'/seo/og.jpg', 'og-bytes');

        $this->fakeNodes(target: $target);

        $result = app(TenantMigrationService::class)->migrate($gym, $target, false);

        $this->assertTrue($result['success'], $result['message'] ?? '');
        Http::assertSent(fn (Request $request): bool => str_ends_with(strtok($request->url(), '?'), '/tenants/import-files')
            && $request['kind'] === 'website_media'
            && ! isset($request['dry_run'])
            && array_column($request['entries'], 'path') === [$folder.'/library/upload-01.png', $folder.'/seo/og.jpg']
            && base64_decode($request['entries'][0]['data']) === 'hero-bytes');

        $migration = TenantMigration::query()->findOrFail($result['migration_id']);
        $this->assertSame(['sent' => 2, 'copied' => 2, 'missing_on_source' => 0], $migration->metadata['file_transfer']['counts']['website_media']);
        $this->assertSame(['website.seo.image'], $migration->metadata['file_transfer']['settings_changed']);
    }

    #[Test]
    public function a_gym_moving_between_client_nodes_has_its_website_files_passed_on_unchanged(): void
    {
        [, $source] = $this->cluster();
        $target = $this->node('client-target', false);
        $gym = Gym::factory()->create(['server_node_id' => $source->id]);
        $entries = $this->flexEntries(4);
        $this->fakeNodes(source: $source, sourceEntries: $entries, target: $target);

        $result = app(TenantMigrationService::class)->copyGymFiles($gym, $source, $target);

        $this->assertTrue($result['success'], $result['message']);
        $this->assertSame(5, $result['counts']['website_media']['copied']);
        Http::assertSent(fn (Request $request): bool => str_starts_with($request->url(), $target->url)
            && str_ends_with(strtok($request->url(), '?'), '/tenants/import-files')
            && $request['kind'] === 'website_media'
            && $request['entries'] === $entries);
        $this->assertSame(['website.seo.image'], $result['settings_changed']);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    #[Test]
    public function a_node_on_an_older_version_stops_the_copy_with_a_plain_reason(): void
    {
        [$admin, $source] = $this->cluster();
        $gym = Gym::factory()->create(['server_node_id' => null]);

        Http::fake(fn (Request $request) => $request['kind'] === 'website_media'
            ? Http::response(['message' => 'The selected kind is invalid.', 'errors' => ['kind' => ['The selected kind is invalid.']]], 422)
            : Http::response(['success' => true, 'files' => [], 'missing' => 0, 'next_after_id' => null]));

        $result = app(TenantMigrationService::class)->copyGymFiles($gym, $source, $admin);

        $this->assertFalse($result['success']);
        $this->assertStringContainsString('website pictures and icons', $result['message']);
        $this->assertStringContainsString('The source node runs an older version', $result['message']);
    }

    /**
     * The gym's settings as Flex Fitness Gym had them on node 9: library URLs
     * on the node's host, the social image and favicons as /storage URLs.
     *
     * @return array<string,mixed>
     */
    private function flexSettings(int $gymId): array
    {
        $node = self::OLD_NODE;

        return [
            'pos' => ['receipt' => ['logo_path' => 'gyms/5/pos/receipt-logo/logo.png']],
            'notes' => ['old_path' => "website/{$gymId}/library/upload-01.png"],
            'website' => [
                'status' => 'published',
                'seo' => [
                    'image' => "/storage/website/{$gymId}/seo/flex-og.jpg",
                    'image_alt' => 'Flex Fitness Gym in Birmingham',
                    'favicon_path' => "/storage/website/{$gymId}/branding/20260925",
                ],
                'content' => ['home' => ['badge' => '/storage/website/77/shared.png']],
                'media' => [
                    'library' => [
                        [
                            'id' => 'upload-01',
                            'source' => 'upload',
                            'path' => "website/{$gymId}/library/upload-01.png",
                            'preview_url' => "{$node}/storage/website/{$gymId}/library/upload-01.png",
                        ],
                        [
                            'id' => 'upload-02',
                            'source' => 'upload',
                            'path' => "website/{$gymId}/library/upload-02.png",
                            'preview_url' => "{$node}/storage/website/{$gymId}/library/upload-02.png",
                        ],
                    ],
                    'assignments' => ['home.hero.primary' => ['source' => 'library', 'asset_id' => 'upload-01']],
                ],
                'images' => [
                    'home' => ['hero' => [
                        'path' => "website/{$gymId}/home-hero.jpg",
                        'url' => "{$node}/storage/website/{$gymId}/home-hero.jpg",
                    ]],
                ],
                'custom_sections' => [
                    ['html' => "<p>Our floor</p><img src=\"{$node}/storage/website/{$gymId}/library/upload-01.png\" alt=\"\">"],
                ],
            ],
        ];
    }

    /**
     * The files of that folder as the source sends them. upload-02.png is
     * not among them: node 9 had lost it.
     *
     * @return list<array<string,string>>
     */
    private function flexEntries(int $gymId): array
    {
        $manifest = json_encode([
            'name' => 'Flex Fitness Gym',
            'icons' => [['src' => "/storage/website/{$gymId}/branding/20260925/favicon-192x192.png", 'sizes' => '192x192']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return [
            $this->entry("website/{$gymId}/branding/20260925/favicon-16x16.png", 'icon-bytes'),
            $this->entry("website/{$gymId}/branding/20260925/site.webmanifest", $manifest),
            $this->entry("website/{$gymId}/home-hero.jpg", 'home-bytes'),
            $this->entry("website/{$gymId}/library/upload-01.png", 'hero-bytes'),
            $this->entry("website/{$gymId}/seo/flex-og.jpg", 'og-bytes'),
        ];
    }

    /**
     * @return array<string,string>
     */
    private function entry(string $path, string $bytes): array
    {
        return ['disk' => 'public', 'path' => $path, 'sha1' => sha1($bytes), 'data' => base64_encode($bytes)];
    }

    /**
     * @param  array<string,mixed>  $settings
     */
    private function setSettings(Gym $gym, array $settings): void
    {
        DB::table('gyms')->where('id', $gym->id)->update(['settings' => json_encode($settings)]);
    }

    /**
     * This test runs as the admin node, with one client node.
     *
     * @return array{0: ServerNode, 1: ServerNode}
     */
    private function cluster(): array
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('tenancy.mode', 'single_db');

        $admin = $this->node('admin-01', true);
        $client = $this->node('man-flexfitness', false);
        config()->set('cluster.node_id', (string) $admin->uuid);
        config()->set('cluster.admin_node_uuid', (string) $admin->uuid);

        $cloudflare = Mockery::mock(CloudflareSaasService::class);
        $cloudflare->shouldReceive('baseDomain')->andReturn('gyms.software');
        $cloudflare->shouldReceive('isEnabled')->andReturnFalse();
        $this->app->instance(CloudflareSaasService::class, $cloudflare);

        return [$admin, $client];
    }

    /**
     * The source sends $sourceEntries as its website files (no other files),
     * and the target takes every file it is sent, naming one changed setting.
     *
     * @param  list<array<string,string>>  $sourceEntries
     */
    private function fakeNodes(?ServerNode $source = null, array $sourceEntries = [], ?ServerNode $target = null): void
    {
        Http::fake(function (Request $request) use ($source, $sourceEntries, $target) {
            $url = strtok($request->url(), '?');

            if (str_ends_with($url, '/api/internal/stats')) {
                return Http::response(['success' => true, 'stats' => ['version' => 4, 'shell_exec_available' => true]]);
            }

            if ($source !== null && str_starts_with($url, $source->url) && str_ends_with($url, '/tenants/export-files')) {
                $files = $request['kind'] === 'website_media' ? $sourceEntries : [];

                return Http::response(['success' => true, 'kind' => $request['kind'], 'files' => $files, 'missing' => 0, 'next_after_id' => null]);
            }

            if ($target !== null && str_starts_with($url, $target->url) && str_ends_with($url, '/tenants/import-files')) {
                $entries = (array) $request['entries'];
                $website = $request['kind'] === 'website_media';

                return Http::response([
                    'success' => true,
                    'kind' => $request['kind'],
                    'copied' => count($entries),
                    'failed' => [],
                    'files' => $website ? array_map(fn (array $entry): array => [
                        'path' => $entry['path'],
                        'destination' => $entry['path'],
                        'action' => 'copy',
                    ], $entries) : [],
                    'settings_changed' => $website ? ['website.seo.image'] : [],
                ]);
            }

            return Http::response(['success' => true]);
        });
    }

    private function node(string $name, bool $isAdmin): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => 'https://'.$name.'.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt($name.'-token'),
            'api_token_encrypted' => encrypt($name.'-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => $isAdmin,
        ]);
    }
}
