<?php

namespace Tests\Feature;

use App\Models\KioskAppRelease;
use App\Models\KioskLink;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Support\Kiosk\KioskAppFlavors;
use App\Support\Marketing\HeaderNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PublicKioskDownloadsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake(KioskAppRelease::STORAGE_DISK);
        config([
            'app.url' => 'http://127.0.0.1:8000',
            'app.soft_maintenance_mode' => false,
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'public-downloads-test-admin',
        ]);
        ServerNode::query()->create([
            'uuid' => 'public-downloads-test-admin',
            'name' => 'Downloads Test Admin',
            'url' => 'http://127.0.0.1',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => true,
            'status' => 'active',
        ]);
    }

    #[Test]
    public function the_password_gate_hides_the_catalog_and_blocks_direct_files(): void
    {
        $release = $this->release('1.2.0', 2, ['release_notes' => 'Private release notes.']);
        $this->setPassword();
        $this->get('/resources/downloads')->assertRedirect('/en/resources/downloads');
        foreach ([
            '/en/resources/downloads' => 'Enter the download password',
            '/fr/resources/downloads' => 'Entrez le mot de passe de téléchargement',
        ] as $uri => $gateCopy) {
            $response = $this->get($uri)->assertOk()->assertSeeText($gateCopy)
                ->assertDontSee('data-apk-download', false)->assertDontSee('Private release notes.')
                ->assertDontSee($release->uuid)->assertHeader('X-Robots-Tag', 'noindex, nofollow');
            $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        }
        $this->get('/resources/downloads/'.$release->uuid.'/download')->assertRedirect();
        $this->get('/resources/downloads/kiosks/check_in/download')->assertRedirect();
        $this->get('/en/resources/downloads?password=example-download-password')->assertDontSee('data-apk-download', false);
    }

    #[Test]
    public function unlocked_visitors_see_the_latest_published_apks_on_localized_pages(): void
    {
        $old = $this->release('1.0.0', 1);
        $current = $this->release('1.2.0', 2, ['release_notes' => 'Improved check-in.', 'min_android_version' => '5.0']);
        $draft = $this->release('2.0.0', 3, ['is_published' => false]);
        $this->unlock();

        $this->get('/resources/downloads')->assertRedirect('/en/resources/downloads');
        foreach ([
            '/en/resources/downloads' => 'Kiosk app downloads',
            '/fr/resources/downloads' => "Téléchargements d'applications kiosque",
        ] as $uri => $pageHeading) {
            $this->get($uri)->assertOk()
                ->assertSeeText($pageHeading)
                ->assertSeeText('Check In')
                ->assertSeeText('1.2.0')
                ->assertSeeText('Improved check-in.')
                ->assertSee('/resources/downloads/kiosks/check_in/download', false)
                ->assertDontSee($old->uuid)
                ->assertDontSee($draft->uuid)
                ->assertSee('/fr/resources/downloads', false);
        }
    }

    #[Test]
    public function unlocked_visitors_can_download_the_latest_apk_for_every_kiosk(): void
    {
        $this->unlock();
        foreach (KioskAppFlavors::types() as $type) {
            $release = $this->release('1.2.0', 2, ['terminal_type' => $type]);
            foreach (['/resources/downloads/kiosks/'.$type.'/download', '/resources/downloads/'.$release->uuid.'/download'] as $uri) {
                $response = $this->get($uri)->assertOk()
                    ->assertHeader('content-type', 'application/vnd.android.package-archive')
                    ->assertDownload($release->downloadFileName());
                $this->assertSame('test-apk-bytes', $response->streamedContent());
                $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
            }
        }
        $html = $this->get('/en/resources/downloads')->assertOk()->getContent();
        $this->assertSame(5, substr_count($html, 'data-apk-download'));
    }

    #[Test]
    public function public_downloads_reject_drafts_unknown_releases_and_missing_files(): void
    {
        $this->unlock();
        $draft = $this->release('2.0.0', 3, ['is_published' => false]);
        $missing = $this->release('1.2.0', 2);
        Storage::disk(KioskAppRelease::STORAGE_DISK)->delete($missing->file_path);

        foreach ([$draft->uuid, $missing->uuid, (string) Str::uuid(), 'invalid'] as $uuid) {
            $this->get('/resources/downloads/'.$uuid.'/download')->assertNotFound();
        }
    }

    #[Test]
    public function all_five_kiosk_types_remain_visible_when_builds_are_unavailable(): void
    {
        $this->unlock();
        $response = $this->get('/en/resources/downloads')->assertOk()
            ->assertSeeText('Not yet available')
            ->assertDontSee('data-apk-download', false);
        foreach (KioskAppFlavors::types() as $type) {
            $response->assertSeeText(KioskAppFlavors::appName($type));
            $this->get('/resources/downloads/kiosks/'.$type.'/download')->assertNotFound();
        }
    }

    #[Test]
    public function passwords_are_required_and_failed_attempts_are_rate_limited(): void
    {
        $this->post('/en/resources/downloads/unlock', ['password' => 'anything'])->assertSessionHasErrors('password');
        $this->get('/en/resources/downloads')->assertSeeText('Download access is being set up');
        $this->setPassword();
        for ($attempt = 0; $attempt < 4; $attempt++) {
            $this->post('/en/resources/downloads/unlock', ['password' => 'incorrect-password'])->assertSessionHasErrors('password');
        }
        $this->post('/fr/resources/downloads/unlock', ['password' => 'example-download-password'])->assertStatus(429);
        $this->assertNull(session()->getOldInput('password'));
    }

    #[Test]
    public function locking_and_expiry_revoke_access_to_the_page_and_files(): void
    {
        $release = $this->release('1.2.0', 2);
        $this->unlock();
        $this->post('/en/resources/downloads/lock')->assertRedirect('/en/resources/downloads');
        $this->get('/resources/downloads/'.$release->uuid.'/download')->assertRedirect();
        $this->unlock();
        $this->travel(9)->hours();
        $this->get('/en/resources/downloads')->assertDontSee('data-apk-download', false);
        $this->get('/resources/downloads/'.$release->uuid.'/download')->assertRedirect();
    }

    #[Test]
    public function admin_can_rotate_the_password_and_revoke_existing_access(): void
    {
        $this->unlock();
        $admin = User::factory()->softwareAdmin()->create(['approved_at' => now()]);
        $this->actingAs($admin)->put('/admin/kiosk-app/download-password', [
            'password' => 'replacement-download-password',
            'password_confirmation' => 'replacement-download-password',
        ])->assertRedirect();
        $hash = Setting::get('kiosk_app.download_password_hash');
        $this->assertTrue(Hash::check('replacement-download-password', $hash));
        $this->assertNotSame('replacement-download-password', $hash);
        $this->get('/en/resources/downloads')->assertSeeText('Enter the download password')->assertDontSee('data-apk-download', false);
        $this->get('/admin/kiosk-app')->assertOk()->assertSeeText('Download password')->assertDontSee($hash);
    }

    #[Test]
    public function admin_cannot_save_a_password_that_bcrypt_would_truncate(): void
    {
        $this->setPassword();
        $original = Setting::get('kiosk_app.download_password_hash');
        $password = str_repeat('界', 24).'suffix';
        $admin = User::factory()->softwareAdmin()->create(['approved_at' => now()]);
        $this->actingAs($admin)->put('/admin/kiosk-app/download-password', [
            'password' => $password,
            'password_confirmation' => $password,
        ])->assertSessionHasErrors('password');
        $this->assertSame($original, Setting::get('kiosk_app.download_password_hash'));
    }

    #[Test]
    public function an_extra_suffix_cannot_be_ignored_on_a_multibyte_password(): void
    {
        $password = str_repeat('界', 24);
        Setting::set('kiosk_app.download_password_hash', Hash::make($password));
        $this->post('/en/resources/downloads/unlock', ['password' => $password.'suffix'])
            ->assertSessionHasErrors('password');
        $this->get('/en/resources/downloads')->assertSeeText('Enter the download password');
        $this->post('/en/resources/downloads/unlock', ['password' => $password])
            ->assertRedirect('/en/resources/downloads');
    }

    #[Test]
    public function non_admin_users_cannot_change_the_download_password(): void
    {
        $this->setPassword();
        $hash = Setting::get('kiosk_app.download_password_hash');
        $this->actingAs(User::factory()->gymOwner()->create(['approved_at' => now()]))
            ->put('/admin/kiosk-app/download-password', ['password' => 'attacker-password', 'password_confirmation' => 'attacker-password'])
            ->assertForbidden();
        $this->assertSame($hash, Setting::get('kiosk_app.download_password_hash'));
    }

    #[Test]
    public function downloads_follows_faqs_in_the_resources_menu(): void
    {
        foreach (['en', 'fr'] as $locale) {
            $group = HeaderNavigation::menus($locale)['resources']['groups'][0];
            $labels = array_column($group['links'], 'label');
            $faqIndex = array_search('FAQs', $labels, true);
            $this->assertSame('Downloads', $labels[$faqIndex + 1] ?? null);
            $this->assertStringEndsWith('/'.$locale.'/resources/downloads', $group['links'][$faqIndex + 1]['href']);
        }
    }

    private function release(string $version, int $code, array $attributes = []): KioskAppRelease
    {
        $path = KioskAppRelease::STORAGE_DIRECTORY.'/'.Str::uuid().'.apk';
        Storage::disk(KioskAppRelease::STORAGE_DISK)->put($path, 'test-apk-bytes');

        return KioskAppRelease::create([
            'terminal_type' => KioskLink::TYPE_CHECK_IN,
            'version_name' => $version,
            'version_code' => $code,
            'file_path' => $path,
            'file_name' => 'app.apk',
            'file_size' => 8_400_000,
            'file_hash' => hash('sha256', 'test-apk-bytes'),
            'is_published' => true,
            'published_at' => now(),
            ...$attributes,
        ]);
    }

    private function setPassword(): void
    {
        Setting::set('kiosk_app.download_password_hash', Hash::make('example-download-password'));
    }

    private function unlock(): void
    {
        $this->setPassword();
        $this->post('/en/resources/downloads/unlock', ['password' => 'example-download-password'])
            ->assertRedirect('/en/resources/downloads');
    }
}
