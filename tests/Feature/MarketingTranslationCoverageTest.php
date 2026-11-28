<?php

namespace Tests\Feature;

use App\Services\LocaleResolver;
use Tests\TestCase;

class MarketingTranslationCoverageTest extends TestCase
{
    public function test_all_marketing_catalogs_are_complete_in_every_supported_locale(): void
    {
        $files = array_merge(
            glob(lang_path('en/*-feature.php')),
            glob(lang_path('en/*-solutions.php')),
            array_map(fn ($name) => lang_path('en/'.$name.'.php'), ['features-index', 'marketing-ui', 'marketing-shell', 'pricing-page', 'marketing-waitlist']),
        );
        $this->assertCount(23, $files);
        foreach (app(LocaleResolver::class)->supportedLocales() as $locale) {
            if ($locale === 'en') {
                continue;
            }
            foreach ($files as $file) {
                $target = lang_path($locale.'/'.basename($file));
                $this->assertFileExists($target, 'Missing '.$locale.' catalog: '.basename($file));
                $english = require $file;
                $localized = require $target;
                $this->assertCatalogParity($english, $localized, $locale.'/'.basename($file));
                if (isset($english['hero']['body'])) {
                    $this->assertNotSame($english['hero']['body'], $localized['hero']['body'], $target.' uses an English hero');
                }
                if (isset($english['description'])) {
                    $this->assertNotSame($english['description'], $localized['description'], $target.' uses an English description');
                }
            }
        }
    }

    private function assertCatalogParity(array $english, array $localized, string $path): void
    {
        $this->assertSame(array_keys($english), array_keys($localized), $path);
        foreach ($english as $key => $value) {
            $target = $localized[$key];
            $label = $path.'.'.$key;
            if (is_array($value)) {
                $this->assertIsArray($target, $label);
                $this->assertCatalogParity($value, $target, $label);

                continue;
            }
            $this->assertSame(gettype($value), gettype($target), $label);
            if (! is_string($value)) {
                continue;
            }
            if (trim($value) === '') {
                $this->assertSame($value, $target, $label);

                continue;
            }
            $this->assertNotSame('', trim($target), $label);
            if (in_array($key, ['id', 'icon', 'target', 'anchor', 'route', 'slug', 'image', 'name', 'initials'], true)) {
                $this->assertSame($value, $target, 'Structural value changed: '.$label);
            }
            preg_match_all('/:[a-zA-Z][a-zA-Z0-9_]*/', $value, $sourceSlots);
            preg_match_all('/:[a-zA-Z][a-zA-Z0-9_]*/', $target, $targetSlots);
            sort($sourceSlots[0]);
            sort($targetSlots[0]);
            $this->assertSame($sourceSlots[0], $targetSlots[0], 'Placeholders changed: '.$label);
        }
    }

    public function test_public_ui_catalog_is_safely_serialized_for_the_active_locale(): void
    {
        app('translator')->addLines(['marketing-waitlist.text' => ['Close' => 'Fermer </script> & continuer']], 'fr');
        app()->setLocale('fr');
        $html = view('marketing.partials.ui-translations')->render();
        $this->assertStringContainsString('id="marketing-ui-translations"', $html);
        $this->assertStringNotContainsString('Fermer </script>', $html);
        preg_match('/<script[^>]+>(.*?)<\/script>/s', $html, $match);
        $catalog = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Fermer </script> & continuer', $catalog['Close']);
    }
}
