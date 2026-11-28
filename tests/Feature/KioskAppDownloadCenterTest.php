<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskAppRelease;
use App\Models\KioskLink;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class KioskAppDownloadCenterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutVite();

        // Every test in here stores an APK, so the disk is faked once up front
        // rather than per test — otherwise the real storage directory collects
        // a few junk files on every run.
        Storage::fake(KioskAppRelease::STORAGE_DISK);

        config([
            'app.soft_maintenance_mode' => false,
            'cluster.node_role' => 'admin',
        ]);
    }

    #[Test]
    public function owner_sidebar_links_to_the_app_download_from_the_terminals_section(): void
    {
        $owner = $this->gymOwner($this->gymWithKiosk());

        $response = $this->actingAs($owner)->get('/settings/gym');

        $response->assertOk();

        $nav = $this->ownerSidebarNav($response->getContent());
        $terminals = collect($nav)->firstWhere('key', 'terminals');

        $this->assertNotNull($terminals, 'The owner sidebar has no Terminals section.');
        $this->assertSame('Terminals', $terminals['label']);
        $this->assertSame(
            [route('settings.kiosk.links.index'), route('kiosk-app.index')],
            array_map(static fn (array $item): string => $item['href'], $terminals['items'])
        );
    }

    #[Test]
    public function the_sidebar_hides_terminals_from_a_gym_without_the_kiosk_feature(): void
    {
        $owner = $this->gymOwner($this->gymWithoutKiosk());

        $response = $this->actingAs($owner)->get('/settings/gym');

        $response->assertOk();

        $nav = $this->ownerSidebarNav($response->getContent());

        $this->assertNull(collect($nav)->firstWhere('key', 'terminals'));
    }

    #[Test]
    public function the_page_offers_the_newest_published_build_for_each_terminal_type(): void
    {
        $owner = $this->gymOwner($this->gymWithKiosk());

        $old = $this->release(KioskLink::TYPE_CHECK_IN, '1.0.0', 1);
        $current = $this->release(KioskLink::TYPE_CHECK_IN, '1.2.0', 5, [
            'release_notes' => 'Faster sign-in.',
            'min_android_version' => '5.0',
        ]);
        $unpublished = $this->release(KioskLink::TYPE_CHECK_IN, '2.0.0', 9, ['is_published' => false]);
        $registration = $this->release(KioskLink::TYPE_REGISTRATION, '1.1.0', 3);

        $response = $this->actingAs($owner)->get(route('kiosk-app.index'));

        $response->assertOk();

        $payload = $this->downloadsPayload($response->getContent());
        $uuids = array_column($payload['releases'], 'uuid');

        $this->assertSame([$current->uuid, $registration->uuid], $uuids);
        $this->assertNotContains($old->uuid, $uuids);
        $this->assertNotContains($unpublished->uuid, $uuids);

        $checkIn = $payload['releases'][0];
        $this->assertSame('Check In', $checkIn['appName']);
        $this->assertSame('1.2.0', $checkIn['versionName']);
        $this->assertSame('Faster sign-in.', $checkIn['releaseNotes']);
        $this->assertSame('5.0', $checkIn['minAndroidVersion']);
        $this->assertSame(route('kiosk-app.download', ['release' => $current->uuid]), $checkIn['downloadUrl']);
    }

    #[Test]
    public function an_owner_downloads_the_apk_under_a_versioned_file_name(): void
    {
        $owner = $this->gymOwner($this->gymWithKiosk());
        $release = $this->release(KioskLink::TYPE_CHECK_IN, '1.2.0', 5);

        $response = $this->actingAs($owner)->get(route('kiosk-app.download', ['release' => $release->uuid]));

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.android.package-archive');
        $this->assertStringContainsString(
            'gym-kiosk-checkin-1.2.0.apk',
            (string) $response->headers->get('content-disposition')
        );
    }

    /**
     * A gym on a client node has no APKs of its own — the bytes are relayed
     * from the admin node. That path returns a different response class from
     * the admin one, and returning it from a method typed to the admin class
     * threw a TypeError in production while every admin-node test passed.
     */
    #[Test]
    public function a_gym_on_a_client_node_downloads_through_the_admin_node(): void
    {
        $release = $this->release(KioskLink::TYPE_CHECK_IN, '1.2.0', 5);
        $owner = $this->gymOwner($this->gymWithKiosk());
        $payload = app(\App\Services\KioskAppReleaseService::class)->serialize($release);

        $this->actAsClientNode();

        // The cluster signing middleware appends a nonce query string to every
        // URL, so these patterns need trailing wildcards — and the download
        // pattern must come first or the catalogue one swallows it.
        Http::fake([
            '*/api/internal/kiosk/app-releases/*/download*' => Http::response('apk-bytes-from-admin'),
            '*/api/internal/kiosk/app-releases*' => Http::response(['success' => true, 'releases' => [$payload]]),
        ]);

        $response = $this->actingAs($owner)->get(route('kiosk-app.download', ['release' => $release->uuid]));

        $response->assertOk();
        $this->assertStringContainsString(
            'gym-kiosk-checkin-1.2.0.apk',
            (string) $response->headers->get('content-disposition')
        );
    }

    #[Test]
    public function an_unpublished_build_cannot_be_downloaded(): void
    {
        $owner = $this->gymOwner($this->gymWithKiosk());
        $release = $this->release(KioskLink::TYPE_CHECK_IN, '2.0.0', 9, ['is_published' => false]);

        $this->actingAs($owner)
            ->get(route('kiosk-app.download', ['release' => $release->uuid]))
            ->assertNotFound();
    }

    #[Test]
    public function a_gym_without_the_kiosk_feature_cannot_open_the_page(): void
    {
        $owner = $this->gymOwner($this->gymWithoutKiosk());

        $this->actingAs($owner)
            ->get(route('kiosk-app.index'))
            ->assertRedirect(route('settings.billing'));
    }

    #[Test]
    public function a_software_admin_uploads_a_build_and_publishes_it(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['approved_at' => now()]);

        $this->actingAs($admin)->post(route('admin.kiosk-app.store'), [
            'terminal_type' => KioskLink::TYPE_CHECK_IN,
            'version_name' => '1.3.0',
            'version_code' => 7,
            'release_notes' => 'Handles a flaky scanner.',
            'min_android_version' => '5.0',
            'apk' => UploadedFile::fake()->create(
                'app-checkin-release.apk',
                120,
                'application/vnd.android.package-archive'
            ),
        ])->assertRedirect();

        $release = KioskAppRelease::query()->firstOrFail();

        $this->assertSame(KioskLink::TYPE_CHECK_IN, $release->terminal_type);
        $this->assertSame(7, $release->version_code);
        $this->assertFalse($release->is_published, 'A fresh upload should stay hidden until it is published.');
        Storage::disk(KioskAppRelease::STORAGE_DISK)->assertExists($release->file_path);

        // A hidden build is invisible to gyms.
        $owner = $this->gymOwner($this->gymWithKiosk());
        $payload = $this->downloadsPayload(
            $this->actingAs($owner)->get(route('kiosk-app.index'))->getContent()
        );
        $this->assertSame([], $payload['releases']);

        $this->actingAs($admin)
            ->post(route('admin.kiosk-app.publish', $release), ['publish' => 1])
            ->assertRedirect();

        $this->assertTrue($release->fresh()->is_published);

        // The admin page itself renders the build it now holds.
        $adminPage = $this->actingAs($admin)->get(route('admin.kiosk-app.index'));
        $adminPage->assertOk();
        $adminPage->assertSee('Kiosk App');
        $adminPage->assertSee('1.3.0');
        $adminPage->assertSee('Published');

        $payload = $this->downloadsPayload(
            $this->actingAs($owner)->get(route('kiosk-app.index'))->getContent()
        );
        $this->assertSame([$release->uuid], array_column($payload['releases'], 'uuid'));
    }

    #[Test]
    public function the_same_version_code_cannot_be_uploaded_twice_for_one_terminal_type(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['approved_at' => now()]);
        $this->release(KioskLink::TYPE_CHECK_IN, '1.2.0', 5);

        $this->actingAs($admin)->post(route('admin.kiosk-app.store'), [
            'terminal_type' => KioskLink::TYPE_CHECK_IN,
            'version_name' => '1.2.1',
            'version_code' => 5,
            'apk' => UploadedFile::fake()->create(
                'app-checkin-release.apk',
                120,
                'application/vnd.android.package-archive'
            ),
        ])->assertSessionHasErrors('version_code');

        $this->assertSame(1, KioskAppRelease::query()->count());
    }

    #[Test]
    public function a_gym_owner_cannot_reach_the_admin_upload_page(): void
    {
        $owner = $this->gymOwner($this->gymWithKiosk());

        $this->actingAs($owner)
            ->get(route('admin.kiosk-app.index'))
            ->assertForbidden();
    }

    private function gymWithKiosk(): Gym
    {
        return $this->gymWithFeatures(['kiosk' => true, 'kiosk_signin_register_enabled' => true]);
    }

    private function gymWithoutKiosk(): Gym
    {
        return $this->gymWithFeatures(['kiosk' => false, 'reports_enabled' => true]);
    }

    /**
     * @param  array<string, bool>  $features
     */
    private function gymWithFeatures(array $features): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Downloads test package',
            'description' => 'Package used to verify the kiosk app downloads page',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => [],
        ]);

        return Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
        ]);
    }

    /**
     * Make this node a client node with a registered admin peer, so cluster
     * calls resolve the way they do on a real gym-hosting node.
     */
    private function actAsClientNode(): void
    {
        $clientUuid = (string) Str::uuid();

        ServerNode::query()->create([
            'uuid' => $clientUuid,
            'name' => 'Test client node',
            'url' => 'https://client.test',
            'api_token_hash' => hash('sha256', 'client-node-token'),
            'api_token_encrypted' => encrypt('client-node-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Test admin node',
            'url' => 'https://admin.test',
            'api_token_hash' => hash('sha256', 'admin-node-token'),
            'api_token_encrypted' => encrypt('admin-node-token'),
            'is_admin_node' => true,
            'status' => 'active',
        ]);

        config([
            'cluster.node_role' => 'client',
            'cluster.node_id' => $clientUuid,
            'cluster.admin_node_uuid' => '',
        ]);
    }

    private function gymOwner(Gym $gym): User
    {
        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function release(string $type, string $versionName, int $versionCode, array $attributes = []): KioskAppRelease
    {
        $path = KioskAppRelease::STORAGE_DIRECTORY.'/'.Str::random(16).'.apk';
        Storage::disk(KioskAppRelease::STORAGE_DISK)->put($path, 'fake-apk-bytes');

        return KioskAppRelease::create([
            'terminal_type' => $type,
            'version_name' => $versionName,
            'version_code' => $versionCode,
            'file_path' => $path,
            'file_name' => 'app-release.apk',
            'file_size' => 8_400_000,
            'file_hash' => hash('sha256', $versionName),
            'is_published' => true,
            'published_at' => now(),
            ...$attributes,
        ]);
    }

    /**
     * @return array{releases: list<array<string, mixed>>, routes: array<string, string>}
     */
    private function downloadsPayload(string $html): array
    {
        $this->assertSame(
            1,
            preg_match('/<script[^>]*id="kiosk-app-downloads-props"[^>]*>(.*?)<\/script>/s', $html, $matches),
            'Downloads JSON payload not found in page.'
        );

        $payload = json_decode(html_entity_decode($matches[1]), true);
        $this->assertIsArray($payload);

        return $payload;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function ownerSidebarNav(string $html): array
    {
        $this->assertSame(
            1,
            preg_match('/<script[^>]*id="owner-sidebar-nav-props"[^>]*>(.*?)<\/script>/s', $html, $matches),
            'Owner sidebar nav JSON payload not found in page.'
        );

        $nav = json_decode(html_entity_decode($matches[1]), true);
        $this->assertIsArray($nav);

        return $nav;
    }
}
