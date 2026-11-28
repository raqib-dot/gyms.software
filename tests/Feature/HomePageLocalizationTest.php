<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Services\LocaleResolver;
use Tests\TestCase;

class HomePageLocalizationTest extends TestCase
{
    public function test_home_localizes_metadata_fallback_and_package_copy_without_changing_package_data(): void
    {
        $source = (require lang_path('en/home-page.php'))['text'];
        app('translator')->addLines(['home-page.text' => array_map(fn ($text) => 'LOCALIZED '.$text, $source)], 'fr');
        app('translator')->addLines(['public-seo.home' => [
            'title' => 'LOCALIZED Gym Management Software | Gyms Software',
            'description' => 'LOCALIZED Memberships, billing, bookings and access control.',
        ]], 'fr');
        app()->setLocale('fr');
        $package = new GymPackage;
        $package->forceFill([
            'id' => 801, 'code' => 'custom', 'name' => 'Owner package', 'description' => 'Owner description',
            'is_active' => true, 'is_public' => true, 'currency' => 'USD', 'price' => 100, 'annual_price' => 960,
            'billing_period' => 'monthly', 'features' => ['classes' => true],
            'limits' => ['max_members' => 123, 'max_gyms' => null, 'max_classes' => 20],
        ]);

        $html = view('welcome', ['publicMarketingPackages' => collect([$package])])->render();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.$html);
        $xpath = new \DOMXPath($document);
        $payload = json_decode($xpath->query('//script[@id="marketing-home-props"]')->item(0)->textContent, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame('LOCALIZED Run a more professional gym.', $payload['hero']['title']);
        $this->assertSame('LOCALIZED Starting today.', $payload['hero']['highlight']);
        $this->assertSame('Owner package', $payload['packages'][0]['name']);
        $this->assertSame('Owner description', $payload['packages'][0]['description']);
        $this->assertSame('100', $payload['packages'][0]['price']);
        $this->assertSame('80', $payload['packages'][0]['yearly']['price']);
        $this->assertSame(20, $payload['packages'][0]['yearly']['savingsPercent']);
        $this->assertSame('LOCALIZED Start on Owner package', $payload['packages'][0]['ctaLabel']);
        $this->assertSame('LOCALIZED Members', $payload['packages'][0]['features'][0]['label']);
        $this->assertSame('LOCALIZED 123 members', $payload['packages'][0]['features'][0]['value']);
        $this->assertSame('LOCALIZED Unlimited gyms', $payload['packages'][0]['features'][1]['value']);
        $this->assertStringStartsWith('LOCALIZED ', $payload['trialDescription']);
        $this->assertStringContainsString('package=801', $payload['packages'][0]['signupUrl']);
        $this->assertStringContainsString('/fr/features', $payload['urls']['features']);
        foreach (['All-in-one gym management software', 'Owner Dashboard', 'Feature breakdown', 'Plans and pricing', 'Book live demo'] as $copy) {
            $this->assertStringContainsString('LOCALIZED '.$copy, $html);
        }
        $this->assertStringStartsWith('LOCALIZED ', $xpath->query('//title')->item(0)->textContent);
        $this->assertStringStartsWith('LOCALIZED ', $xpath->query('//meta[@name="description"]/@content')->item(0)->nodeValue);
        $this->assertStringStartsWith('LOCALIZED ', $xpath->query('//meta[@property="og:image:alt"]/@content')->item(0)->nodeValue);
        $this->assertStringContainsString('"description":"LOCALIZED Memberships, billing, bookings and access control."', $html);
        $this->assertStringContainsString('dir="ltr"', $html);
    }

    public function test_each_supported_locale_has_complete_home_copy_and_preserves_placeholders(): void
    {
        $source = (require lang_path('en/home-page.php'))['text'];
        foreach (app(LocaleResolver::class)->supportedLocales() as $locale) {
            $path = lang_path($locale.'/home-page.php');
            $this->assertFileExists($path, $locale);
            $copy = (require $path)['text'];
            $this->assertSame(array_keys($source), array_keys($copy), $locale);
            foreach ($source as $key => $value) {
                $this->assertIsString($copy[$key]);
                $this->assertNotSame('', trim($copy[$key]), $locale.': '.$key);
                preg_match_all('/:[A-Za-z][A-Za-z0-9_]*/', $value, $expected);
                preg_match_all('/:[A-Za-z][A-Za-z0-9_]*/', $copy[$key], $actual);
                sort($expected[0]);
                sort($actual[0]);
                $this->assertSame($expected[0], $actual[0], $locale.': '.$key);
            }
            if ($locale !== 'en') {
                $this->assertNotSame($source['Everything in one system'], $copy['Everything in one system'], $locale);
                $this->assertNotSame($source['All the tools you need to manage members, take payments, schedule classes and grow your gym — in one connected platform.'], $copy['All the tools you need to manage members, take payments, schedule classes and grow your gym — in one connected platform.'], $locale);
            }
        }
    }
}
