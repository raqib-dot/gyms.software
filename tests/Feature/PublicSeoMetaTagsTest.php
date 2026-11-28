<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PublicSeoMetaTagsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function public_marketing_and_legal_pages_include_seo_and_social_meta_tags(): void
    {
        $this->seedAdminNode();

        $baseUrl = rtrim((string) config('app.url', 'http://localhost'), '/');

        $pages = [
            ['uri' => '/', 'canonical' => $baseUrl . '/en'],
            ['uri' => '/en/privacy', 'canonical' => $baseUrl . '/en/privacy'],
            ['uri' => '/en/terms', 'canonical' => $baseUrl . '/en/terms'],
            ['uri' => '/en/acceptable-use', 'canonical' => $baseUrl . '/en/acceptable-use'],
            ['uri' => '/en/contact', 'canonical' => $baseUrl . '/en/contact'],
        ];

        foreach ($pages as $page) {
            $response = $this->followingRedirects()->get($page['uri']);

            $response->assertOk();
            $response->assertSee('<link rel="canonical" href="' . $page['canonical'] . '">', false);
            $response->assertSee('<meta name="robots" content="index, follow, max-image-preview:large">', false);
            $response->assertSee('<meta property="og:site_name" content="Gyms Software">', false);
            $response->assertSee('<meta property="og:image:width" content="1200">', false);
            $response->assertSee('<meta property="og:image:height" content="630">', false);
            $response->assertSee('<meta name="twitter:card" content="summary_large_image">', false);
            $response->assertSee('<meta name="twitter:image:alt" content="', false);
            $this->assertMatchesRegularExpression(
                '/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/ld\+json")[^>]*>/',
                $response->getContent(),
            );

            $response->assertSee('<link rel="shortcut icon" type="image/png" href="' . $baseUrl . '/favicon-32x32.png', false);
            $response->assertSee('<link rel="icon" type="image/png" sizes="192x192" href="' . $baseUrl . '/favicon-192x192.png', false);
            $response->assertSee('<link rel="icon" type="image/png" sizes="512x512" href="' . $baseUrl . '/favicon-512x512.png', false);
            $response->assertSee('<link rel="apple-touch-icon" sizes="180x180" href="' . $baseUrl . '/favicon-180x180.png', false);
        }
    }

    #[Test]
    public function test_organization_schema_lists_every_supported_locale(): void
    {
        app()->setLocale('en');

        $html = view('welcome')->render();

        preg_match_all(
            '/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/ld\+json")[^>]*>(.*?)<\/script>/s',
            $html,
            $scriptMatches
        );

        $this->assertNotEmpty($scriptMatches[1], 'No JSON-LD script blocks found in welcome view');

        $organization = null;
        foreach ($scriptMatches[1] as $json) {
            $schema = json_decode($json, true);
            $this->assertIsArray($schema, 'JSON-LD script block is not valid JSON: '.$json);

            if (($schema['@type'] ?? null) === 'Organization') {
                $organization = $schema;
                break;
            }
        }

        $this->assertIsArray($organization, 'Organization JSON-LD schema not found in welcome view');

        $resolver = app(\App\Services\LocaleResolver::class);
        $expectedLanguages = array_map(
            static fn (string $locale): string => $resolver->toHreflang($locale),
            $resolver->supportedLocales()
        );

        $this->assertSame(
            $expectedLanguages,
            $organization['contactPoint'][0]['availableLanguage'] ?? null,
            'Organization availableLanguage does not match every supported locale'
        );
    }

    #[Test]
    public function test_public_layout_fallback_description_is_localized(): void
    {
        foreach (['en', 'fr', 'ar', 'ja'] as $locale) {
            $value = __('marketing.public_layout.default_seo_description', [], $locale);
            $this->assertIsString($value);
            $this->assertStringNotContainsString('marketing.public_layout', $value, 'missing key for '.$locale);
        }
        $this->assertNotSame(
            __('marketing.public_layout.default_seo_description', [], 'en'),
            __('marketing.public_layout.default_seo_description', [], 'fr')
        );
    }

    private function seedAdminNode(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'public-seo-test-admin',
        ]);

        ServerNode::query()->create([
            'uuid' => 'public-seo-test-admin',
            'name' => 'Public SEO Test Admin',
            'url' => 'http://127.0.0.1',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'max_tenants' => 100,
        ]);
    }
}
