<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Tests\TestCase;

class MarketingUnprefixedRedirectTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'security.proxy.trust_cloudflare_headers' => true,
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'marketing-redirect-test-admin',
        ]);
        // CF-IPCountry only counts on a request from a Cloudflare edge.
        $this->withServerVariables(['REMOTE_ADDR' => '172.68.10.11']);

        // Master-surface routes 404 unless the request host resolves to the
        // master host. Register an admin node on the loopback host so the
        // testing carve-out in TenantHostResolver treats localhost as master.
        ServerNode::query()->create([
            'uuid' => 'marketing-redirect-test-admin',
            'name' => 'Marketing Redirect Test Admin',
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

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function unprefixedMarketingPages(): array
    {
        return [
            'solutions index' => ['/solutions', '/{locale}/solutions'],
            'features index' => ['/features', '/{locale}/features'],
            'feature membership' => ['/features/membership-management-software', '/{locale}/features/membership-management-software'],
            'feature app' => ['/features/branded-mobile-app', '/{locale}/features/branded-mobile-app'],
            'feature scheduling' => ['/features/class-scheduling', '/{locale}/features/class-scheduling'],
            'feature crm' => ['/features/member-crm', '/{locale}/features/member-crm'],
            'feature staff' => ['/features/staff-management', '/{locale}/features/staff-management'],
            'feature access' => ['/features/cloud-access-control', '/{locale}/features/cloud-access-control'],
            'feature billing' => ['/features/billing-and-payments', '/{locale}/features/billing-and-payments'],
            'feature reports' => ['/features/reports', '/{locale}/features/reports'],
            'feature multi-location' => ['/features/multi-location', '/{locale}/features/multi-location'],
            'pricing' => ['/pricing', '/{locale}/pricing'],
            'customers' => ['/customers', '/{locale}/customers'],
            'resources' => ['/resources', '/{locale}/resources'],
            'help center' => ['/resources/help-center', '/{locale}/resources/help-center'],
            'downloads' => ['/resources/downloads', '/{locale}/resources/downloads'],
            'blog' => ['/resources/blog', '/{locale}/resources/blog'],
            'article market' => ['/resources/blog/uk-fitness-market-2026', '/{locale}/resources/blog/uk-fitness-market-2026'],
            'article retention' => ['/resources/blog/member-retention-benchmark-2026', '/{locale}/resources/blog/member-retention-benchmark-2026'],
            'article prices' => ['/resources/blog/uk-gym-membership-prices-2026', '/{locale}/resources/blog/uk-gym-membership-prices-2026'],
            'about' => ['/resources/about', '/{locale}/resources/about'],
            'legacy plans' => ['/plans', '/{locale}/pricing'],
        ];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unprefixedMarketingPages')]
    public function test_unprefixed_marketing_get_redirects_to_fallback_locale_prefix(string $path, string $target): void
    {
        $response = $this->get($path);

        $response->assertRedirect(str_replace('{locale}', 'en', $target));
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('unprefixedMarketingPages')]
    public function test_unprefixed_marketing_get_redirects_to_country_mapped_locale(string $path, string $target): void
    {
        $response = $this->withHeader('CF-IPCountry', 'ES')->get($path);

        $response->assertRedirect(str_replace('{locale}', 'es', $target));
    }

    public function test_pricing_redirect_preserves_safe_query_parameters(): void
    {
        $response = $this->get('/pricing?currency=EUR&utm_source=share');

        $response->assertRedirect('/en/pricing?currency=EUR&utm_source=share');
    }

    public function test_redirect_query_parameters_cannot_override_the_locale_segment(): void
    {
        $response = $this->get('/pricing?locale=zz&currency=EUR');

        $response->assertRedirect('/en/pricing?currency=EUR');
    }
}
