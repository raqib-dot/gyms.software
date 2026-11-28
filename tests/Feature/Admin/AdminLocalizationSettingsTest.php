<?php

namespace Tests\Feature\Admin;

use App\Http\Controllers\Admin\AdminLocalizationSettingsController;
use App\Models\Setting;
use App\Models\User;
use App\Services\LocalizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminLocalizationSettingsTest extends TestCase
{
    use RefreshDatabase;

    private string $langPath;

    protected function setUp(): void
    {
        parent::setUp();

        // Point lang_path() at a per-test fixture so tests never touch the
        // repository's real translation files.
        $this->langPath = storage_path('framework/testing/lang-'.getmypid());
        File::deleteDirectory($this->langPath);
        File::ensureDirectoryExists($this->langPath.'/en');
        File::ensureDirectoryExists($this->langPath.'/es');
        File::put($this->langPath.'/en/common.php', "<?php\n\nreturn ['save' => 'Save', 'hello' => 'Hello'];\n");
        File::put($this->langPath.'/en/nav.php', "<?php\n\nreturn ['home' => 'Home'];\n");
        File::put($this->langPath.'/es/common.php', "<?php\n\nreturn ['save' => 'Guardar', 'stale' => 'Old key'];\n");
        $this->app->useLangPath($this->langPath);

        // Two-locale registry keeps the numbers in assertions readable.
        config([
            'localization.supported_locales' => ['en', 'es'],
            'localization.builtin_locales' => ['en', 'es'],
        ]);

        // Keep the fallback-locale env write away from the real .env file.
        $this->app->bind(AdminLocalizationSettingsController::class, function () {
            return new class(app(LocalizationService::class)) extends AdminLocalizationSettingsController
            {
                protected function updateEnvFile(string $key, string $value): void
                {
                    // No-op in tests.
                }
            };
        });
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->langPath);
        parent::tearDown();
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create(['gym_id' => null]);
    }

    #[Test]
    public function localization_payload_is_included_on_the_localization_tab(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.index', ['tab' => 'localization']));

        $response->assertOk();
        $response->assertSee('"activeTab":"localization"', false);
        $response->assertSee('localizationTab', false);
        $response->assertSee('default_locale', false);
        $response->assertSee('perLocale', false);
    }

    #[Test]
    public function translation_stats_are_computed_from_real_files(): void
    {
        $stats = app(LocalizationService::class)->translationStats(fresh: true);

        // en has 3 keys; es has only common.save (common.stale is not in en).
        $this->assertSame(3, $stats['perLocale']['es']['total']);
        $this->assertSame(1, $stats['perLocale']['es']['present']);
        $this->assertSame(1, $stats['perLocale']['es']['translated']);
        $this->assertSame(2, $stats['perLocale']['es']['missing']);
        $this->assertSame(33, $stats['perLocale']['es']['completion']);
    }

    #[Test]
    public function defaults_section_saves_locale_settings(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.localization.update'), [
            'section' => 'defaults',
            'default_locale' => 'es',
            'fallback_locale' => 'en',
            'detect_ip_country' => false,
            'detect_browser_language' => true,
        ]);

        $response->assertOk();
        $this->assertSame('es', (string) Setting::get('localization.default_locale'));
        $this->assertFalse((bool) Setting::get('localization.ip_country.enabled'));
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.localization_settings_updated']);
    }

    #[Test]
    public function formats_section_accepts_a_date_format_containing_a_comma(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.localization.update'), [
            'section' => 'formats',
            'date_format' => 'M j, Y',
            'time_format' => '12',
            'first_day_of_week' => 'monday',
            'week_numbering' => 'iso8601',
            'currency' => 'USD',
        ]);

        $response->assertOk();
        $this->assertSame('M j, Y', (string) Setting::get('localization.formats.date'));
        $response->assertJsonPath('localization.previews.currency', 'USD ($)');
    }

    #[Test]
    public function numbers_section_rejects_identical_separators(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->putJson(route('admin.settings.localization.update'), [
            'section' => 'numbers',
            'decimal_separator' => ',',
            'thousands_separator' => ',',
            'measurement_system' => 'metric',
            'temperature_unit' => 'celsius',
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['thousands_separator']);
    }

    #[Test]
    public function a_language_can_be_added_and_scaffolds_its_directory(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->postJson(route('admin.settings.localization.languages.add'), ['code' => 'pl']);

        $response->assertOk();
        $this->assertDirectoryExists($this->langPath.'/pl');
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.language_added']);

        $codes = array_column($response->json('localization.languages'), 'code');
        $this->assertContains('pl', $codes);
    }

    #[Test]
    public function builtin_languages_cannot_be_deleted_but_added_ones_can(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->deleteJson(route('admin.settings.localization.languages.delete'), [
            'code' => 'es',
            'confirm_text' => 'DELETE',
        ])->assertStatus(422);

        $this->postJson(route('admin.settings.localization.languages.add'), ['code' => 'pl'])->assertOk();

        $this->deleteJson(route('admin.settings.localization.languages.delete'), [
            'code' => 'pl',
            'confirm_text' => 'WRONG',
        ])->assertStatus(422);

        $this->deleteJson(route('admin.settings.localization.languages.delete'), [
            'code' => 'pl',
            'confirm_text' => 'DELETE',
        ])->assertOk();

        $this->assertDirectoryDoesNotExist($this->langPath.'/pl');
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.language_removed']);
    }

    #[Test]
    public function the_default_language_cannot_be_deactivated(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.localization.languages.update'), [
            'code' => 'en',
            'active' => false,
        ])->assertStatus(422);

        $this->putJson(route('admin.settings.localization.languages.update'), [
            'code' => 'es',
            'active' => false,
        ])->assertOk();

        $this->assertContains('es', Setting::get('localization.disabled_locales'));
    }

    #[Test]
    public function the_translation_editor_reads_and_writes_namespace_keys(): void
    {
        $this->actingAs($this->softwareAdmin());

        $read = $this->getJson(route('admin.settings.localization.translations', [
            'locale' => 'es',
            'namespace' => 'common',
        ]));

        $read->assertOk();
        $keys = collect($read->json('keys'))->keyBy('key');
        $this->assertSame('Save', $keys['save']['source']);
        $this->assertSame('Guardar', $keys['save']['value']);
        $this->assertSame('', $keys['hello']['value']);

        $write = $this->putJson(route('admin.settings.localization.translations.save'), [
            'locale' => 'es',
            'namespace' => 'common',
            'values' => ['hello' => 'Hola', 'save' => ''],
        ]);

        $write->assertOk();
        $updated = app(LocalizationService::class)->namespaceKeys('es', 'common');
        $this->assertSame('Hola', $updated['hello']);
        $this->assertArrayNotHasKey('save', $updated);
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.translations_updated']);
    }

    #[Test]
    public function english_cannot_be_edited_from_the_editor(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.localization.translations.save'), [
            'locale' => 'en',
            'namespace' => 'common',
            'values' => ['save' => 'Changed'],
        ])->assertStatus(422);
    }

    #[Test]
    public function import_validates_json_and_writes_keys(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.localization.import'), [
            'locale' => 'es',
            'json' => 'not-json',
        ])->assertStatus(422);

        $response = $this->postJson(route('admin.settings.localization.import'), [
            'locale' => 'es',
            'json' => json_encode(['nav.home' => 'Inicio', 'common.hello' => 'Hola']),
        ]);

        $response->assertOk();
        $this->assertSame('Inicio', app(LocalizationService::class)->namespaceKeys('es', 'nav')['home']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.translations_imported']);
    }

    #[Test]
    public function export_streams_the_locale_as_flat_json(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.localization.export', ['locale' => 'en']));

        $response->assertOk();
        $content = $response->streamedContent();
        $decoded = json_decode($content, true);
        $this->assertSame('Save', $decoded['common.save']);
        $this->assertSame('Home', $decoded['nav.home']);
    }

    #[Test]
    public function purge_removes_keys_missing_from_english(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.localization.purge-unused'), [
            'confirm_text' => 'PURGE',
        ])->assertOk();

        $keys = app(LocalizationService::class)->namespaceKeys('es', 'common');
        $this->assertArrayNotHasKey('stale', $keys);
        $this->assertArrayHasKey('save', $keys);
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.translation_keys_purged']);
    }

    #[Test]
    public function sync_and_cache_clear_record_events(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.localization.sync'))->assertOk();
        $this->postJson(route('admin.settings.localization.cache.clear'))->assertOk();

        $this->assertDatabaseHas('audit_logs', ['event' => 'system.translations_synced']);
        $this->assertDatabaseHas('audit_logs', ['event' => 'system.translation_cache_cleared']);
    }

    #[Test]
    public function non_software_admin_cannot_use_localization_endpoints(): void
    {
        $this->actingAs(User::factory()->gymOwner()->create());

        $this->putJson(route('admin.settings.localization.update'), [
            'section' => 'defaults',
            'default_locale' => 'en',
            'fallback_locale' => 'en',
            'detect_ip_country' => true,
            'detect_browser_language' => true,
        ])->assertForbidden();

        $this->postJson(route('admin.settings.localization.languages.add'), ['code' => 'pl'])->assertForbidden();
    }
}
