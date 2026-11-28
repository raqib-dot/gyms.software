<?php

namespace Tests\Feature\Admin;

use App\Models\User;
use App\Services\LocalizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * lang/en ships hyphenated files such as access-control-feature.php. The
 * localization tab, sync, export and the translation editor all walk every
 * file in lang/{locale}, so a hyphenated name must count as a valid
 * namespace or the whole tab returns 500.
 */
class AdminLocalizationHyphenatedNamespaceTest extends TestCase
{
    use RefreshDatabase;

    private string $langPath;

    protected function setUp(): void
    {
        parent::setUp();

        $this->langPath = storage_path('framework/testing/lang-hyphen-'.getmypid());
        File::deleteDirectory($this->langPath);
        File::ensureDirectoryExists($this->langPath.'/en/pages');
        File::ensureDirectoryExists($this->langPath.'/es');
        File::put($this->langPath.'/en/common.php', "<?php\n\nreturn ['save' => 'Save'];\n");
        File::put($this->langPath.'/en/access-control-feature.php', "<?php\n\nreturn ['title' => 'Access control'];\n");
        File::put($this->langPath.'/en/pages/pricing-page.php', "<?php\n\nreturn ['heading' => 'Pricing'];\n");
        File::put($this->langPath.'/es/common.php', "<?php\n\nreturn ['save' => 'Guardar'];\n");
        File::put($this->langPath.'/es/access-control-feature.php', "<?php\n\nreturn ['title' => 'Control de acceso'];\n");
        $this->app->useLangPath($this->langPath);

        config([
            'localization.supported_locales' => ['en', 'es'],
            'localization.builtin_locales' => ['en', 'es'],
        ]);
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
    public function the_localization_tab_renders_with_a_cold_stats_cache(): void
    {
        app(LocalizationService::class)->clearStatsCache();
        $this->actingAs($this->softwareAdmin());

        $this->get(route('admin.settings.index', ['tab' => 'localization']))->assertOk();
    }

    #[Test]
    public function translation_stats_count_hyphenated_namespaces(): void
    {
        $stats = app(LocalizationService::class)->translationStats(true);

        // common.save, access-control-feature.title, pages/pricing-page.heading
        $this->assertSame(3, $stats['perLocale']['es']['total']);
        $this->assertSame(2, $stats['perLocale']['es']['present']);
    }

    #[Test]
    public function the_translation_editor_loads_a_hyphenated_namespace(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->getJson(route('admin.settings.localization.translations', [
            'locale' => 'es',
            'namespace' => 'access-control-feature',
        ]))->assertOk()->assertSee('Control de acceso');
    }

    #[Test]
    public function saving_a_hyphenated_namespace_writes_the_file(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->putJson(route('admin.settings.localization.translations.save'), [
            'locale' => 'es',
            'namespace' => 'access-control-feature',
            'values' => ['title' => 'Control de accesos'],
        ])->assertOk();

        $this->assertSame(
            ['title' => 'Control de accesos'],
            app(LocalizationService::class)->namespaceKeys('es', 'access-control-feature'),
        );
    }

    #[Test]
    public function export_includes_hyphenated_namespaces(): void
    {
        $this->actingAs($this->softwareAdmin());

        $response = $this->get(route('admin.settings.localization.export', ['locale' => 'es']));

        $response->assertOk();
        $this->assertStringContainsString('access-control-feature.title', $response->streamedContent());
    }

    #[Test]
    public function import_round_trips_hyphenated_namespaces(): void
    {
        $written = app(LocalizationService::class)->importTranslations('es', [
            'access-control-feature.title' => 'Acceso',
            'pages/pricing-page.heading' => 'Precios',
        ]);

        $this->assertSame(2, $written);
        $this->assertSame(
            ['title' => 'Acceso'],
            app(LocalizationService::class)->namespaceKeys('es', 'access-control-feature'),
        );
        $this->assertSame(
            ['heading' => 'Precios'],
            app(LocalizationService::class)->namespaceKeys('es', 'pages/pricing-page'),
        );
    }

    #[Test]
    public function sync_succeeds_with_hyphenated_namespaces(): void
    {
        $this->actingAs($this->softwareAdmin());

        $this->postJson(route('admin.settings.localization.sync'))->assertOk();
    }

    #[Test]
    public function namespaces_that_could_escape_the_lang_folder_are_still_refused(): void
    {
        $service = app(LocalizationService::class);

        foreach (['../secrets', 'pages/../../x', '-flag', 'common.php', 'a/b', 'pages/'] as $bad) {
            try {
                $service->namespaceKeys('es', $bad);
                $this->fail("Namespace {$bad} should be refused.");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function a_stray_file_with_an_unusable_name_does_not_break_the_tab(): void
    {
        File::put($this->langPath.'/en/Bad Name.php', "<?php\n\nreturn ['x' => 'X'];\n");

        $this->assertNotContains('Bad Name', app(LocalizationService::class)->namespaces('en'));

        $this->actingAs($this->softwareAdmin());
        app(LocalizationService::class)->clearStatsCache();
        $this->get(route('admin.settings.index', ['tab' => 'localization']))->assertOk();
    }
}
