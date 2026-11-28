<?php

namespace Tests\Feature;

use App\Services\LocaleResolver;
use App\Services\SignupAvailabilityService;
use DOMDocument;
use DOMXPath;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class CustomerPageLocalizationTest extends TestCase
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

    public function test_customers_localizes_server_metadata_workflows_and_previews_with_stable_ids(): void
    {
        app('translator')->addLines(['customers-page.text' => [
            'Customer Stories | Gyms Software' => 'Témoignages | Gyms Software',
            'What changes when a gym moves check-ins, member records, billing, classes and follow-ups onto gyms.software.' => 'Les changements avec gyms.software.',
            'Independent gym' => 'Salle indépendante',
            'Gym workflows' => 'Activités de la salle',
            'Revenue trend' => 'Évolution du revenu',
            'This week' => 'Cette semaine',
            ':member checked in' => ':member est arrivé',
            'Direct debit failed - :member' => 'Prélèvement échoué - :member',
            '+:percent% vs last week' => '+:percent% par rapport à la semaine dernière',
        ]], 'fr');
        $html = view('marketing.customers')->render();
        $xpath = $this->xpath($html);
        $this->assertSame('Témoignages | Gyms Software', $xpath->query('//title')->item(0)->textContent);
        $this->assertSame('Les changements avec gyms.software.', $xpath->query('//meta[@name="description"]')->item(0)->getAttribute('content'));
        $this->assertCount(1, $xpath->query('//nav[@aria-label="Activités de la salle"]'));
        $this->assertCount(1, $xpath->query('//svg[@aria-label="Évolution du revenu"]'));
        $this->assertCount(1, $xpath->query('//a[@href="#workflow-independent-gym" and text()="Salle indépendante"]'));
        $this->assertCount(1, $xpath->query('//article[@id="workflow-independent-gym"]//h3[text()="Salle indépendante"]'));
        $this->assertStringContainsString('Cette semaine', $html);
        $this->assertStringContainsString('Sarah Mitchell est arrivé', $html);
        $this->assertStringContainsString('Prélèvement échoué - James Parker', $html);
        $this->assertStringContainsString('+14% par rapport à la semaine dernière', $html);
        $this->assertStringContainsString('£12,430', $html);
        $this->assertStringContainsString('/fr/customers', $html);
    }

    public function test_every_customer_source_phrase_is_used_in_the_server_response(): void
    {
        $this->assertFileExists(lang_path('en/customers-page.php'));
        $source = (require lang_path('en/customers-page.php'))['text'];
        $copy = [];
        foreach ($source as $key => $value) {
            $copy[$key] = 'CUSTOMER_COPY_'.md5($key).'_END';
        }
        app('translator')->addLines(['customers-page.text' => $copy], 'fr');
        $html = view('marketing.customers')->render();
        foreach ($copy as $key => $value) {
            $this->assertTrue(str_contains($html, $value), 'Unused source phrase: '.$key);
        }
    }

    public function test_arabic_customer_document_has_direction_and_safe_rich_text(): void
    {
        app()->setLocale('ar');
        app('translator')->addLines(['customers-page.text' => [
            'What changes when a gym :open_1:moves onto gyms.software.:close_1:' => 'اختبار <img src=x> :open_1:gyms.software:close_1:',
        ]], 'ar');
        $xpath = $this->xpath(view('marketing.customers')->render());
        $this->assertCount(1, $xpath->query('//html[@lang="ar" and @dir="rtl"]'));
        $this->assertCount(0, $xpath->query('//h1//img'));
        $this->assertCount(1, $xpath->query('//h1/span[@class="mk-gradient"]'));
        $this->assertStringContainsString('<img src=x>', $xpath->query('//h1')->item(0)->textContent);
        $this->assertCount(1, $xpath->query('//link[@rel="canonical" and contains(@href, "/ar/customers")]'));
    }

    public function test_customer_catalogs_cover_every_locale_and_preserve_placeholders(): void
    {
        $source = (require lang_path('en/customers-page.php'))['text'];
        foreach (app(LocaleResolver::class)->supportedLocales() as $locale) {
            $this->assertFileExists(lang_path($locale.'/customers-page.php'), $locale);
            $copy = (require lang_path($locale.'/customers-page.php'))['text'];
            $this->assertSame(array_keys($source), array_keys($copy), $locale);
            foreach ($source as $key => $value) {
                $this->assertNotSame('', trim($copy[$key]), $locale.': '.$key);
                preg_match_all('/:(?:open|close)_\d+:|:[a-z_][a-z_0-9]*/', $value, $expected);
                preg_match_all('/:(?:open|close)_\d+:|:[a-z_][a-z_0-9]*/', $copy[$key], $actual);
                sort($expected[0]);
                sort($actual[0]);
                $this->assertSame($expected[0], $actual[0], $locale.': '.$key);
                $this->assertDoesNotMatchRegularExpression('/:open_(\d+):\s*:close_\1:/u', $copy[$key], $locale.': '.$key);
            }
            if ($locale !== 'en') {
                $this->assertNotSame($source['Customer workflows'], $copy['Customer workflows'], $locale);
            }
        }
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
