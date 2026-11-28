<?php

namespace Tests\Feature;

use App\Services\LocaleResolver;
use App\Services\SignupAvailabilityService;
use App\Support\Kiosk\KioskAppFlavors;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class ResourcePageLocalizationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new ViewErrorBag);
        app()->instance(SignupAvailabilityService::class, new class extends SignupAvailabilityService
        {
            public function isOpen(): bool
            {
                return true;
            }

            public function closedMessage(): string
            {
                return '';
            }
        });
        app()->setLocale('fr');
    }

    public function test_resource_pages_translate_server_rendered_copy_metadata_and_accessibility(): void
    {
        $cases = [
            'marketing.resources' => ['Help with everyday tasks', 'Resources, help and industry insights | Gyms Software'],
            'marketing.about' => ['Understanding the gyms we serve.', 'Keep each member’s contact details, membership, attendance, notes and payment history together so authorised staff can find the information they need.'],
            'marketing.help-center' => ['How does the 14-day trial work?', 'The trial costs $13.99 USD and gives you 14 days to try your chosen plan. Cancel before day 14 and you pay nothing more. If you continue, your selected plan, billing period and optional add-ons determine the subscription price.'],
            'marketing.blog.index' => ['Read clear guides to fitness industry reports, member retention and UK membership prices, with practical context for running your gym.', 'A guide to the growth in UK club membership, visits and income during 2025, as reported by ukactive in 2026.'],
            'marketing.blog.uk-fitness-market-2026' => ['More articles', 'Sources and reporting periods'],
            'marketing.blog.member-retention-benchmark-2026' => ['Members training together in a gym community', 'Before comparing your gym with a published benchmark, check the reporting period, sample and calculation. Membership type, contract length and the mix of facilities can all affect the comparison. An international average is a starting point for questions, rather than a target every gym should adopt.'],
            'marketing.blog.uk-gym-membership-prices-2026' => ['Build a clear membership offer', 'Make membership billing easier to manage.'],
        ];
        foreach ($cases as $view => $phrases) {
            $copy = array_combine($phrases, array_map(fn ($key) => 'Texte traduit '.md5($key), $phrases));
            app('translator')->addLines(['resources-page.text' => $copy], 'fr');
            $html = view($view)->render();
            foreach ($copy as $source => $translation) {
                $this->assertStringContainsString($translation, $html, $view.': '.$source);
                $this->assertStringNotContainsString(e($source), $html, $view.': '.$source);
            }
            $this->assertStringContainsString('/fr/resources', $html);
        }
    }

    public function test_download_gate_and_unlocked_catalog_use_complete_translated_phrases(): void
    {
        app('translator')->addLines(['resources-page.text' => [
            'Enter the download password' => 'Saisissez le mot de passe',
            'Available kiosk apps' => 'Applications disponibles',
            'Members sign in here at the door.' => 'Les membres entrent ici.',
            'Download :app APK' => 'Télécharger le fichier APK :app',
            'Android :version or newer' => 'Android :version ou version ultérieure',
            'Not yet available' => 'Pas encore disponible',
        ]], 'fr');
        $gate = view('marketing.downloads', ['unlocked' => false, 'passwordConfigured' => true, 'kiosks' => []])->render();
        $this->assertStringContainsString('Saisissez le mot de passe', $gate);
        $this->assertStringContainsString('aria-label="Applications disponibles"', $gate);
        $catalog = view('marketing.downloads', ['unlocked' => true, 'passwordConfigured' => true, 'kiosks' => [
            ['type' => 'check_in', 'appName' => 'Check In', 'description' => 'Members sign in here at the door.', 'release' => [
                'appName' => 'Check In', 'versionName' => '1.4.0', 'size' => '2 MB', 'minAndroidVersion' => '8.0',
            ]],
            ['type' => 'check_out', 'appName' => 'Check Out', 'description' => 'Members check out here as they leave.', 'release' => null],
        ]])->render();
        $this->assertStringContainsString('Les membres entrent ici.', $catalog);
        $this->assertStringContainsString('Télécharger le fichier APK Check In', $catalog);
        $this->assertStringContainsString('Android 8.0 ou version ultérieure', $catalog);
        $this->assertStringContainsString('Pas encore disponible', $catalog);
        $this->assertStringContainsString('/resources/downloads/kiosks/check_in/download', $catalog);
    }

    public function test_resource_catalogs_cover_every_locale_and_preserve_placeholders(): void
    {
        $this->assertFileExists(lang_path('en/resources-page.php'));
        $source = (require lang_path('en/resources-page.php'))['text'];
        foreach (app(LocaleResolver::class)->supportedLocales() as $locale) {
            $this->assertFileExists(lang_path($locale.'/resources-page.php'), $locale);
            $copy = (require lang_path($locale.'/resources-page.php'))['text'];
            $this->assertSame(array_keys($source), array_keys($copy), $locale);
            foreach ($source as $key => $value) {
                $this->assertNotSame('', trim($copy[$key]), $locale.': '.$key);
                preg_match_all('/:(?:open|close)_\d+:|:[a-z_][a-z_0-9]*/', $value, $expected);
                preg_match_all('/:(?:open|close)_\d+:|:[a-z_][a-z_0-9]*/', $copy[$key], $actual);
                sort($expected[0]);
                sort($actual[0]);
                $this->assertSame($expected[0], $actual[0], $locale.': '.$key);
            }
            if ($locale !== 'en') {
                $this->assertNotSame($source['Sources and definitions'], $copy['Sources and definitions'], $locale);
            }
        }
    }

    public function test_every_resource_phrase_is_used_by_the_server_rendered_views(): void
    {
        $source = (require lang_path('en/resources-page.php'))['text'];
        $translated = [];
        foreach ($source as $key => $value) {
            $translated[$key] = 'RESOURCE_COPY_'.md5($key).'_END';
        }
        app('translator')->addLines(['resources-page.text' => $translated], 'fr');
        $html = '';
        foreach ($this->resourceViews() as $view) {
            $html .= view($view, $this->downloadData())->render();
        }
        foreach ([true, false] as $configured) {
            $html .= view('marketing.downloads', ['unlocked' => false, 'passwordConfigured' => $configured, 'kiosks' => []])->render();
        }
        $controllerMessages = [
            'Too many password attempts. Please try again in a minute.',
            'The download password is incorrect. Please try again.',
            'Please enter the download password.',
            'The download password must be text.',
            'The download password must not exceed :max characters.',
        ];
        foreach ($translated as $key => $value) {
            if (! in_array($key, $controllerMessages, true)) {
                $this->assertTrue(str_contains($html, $value), 'Source phrase is not rendered: '.$key);
            }
        }
    }

    public function test_rich_translations_escape_html_and_preserve_only_view_owned_markup(): void
    {
        app('translator')->addLines(['resources-page.text' => [
            'Help and insights for :open_1:running your gym.:close_1:' => 'Conseils <img src=x onerror=alert(1)> :open_1:pour votre salle.:close_1:',
            'Need a hand? Visit the :open_1:Help Center:close_1: or :open_2:contact our team:close_2:.' => ':open_2:Contactez-nous:close_2: ou consultez :open_1:le centre d’aide:close_1:.',
        ]], 'fr');
        $resource = $this->xpath(view('marketing.resources')->render());
        $this->assertCount(0, $resource->query('//h1//img'));
        $this->assertCount(1, $resource->query('//h1/span[@class="mk-gradient"]'));
        $this->assertStringContainsString('<img src=x onerror=alert(1)>', $resource->query('//h1')->item(0)->textContent);
        $downloads = $this->xpath(view('marketing.downloads', $this->downloadData())->render());
        $this->assertCount(1, $downloads->query('//p/a[text()="Contactez-nous" and contains(@href, "/fr/contact")]'));
        $this->assertCount(1, $downloads->query('//p/a[text()="le centre d’aide" and contains(@href, "/fr/resources/help-center")]'));
    }

    public function test_all_resource_documents_set_arabic_language_and_direction(): void
    {
        app()->setLocale('ar');
        foreach ($this->resourceViews() as $view) {
            $document = $this->xpath(view($view, $this->downloadData())->render());
            $this->assertCount(1, $document->query('//html[@lang="ar" and @dir="rtl"]'), $view);
            $this->assertCount(1, $document->query('//link[@rel="canonical" and contains(@href, "/ar/resources")]'), $view);
        }
    }

    private function resourceViews(): array
    {
        return ['marketing.resources', 'marketing.about', 'marketing.help-center', 'marketing.downloads',
            'marketing.blog.index', 'marketing.blog.uk-fitness-market-2026',
            'marketing.blog.member-retention-benchmark-2026', 'marketing.blog.uk-gym-membership-prices-2026'];
    }

    private function downloadData(): array
    {
        return ['unlocked' => true, 'passwordConfigured' => true, 'kiosks' => array_map(fn ($type) => [
            'type' => $type, 'appName' => KioskAppFlavors::appName($type),
            'description' => KioskAppFlavors::description($type), 'release' => $type === 'check_out' ? null : [
                'appName' => KioskAppFlavors::appName($type), 'versionName' => '1.4.0', 'size' => '2 MB',
                'minAndroidVersion' => '8.0', 'publishedAt' => '2026-09-15', 'releaseNotes' => 'Release notes from the administrator.',
            ],
        ], KioskAppFlavors::types())];
    }

    private function xpath(string $html): DOMXPath
    {
        $document = new DOMDocument;
        $previous = libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="UTF-8">'.$html, LIBXML_NONET);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        return new DOMXPath($document);
    }
}
