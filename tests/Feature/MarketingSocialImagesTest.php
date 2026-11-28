<?php

namespace Tests\Feature;

use App\Support\Marketing\HeaderNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Blade;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MarketingSocialImagesTest extends TestCase
{
    private const PAGES = [
        'welcome' => 'home',
        'plans' => 'pricing',
        'marketing.resources' => 'resources',
        'marketing.features' => 'features',
        'marketing.solutions' => 'solutions',
        'marketing.features.membership-management-software' => 'features-membership-management',
        'marketing.features.branded-mobile-app' => 'features-branded-mobile-app',
        'marketing.features.class-scheduling' => 'features-class-scheduling',
        'marketing.features.member-crm' => 'features-member-crm',
        'marketing.features.staff-management' => 'features-staff-management',
        'marketing.features.cloud-access-control' => 'features-access-control',
        'marketing.features.billing-and-payments' => 'features-billing-and-payments',
        'marketing.features.reports' => 'features-reports',
        'marketing.features.multi-location' => 'features-multi-location',
        'marketing.gyms' => 'solutions-gyms',
        'marketing.fitness' => 'solutions-fitness',
        'marketing.yoga' => 'solutions-yoga',
        'marketing.pilates' => 'solutions-pilates',
        'marketing.personal-training' => 'solutions-personal-training',
        'marketing.boxing' => 'solutions-boxing',
        'marketing.cycling' => 'solutions-cycling',
        'marketing.martial-arts' => 'solutions-martial-arts',
        'marketing.wellness' => 'solutions-wellness',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new \Illuminate\Support\ViewErrorBag());
    }

    #[Test]
    public function every_marketing_page_has_a_distinct_social_image_in_each_locale(): void
    {
        foreach (['en', 'fr'] as $locale) {
            app()->setLocale($locale);
            $images = [];
            foreach (self::PAGES as $view => $slug) {
                $html = view($view)->render();
                $document = new \DOMDocument;
                @$document->loadHTML($html);
                $xpath = new \DOMXPath($document);
                $meta = static fn (string $attribute, string $name): string => $xpath->evaluate('string(//meta[@'.$attribute.'="'.$name.'"]/@content)');
                $image = $meta('property', 'og:image');
                $this->assertStringStartsWith(asset('images/og/'.$slug.'.jpg').'?v=', $image, $view.' '.$locale);
                $this->assertSame($image, $meta('name', 'twitter:image'));
                $this->assertSame('image/jpeg', $meta('property', 'og:image:type'));
                $this->assertSame('1200', $meta('property', 'og:image:width'));
                $this->assertSame('630', $meta('property', 'og:image:height'));
                $this->assertNotSame('', $meta('property', 'og:image:alt'));
                $this->assertSame($meta('property', 'og:image:alt'), $meta('name', 'twitter:image:alt'));
                $this->assertSame(1, $xpath->query('//meta[@property="og:image"]')->length);
                $images[] = $image;
            }
            $this->assertCount(count(self::PAGES), array_unique($images));
        }
    }

    #[Test]
    public function all_images_are_valid_share_sized_jpegs_and_cover_the_navigation(): void
    {
        $navigationViews = [];
        foreach (['platform', 'solutions'] as $menu) {
            $navigation = HeaderNavigation::menus('en')[$menu];
            $urls = [$navigation['overviewUrl']];
            foreach ($navigation['groups'] as $group) {
                $urls = array_merge($urls, array_column($group['links'], 'href'));
            }
            foreach ($urls as $url) {
                $route = app('router')->getRoutes()->match(Request::create($url));
                $navigationViews[] = $route->defaults['view'];
            }
        }
        $menuViews = array_diff(array_keys(self::PAGES), ['welcome', 'plans', 'marketing.resources']);
        $this->assertEqualsCanonicalizing($menuViews, $navigationViews);
        foreach (self::PAGES as $slug) {
            $path = public_path('images/og/'.$slug.'.jpg');
            $this->assertFileExists($path);
            $size = getimagesize($path);
            $this->assertSame([1200, 630, IMAGETYPE_JPEG], array_slice($size, 0, 3), $slug);
            $this->assertLessThan(500_000, filesize($path), $slug.' should remain lightweight');
        }
    }

    #[Test]
    public function the_shared_seo_component_keeps_its_default_and_explicit_image_behavior(): void
    {
        $default = Blade::render('<x-seo-meta title="Other page" />');
        $this->assertStringContainsString('content="'.asset('images/og-banner.jpg').'?v=', $default);
        $custom = Blade::render('<x-seo-meta title="Custom page" image="https://example.com/custom.jpg" image-alt="Custom artwork" />');
        $this->assertStringContainsString('<meta property="og:image" content="https://example.com/custom.jpg">', $custom);
        $this->assertStringContainsString('<meta property="og:image:alt" content="Custom artwork">', $custom);
    }
}
