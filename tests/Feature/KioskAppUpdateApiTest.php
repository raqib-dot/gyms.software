<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\KioskAppRelease;
use App\Models\KioskLink;
use App\Models\ServerNode;
use App\Services\KioskAppReleaseService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The installed kiosk app keeping itself up to date: it asks its own gym's
 * address whether there is a newer build and downloads it, proving itself
 * with the licence secret it was linked with.
 */
class KioskAppUpdateApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Faked once up front, or every run leaves APKs in the real storage.
        Storage::fake(KioskAppRelease::STORAGE_DISK);

        config([
            'app.soft_maintenance_mode' => false,
            'cluster.node_role' => 'admin',
        ]);
    }

    #[Test]
    public function a_linked_tablet_on_an_older_build_is_told_about_the_newest_one(): void
    {
        $secret = $this->linkedTabletSecret(KioskLink::TYPE_CHECK_IN);
        $this->release(KioskLink::TYPE_CHECK_IN, '1.0.2', 3);
        $newest = $this->release(KioskLink::TYPE_CHECK_IN, '1.0.3', 4, ['release_notes' => 'Updates itself.']);
        $this->release(KioskLink::TYPE_CHECK_IN, '2.0.0', 9, ['is_published' => false]);
        $this->release(KioskLink::TYPE_POS, '1.0.3', 7);

        $response = $this->checkForUpdate($secret, KioskLink::TYPE_CHECK_IN, 3);

        $response->assertOk();
        $response->assertJson([
            'update_available' => true,
            'release' => [
                'uuid' => $newest->uuid,
                'version_code' => 4,
                'version_name' => '1.0.3',
                'size_bytes' => 8_400_000,
                'sha256' => $newest->file_hash,
                'release_notes' => 'Updates itself.',
                'download_url' => route('api.kiosk-app.update.download', ['release' => $newest->uuid]),
            ],
        ]);
    }

    #[Test]
    public function a_tablet_already_on_the_newest_build_is_told_there_is_nothing_to_do(): void
    {
        $secret = $this->linkedTabletSecret(KioskLink::TYPE_CHECK_IN);
        $this->release(KioskLink::TYPE_CHECK_IN, '1.0.3', 4);

        $this->checkForUpdate($secret, KioskLink::TYPE_CHECK_IN, 4)
            ->assertOk()
            ->assertExactJson(['update_available' => false]);

        // A tablet running something newer than anything published — a build
        // installed by hand from Android Studio — is left alone too.
        $this->checkForUpdate($secret, KioskLink::TYPE_CHECK_IN, 12)
            ->assertOk()
            ->assertExactJson(['update_available' => false]);
    }

    #[Test]
    public function a_type_with_no_published_build_has_no_update(): void
    {
        $secret = $this->linkedTabletSecret(KioskLink::TYPE_CLASSES);
        $this->release(KioskLink::TYPE_CHECK_IN, '1.0.3', 4);

        $this->checkForUpdate($secret, KioskLink::TYPE_CLASSES, 1)
            ->assertOk()
            ->assertExactJson(['update_available' => false]);
    }

    /**
     * A POS tablet opens /pos, so the address it stores has no token in it.
     * The secret on its own has to be enough.
     */
    #[Test]
    public function a_pos_tablet_is_recognised_by_its_secret_alone(): void
    {
        $secret = $this->linkedTabletSecret(KioskLink::TYPE_POS);
        $newest = $this->release(KioskLink::TYPE_POS, '1.0.3', 4);

        $this->checkForUpdate($secret, KioskLink::TYPE_POS, 3)
            ->assertOk()
            ->assertJsonPath('release.uuid', $newest->uuid);
    }

    #[Test]
    public function the_app_is_offered_its_own_build_whatever_licence_it_sits_on(): void
    {
        // Set up by hand, a check-in app can end up holding a check-out
        // licence's secret. It must still be offered the check-in APK: the
        // other one would install as a second app beside it.
        $secret = $this->linkedTabletSecret(KioskLink::TYPE_CHECK_OUT);
        $checkIn = $this->release(KioskLink::TYPE_CHECK_IN, '1.0.3', 4);
        $this->release(KioskLink::TYPE_CHECK_OUT, '1.0.3', 4);

        $this->checkForUpdate($secret, KioskLink::TYPE_CHECK_IN, 3)
            ->assertOk()
            ->assertJsonPath('release.uuid', $checkIn->uuid);
    }

    #[Test]
    public function a_tablet_without_a_valid_secret_is_refused(): void
    {
        $release = $this->release(KioskLink::TYPE_CHECK_IN, '1.0.3', 4);
        $this->linkedTabletSecret(KioskLink::TYPE_CHECK_IN);

        $check = route('api.kiosk-app.update.check', ['type' => KioskLink::TYPE_CHECK_IN, 'version_code' => 3]);
        $download = route('api.kiosk-app.update.download', ['release' => $release->uuid]);

        $this->getJson($check)->assertUnauthorized();
        $this->getJson($check, ['X-Kiosk-Secret' => 'not-a-real-secret'])->assertUnauthorized();
        $this->get($download)->assertUnauthorized();
        $this->get($download, ['X-Kiosk-Secret' => 'not-a-real-secret'])->assertUnauthorized();
    }

    #[Test]
    public function a_secret_in_the_address_is_not_accepted(): void
    {
        $secret = $this->linkedTabletSecret(KioskLink::TYPE_CHECK_IN);
        $this->release(KioskLink::TYPE_CHECK_IN, '1.0.3', 4);

        $this->getJson(route('api.kiosk-app.update.check', [
            'type' => KioskLink::TYPE_CHECK_IN,
            'version_code' => 3,
            'secret' => $secret,
        ]))->assertUnauthorized();
    }

    #[Test]
    public function a_revoked_licence_stops_updating(): void
    {
        $gym = Gym::factory()->subscribed()->create();
        $link = KioskLink::rotateForGym((int) $gym->id, KioskLink::TYPE_CHECK_IN);
        $secret = (string) $link->secret();
        $this->release(KioskLink::TYPE_CHECK_IN, '1.0.3', 4);

        $this->checkForUpdate($secret, KioskLink::TYPE_CHECK_IN, 3)->assertOk();

        $link->revoke();

        $this->checkForUpdate($secret, KioskLink::TYPE_CHECK_IN, 3)->assertUnauthorized();
    }

    #[Test]
    public function an_unknown_app_type_is_rejected(): void
    {
        $secret = $this->linkedTabletSecret(KioskLink::TYPE_CHECK_IN);

        $this->checkForUpdate($secret, 'turnstile', 3)->assertStatus(422);
    }

    #[Test]
    public function a_linked_tablet_downloads_the_apk(): void
    {
        $secret = $this->linkedTabletSecret(KioskLink::TYPE_CHECK_IN);
        $release = $this->release(KioskLink::TYPE_CHECK_IN, '1.0.3', 4);

        $response = $this->get(
            route('api.kiosk-app.update.download', ['release' => $release->uuid]),
            ['X-Kiosk-Secret' => $secret]
        );

        $response->assertOk();
        $response->assertHeader('content-type', 'application/vnd.android.package-archive');
        $this->assertSame('fake-apk-bytes', $response->streamedContent());
    }

    #[Test]
    public function an_unpublished_build_cannot_be_downloaded(): void
    {
        $secret = $this->linkedTabletSecret(KioskLink::TYPE_CHECK_IN);
        $release = $this->release(KioskLink::TYPE_CHECK_IN, '2.0.0', 9, ['is_published' => false]);

        $this->get(
            route('api.kiosk-app.update.download', ['release' => $release->uuid]),
            ['X-Kiosk-Secret' => $secret]
        )->assertNotFound();
    }

    /**
     * Most gyms live on a client node, which holds no builds of its own. The
     * check and the bytes are both relayed from the admin node, and that path
     * returns a different response class from the admin one.
     */
    #[Test]
    public function a_tablet_on_a_client_node_checks_and_downloads_through_the_admin_node(): void
    {
        $release = $this->release(KioskLink::TYPE_CHECK_IN, '1.0.3', 4);
        $payload = app(KioskAppReleaseService::class)->serialize($release);
        $secret = $this->linkedTabletSecret(KioskLink::TYPE_CHECK_IN);

        $this->actAsClientNode();

        // The cluster signing middleware appends a nonce to every URL, so the
        // patterns need trailing wildcards, and the download one comes first
        // or the catalogue one swallows it.
        Http::fake([
            '*/api/internal/kiosk/app-releases/*/download*' => Http::response('apk-bytes-from-admin'),
            '*/api/internal/kiosk/app-releases*' => Http::response(['success' => true, 'releases' => [$payload]]),
        ]);

        $this->checkForUpdate($secret, KioskLink::TYPE_CHECK_IN, 3)
            ->assertOk()
            ->assertJsonPath('release.uuid', $release->uuid)
            ->assertJsonPath('release.sha256', $release->file_hash)
            ->assertJsonPath('release.size_bytes', 8_400_000);

        $response = $this->get(
            route('api.kiosk-app.update.download', ['release' => $release->uuid]),
            ['X-Kiosk-Secret' => $secret]
        );

        $response->assertOk();
        $this->assertStringContainsString(
            'gym-kiosk-checkin-1.0.3.apk',
            (string) $response->headers->get('content-disposition')
        );
    }

    private function checkForUpdate(string $secret, string $type, int $versionCode): \Illuminate\Testing\TestResponse
    {
        return $this->getJson(
            route('api.kiosk-app.update.check', ['type' => $type, 'version_code' => $versionCode]),
            ['X-Kiosk-Secret' => $secret]
        );
    }

    /** A gym with one active licence of this type; returns the raw secret a tablet linked to it holds. */
    private function linkedTabletSecret(string $type): string
    {
        $gym = Gym::factory()->subscribed()->create();
        $link = KioskLink::rotateForGym((int) $gym->id, $type);

        return (string) $link->secret();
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
            'file_hash' => hash('sha256', $type.$versionName),
            'is_published' => true,
            'published_at' => now(),
            ...$attributes,
        ]);
    }
}
