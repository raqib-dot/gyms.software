<?php

namespace Tests\Feature;

use App\Services\LocaleResolver;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class PublicMarketingSeoCoverageTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new ViewErrorBag);
    }

    public function test_every_indexable_public_page_has_distinct_complete_metadata(): void
    {
        app()->setLocale('en');
        $titles = [];
        $descriptions = [];

        foreach (array_merge(...array_values(config('sitemap.sections'))) as $routeName) {
            $view = match ($routeName) {
                'home.localized' => 'welcome',
                'contact.localized' => 'legal.contact',
                default => Route::getRoutes()->getByName($routeName)->defaults['view'],
            };
            $xpath = $this->page($view);
            $title = $xpath->evaluate('string(//head/title)');
            $description = $this->meta($xpath, 'description');
            $keywords = $this->meta($xpath, 'keywords');
            $this->assertNotSame('', $title, $routeName);
            $this->assertNotSame('', $description, $routeName);
            $this->assertNotSame('', $keywords, $routeName.' needs keywords');
            $this->assertDoesNotMatchRegularExpression('/\bsaas\b/i', $title.' '.$description.' '.$keywords, $routeName);
            foreach (['description', 'keywords'] as $name) {
                $this->assertSame(1, $xpath->query('//head/meta[@name="'.$name.'"]')->length, $routeName);
            }
            $this->assertSame($title, $xpath->evaluate('string(//meta[@property="og:title"]/@content)'), $routeName);
            $this->assertSame($description, $this->meta($xpath, 'twitter:description'), $routeName);
            $this->assertSame(route($routeName, ['locale' => 'en']), $xpath->evaluate('string(//link[@rel="canonical"]/@href)'), $routeName);
            $this->assertSame('index, follow, max-image-preview:large', $this->meta($xpath, 'robots'), $routeName);
            $titles[] = $title;
            $descriptions[] = $description;
        }

        $this->assertCount(count($titles), array_unique($titles));
        $this->assertCount(count($descriptions), array_unique($descriptions));
    }

    public function test_homepage_targets_gym_owners_in_every_supported_language(): void
    {
        $resolver = app(LocaleResolver::class);
        foreach ($resolver->supportedLocales() as $locale) {
            app()->setLocale($locale);
            $xpath = $this->page('welcome');
            $catalog = require lang_path($locale.'/public-seo.php');
            $this->assertSame($catalog['home']['title'], $xpath->evaluate('string(//head/title)'));
            $this->assertSame($catalog['home']['description'], $this->meta($xpath, 'description'));
            $this->assertStringNotContainsString('public-seo.', $this->meta($xpath, 'keywords'));
            $this->assertSame(count($resolver->supportedLocales()) + 1, $xpath->query('//link[@rel="alternate"]')->length);
            if ($locale !== 'en') {
                $this->assertNotSame(__('public-seo.home.description', [], 'en'), $catalog['home']['description']);
            }
        }
        app()->setLocale('en');
        $this->assertSame('Gym Management Software for Gym Owners | Gyms Software', $this->page('welcome')->evaluate('string(//head/title)'));
    }

    public function test_feature_and_solution_keywords_are_localized_and_downloads_stay_noindex(): void
    {
        foreach (app(LocaleResolver::class)->supportedLocales() as $locale) {
            app()->setLocale($locale);
            $catalog = require lang_path($locale.'/public-seo.php');
            foreach ($catalog['keywords'] as $key => $keywords) {
                $this->assertGreaterThanOrEqual(3, count($keywords), $locale.' '.$key);
                $this->assertDoesNotMatchRegularExpression('/\bsaas\b/i', implode(', ', $keywords));
            }
            $this->assertSame(implode(', ', $catalog['keywords']['membership-management']), $this->meta($this->page('marketing.features.membership-management-software'), 'keywords'));
            $this->assertSame(implode(', ', $catalog['keywords']['gyms']), $this->meta($this->page('marketing.gyms'), 'keywords'));
            $download = $this->page('marketing.downloads', ['apps' => []]);
            $this->assertSame('noindex, nofollow, noarchive', $this->meta($download, 'robots'));
            $this->assertSame(implode(', ', $catalog['keywords']['downloads']), $this->meta($download, 'keywords'));
        }
    }

    private function page(string $view, array $data = []): \DOMXPath
    {
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="UTF-8">'.view($view, $data)->render());

        return new \DOMXPath($document);
    }

    private function meta(\DOMXPath $xpath, string $name): string
    {
        return $xpath->evaluate('string(//head/meta[@name="'.$name.'"]/@content)');
    }
}
