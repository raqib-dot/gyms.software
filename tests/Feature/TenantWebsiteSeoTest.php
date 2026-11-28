<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantWebsiteSeoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);
        $this->withoutVite();
        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
        ]);
    }

    public function test_custom_domain_uses_its_saved_homepage_metadata_and_social_image(): void
    {
        $this->createGym('flex-fitness', 'Flex Fitness Gym', [
            'image' => '/storage/website/1/flex-og.jpg',
            'image_alt' => 'Flex Fitness Gym in Birmingham',
            'pages' => ['home' => [
                'title' => 'Flex Fitness Gym Birmingham | Strength & Fitness',
                'description' => 'Train at Flex Fitness Gym on Moseley Street in Birmingham.',
                'keywords' => 'Flex Fitness Gym, gym Birmingham, strength training',
            ]],
        ], 'flexfitnessgym.uk');

        $meta = $this->metadata('https://flexfitnessgym.uk/');
        $this->assertSame('Flex Fitness Gym Birmingham | Strength & Fitness', $meta['title']);
        $this->assertSame('Train at Flex Fitness Gym on Moseley Street in Birmingham.', $meta['description']);
        $this->assertSame('Flex Fitness Gym, gym Birmingham, strength training', $meta['keywords']);
        $this->assertSame('https://flexfitnessgym.uk/storage/website/1/flex-og.jpg', $meta['og:image']);
        $this->assertSame($meta['og:image'], $meta['twitter:image']);
        $this->assertSame($meta['title'], $meta['og:title']);
        $this->assertSame($meta['description'], $meta['twitter:description']);
        $this->assertSame('Flex Fitness Gym in Birmingham', $meta['og:image:alt']);
        $this->assertSame('1200', $meta['og:image:width']);
        $this->assertSame('630', $meta['og:image:height']);
    }

    public function test_homepage_overrides_do_not_replace_other_pages_or_other_gyms(): void
    {
        $this->createGym('first-gym', 'First Gym', [
            'image' => '/storage/website/first-og.jpg',
            'pages' => ['home' => ['title' => 'First Gym Custom Home', 'description' => 'Home only.']],
        ]);
        $this->createGym('second-gym', 'Second Gym');

        $contact = $this->metadata('https://first-gym.gyms.software/contact');
        $this->assertStringContainsString('Contact', $contact['title']);
        $this->assertNotSame('Home only.', $contact['description']);
        $this->assertSame('https://first-gym.gyms.software/storage/website/first-og.jpg', $contact['og:image']);

        $other = $this->metadata('https://second-gym.gyms.software/');
        $this->assertSame('Second Gym', $other['title']);
        $this->assertStringContainsString('Second Gym is a serious strength', $other['description']);
        $this->assertStringContainsString('/images/og-banner.jpg', $other['og:image']);
    }

    public function test_blank_overrides_preserve_template_defaults(): void
    {
        $this->createGym('blank-seo', 'Blank SEO Gym', [
            'image' => ' ',
            'pages' => ['home' => ['title' => ' ', 'description' => '', 'keywords' => ' ']],
        ]);
        $meta = $this->metadata('https://blank-seo.gyms.software/');
        $this->assertSame('Blank SEO Gym', $meta['title']);
        $this->assertStringContainsString('Blank SEO Gym is a serious strength', $meta['description']);
        $this->assertStringContainsString('strength and conditioning gym', $meta['keywords']);
        $this->assertStringContainsString('/images/og-banner.jpg', $meta['og:image']);
    }

    public function test_custom_favicons_and_manifest_follow_the_tenant_across_pages(): void
    {
        $flex = $this->createGym('flex-fitness', 'Flex Fitness Gym', [
            'favicon_path' => '/storage/website/1/branding/20260925/',
        ], 'flexfitnessgym.uk');
        $premium = $this->createGym('premium-fitness', 'Premium Fitness', [
            'favicon_path' => '/storage/website/2/branding/20260925',
        ], 'premiumfitness.one');
        foreach ([$flex, $premium] as $gym) {
            MembershipPlan::factory()->create(['gym_id' => $gym->id]);
        }

        foreach (['flexfitnessgym.uk' => 1, 'premiumfitness.one' => 2] as $domain => $gymId) {
            foreach (['/', '/facilities', '/memberships', '/contact'] as $page) {
                $response = $this->followingRedirects()->get('https://'.$domain.$page);
                $this->assertSame(200, $response->status(), $domain.$page);
                $base = 'https://'.$domain.'/storage/website/'.$gymId.'/branding/20260925/';
                foreach ([16, 32, 180, 192, 512] as $size) {
                    $response->assertSee('href="'.$base.'favicon-'.$size.'x'.$size.'.png', false);
                }
                $response->assertSee('<link rel="apple-touch-icon" sizes="180x180" href="'.$base.'favicon-180x180.png', false);
                $response->assertSee('<link rel="manifest" href="'.$base.'site.webmanifest', false);
                $response->assertDontSee('href="https://'.$domain.'/favicon-', false);
                $response->assertDontSee('/website/'.($gymId === 1 ? 2 : 1).'/branding/', false);
            }
        }
    }

    public function test_unconfigured_and_blank_favicon_settings_retain_platform_icons(): void
    {
        $this->createGym('default-icons', 'Default Icons');
        $this->createGym('blank-icons', 'Blank Icons', ['favicon_path' => ' ']);

        foreach (['default-icons', 'blank-icons'] as $subdomain) {
            $origin = 'https://'.$subdomain.'.gyms.software';
            $response = $this->followingRedirects()->get($origin.'/')->assertOk();
            $response->assertSee('href="'.$origin.'/favicon-32x32.png', false);
            $response->assertSee('<link rel="manifest" href="'.$origin.'/site.webmanifest', false);
        }
    }

    private function metadata(string $url): array
    {
        $html = $this->followingRedirects()->get($url)->assertOk()->getContent();
        $document = new \DOMDocument;
        @$document->loadHTML('<?xml encoding="utf-8" ?>'.$html);
        $xpath = new \DOMXPath($document);
        $result = ['title' => $xpath->evaluate('string(//title)')];
        foreach ($xpath->query('//meta[@name or @property]') as $element) {
            $result[$element->getAttribute('name') ?: $element->getAttribute('property')] = $element->getAttribute('content');
        }

        return $result;
    }

    private function createGym(string $subdomain, string $name, array $seo = [], ?string $domain = null): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'seo-'.str()->uuid(), 'name' => 'Website SEO',
            'is_active' => true, 'is_public' => false, 'currency' => 'GBP',
            'price' => 0, 'billing_period' => 'monthly',
            'features' => ['website_enabled' => true], 'limits' => [],
        ]);

        return Gym::factory()->create([
            'subdomain' => $subdomain, 'name' => $name, 'custom_domain' => $domain,
            'is_active' => true, 'gym_package_id' => $package->id, 'subscription_status' => 'active',
            'settings' => [
                'website' => ['status' => 'published', 'template_key' => 'strength', 'seo' => $seo],
                'package_assignment' => ['gym_package_id' => $package->id, 'effective_package_id' => $package->id],
            ],
        ]);
    }
}
