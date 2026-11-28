<?php

namespace Tests\Feature\Admin;

use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminSettingsBulkUpdateRemovedTest extends TestCase
{
    use RefreshDatabase;

    private ?string $envBackup = null;

    protected function setUp(): void
    {
        parent::setUp();

        // The old save-everything handler wrote APP_DEBUG, the Turnstile
        // switch and the Stripe billing switch into the real .env file.
        // Snapshot it so this test can never change the developer's
        // environment.
        $envPath = base_path('.env');
        $this->envBackup = is_file($envPath) ? (string) file_get_contents($envPath) : null;
    }

    protected function tearDown(): void
    {
        if ($this->envBackup !== null) {
            file_put_contents(base_path('.env'), $this->envBackup);
        }

        parent::tearDown();
    }

    #[Test]
    public function an_empty_put_to_admin_settings_no_longer_resets_platform_settings(): void
    {
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.zone_id', 'zone-123');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.example.test');
        Setting::set('cluster.cloudflare.fallback_origin', 'origin.example.test');
        Setting::set('cluster.cloudflare.account_id', 'account-123');
        Setting::set('services.mailcast.enabled', true, 'boolean');
        Setting::set('localization.country_locale_map', ['GB' => 'en_GB'], 'json');

        $before = Setting::query()->orderBy('key')->pluck('value', 'key')->all();

        $this->actingAs(User::factory()->softwareAdmin()->create(['gym_id' => null]));

        $this->put('/admin/settings')->assertStatus(405);

        Cache::flush();

        $this->assertSame($before, Setting::query()->orderBy('key')->pluck('value', 'key')->all());
        $this->assertTrue((bool) Setting::get('cluster.cloudflare.enabled'));
        $this->assertSame('zone-123', Setting::get('cluster.cloudflare.zone_id'));

        if ($this->envBackup !== null) {
            $this->assertSame($this->envBackup, (string) file_get_contents(base_path('.env')));
        }
    }
}
