<?php

namespace Tests\Feature;

use App\Services\LocalizationService;
use App\Services\SignupAvailabilityService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The solution, feature and features-index pages read a whole translation
 * file as one array. Laravel only falls back to English when a language has
 * no file at all, so a file the translation editor has part-filled must not
 * leave the page reading keys that are not there.
 */
class PartlyTranslatedMarketingPagesTest extends TestCase
{
    private string $langPath;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new ViewErrorBag());
        app()->instance(SignupAvailabilityService::class, new class extends SignupAvailabilityService {
            public function __construct() {}
            public function isOpen(): bool { return true; }
            public function closedMessage(): string { return ''; }
        });

        $this->langPath = storage_path('framework/testing/lang-partial-'.getmypid());
        File::deleteDirectory($this->langPath);
        File::copyDirectory(lang_path('en'), $this->langPath.'/en');
        $this->app->useLangPath($this->langPath);
        // The translator keeps the lang path it was built with.
        $this->app->forgetInstance('translation.loader');
        $this->app->forgetInstance('translator');
        Lang::clearResolvedInstance('translator');

        app()->setLocale('de');
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->langPath);
        parent::tearDown();
    }

    #[Test]
    public function a_solution_page_with_only_its_title_translated_shows_english_for_the_rest(): void
    {
        app(LocalizationService::class)->writeNamespace('de', 'yoga-solutions', ['title' => 'Yoga-Studio-Software']);

        $html = view('marketing.yoga')->render();
        $payload = $this->payload($html, 'marketing-yoga-props');
        $english = require lang_path('en/yoga-solutions.php');

        $this->assertSame('Yoga-Studio-Software', $payload['copy']['title']);
        $this->assertSame($english['description'], $payload['copy']['description']);
        $this->assertSame($english['hero'], $payload['copy']['hero']);
        $this->assertSame($english['features'], $payload['copy']['features']);
        $this->assertSame($english['sections'], $payload['copy']['sections']);
        $this->assertStringContainsString('<title>Yoga-Studio-Software', $html);
    }

    #[Test]
    public function a_solution_page_with_one_value_cleared_shows_english_for_that_value(): void
    {
        $localization = app(LocalizationService::class);
        $values = array_map(static fn (string $value): string => 'DE '.$value, $localization->namespaceKeys('en', 'gym-solutions'));
        // What the editor writes after an admin clears these fields.
        unset($values['hero.eyebrow'], $values['features.1.title'], $values['sections.0.bullets.1']);
        $localization->writeNamespace('de', 'gym-solutions', $values);

        $html = view('marketing.gyms')->render();
        $payload = $this->payload($html, 'marketing-gyms-props');
        $english = require lang_path('en/gym-solutions.php');

        $this->assertSame($english['hero']['eyebrow'], $payload['copy']['hero']['eyebrow']);
        $this->assertSame('DE '.$english['hero']['title'], $payload['copy']['hero']['title']);
        // Lists stay lists in the order English has them.
        $this->assertTrue(array_is_list($payload['copy']['features']));
        $this->assertSame('DE '.$english['features'][0]['title'], $payload['copy']['features'][0]['title']);
        $this->assertSame($english['features'][1]['title'], $payload['copy']['features'][1]['title']);
        $this->assertSame('DE '.$english['features'][1]['body'], $payload['copy']['features'][1]['body']);
        $this->assertTrue(array_is_list($payload['copy']['sections'][0]['bullets']));
        $this->assertSame($english['sections'][0]['bullets'][1], $payload['copy']['sections'][0]['bullets'][1]);
        $this->assertSame('DE '.$english['sections'][0]['bullets'][0], $payload['copy']['sections'][0]['bullets'][0]);
    }

    #[Test]
    public function the_features_overview_with_one_value_translated_shows_english_for_the_rest(): void
    {
        app(LocalizationService::class)->writeNamespace('de', 'features-index', ['eyebrow' => 'Funktionen']);

        $html = view('marketing.features')->render();
        $payload = $this->payload($html, 'marketing-features-index-props');
        $english = require lang_path('en/features-index.php');

        $this->assertSame('Funktionen', $payload['copy']['eyebrow']);
        $this->assertSame($english['hero'], $payload['copy']['hero']);
        $this->assertCount(count($english['categories']), $payload['categories']);
        $this->assertSame($english['categories'][0]['title'], $payload['categories'][0]['title']);
        $this->assertStringContainsString(e($english['meta']['title']), $html);
    }

    private function payload(string $html, string $scriptId): array
    {
        $this->assertSame(1, preg_match('/<script id="'.$scriptId.'"[^>]*>(.*?)<\/script>/s', $html, $matches));

        return json_decode($matches[1], true, 512, JSON_THROW_ON_ERROR);
    }
}
