<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Signed-out pages on a gym's own host must not link to pages that only exist
 * on the platform host (they answer 404 there), and must carry the gym's name
 * rather than the platform's.
 */
class GymHostGuestFooterLinksTest extends TestCase
{
    use RefreshDatabase;

    private const GYM_ORIGIN = 'http://flexfitness.gyms.software';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.name' => 'Gyms Software',
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.soft_maintenance_mode' => false,
            'cluster.node_role' => 'admin',
        ]);
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        // gyms.software only counts as the platform host once the admin node is registered.
        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);

        Gym::factory()->create([
            'name' => 'Flex Fitness Club',
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);
    }

    /**
     * @return list<string>
     */
    private function hrefs(string $html): array
    {
        preg_match_all('/<a\b[^>]*\bhref="([^"]*)"/i', $html, $matches);

        return array_map(static fn (string $href): string => html_entity_decode($href), $matches[1]);
    }

    /**
     * Every link on the page that stays on the gym's host and points at a
     * page only the platform host serves.
     *
     * @return list<string>
     */
    private function platformOnlyLinksOnGymHost(string $html): array
    {
        return array_values(array_filter($this->hrefs($html), static function (string $href): bool {
            $host = parse_url($href, PHP_URL_HOST);
            if (is_string($host) && strcasecmp($host, 'flexfitness.gyms.software') !== 0) {
                return false;
            }

            $path = (string) parse_url($href, PHP_URL_PATH);

            return preg_match('#^(/[a-z]{2}(-[a-z]{2})?)?/(privacy|terms|pricing|features|solutions)/?$#i', $path) === 1;
        }));
    }

    #[Test]
    public function the_forgot_password_page_on_a_gym_host_has_no_links_that_404(): void
    {
        $response = $this->get(self::GYM_ORIGIN . '/forgot-password?surface=member')->assertOk();
        $html = (string) $response->getContent();

        $this->assertSame([], $this->platformOnlyLinksOnGymHost($html));
        $this->get(self::GYM_ORIGIN . '/en/privacy')->assertNotFound();

        $this->assertContains(self::GYM_ORIGIN . '/en/contact', $this->hrefs($html));
    }

    #[Test]
    public function the_forgot_password_page_on_a_gym_host_carries_the_gyms_name(): void
    {
        $html = (string) $this->get(self::GYM_ORIGIN . '/forgot-password?surface=member')
            ->assertOk()
            ->getContent();

        $this->assertSame(1, preg_match('#<title>(.*?)</title>#s', $html, $title));
        $this->assertStringContainsString('Flex Fitness Club', $title[1]);
        $this->assertStringNotContainsString('Gyms Software', $title[1]);

        $this->assertSame(1, preg_match('#<footer\b.*?</footer>#s', $html, $footer));
        $this->assertStringContainsString('Flex Fitness Club', $footer[0]);
        $this->assertStringNotContainsString('Gyms Software', $footer[0]);
        $this->assertStringNotContainsString('logo-black.png', $footer[0]);
    }

    #[Test]
    public function the_platform_host_keeps_its_own_footer(): void
    {
        $html = (string) $this->get('https://gyms.software/forgot-password')->assertOk()->getContent();

        $this->assertSame(1, preg_match('#<footer\b.*?</footer>#s', $html, $footer));
        $hrefs = $this->hrefs($footer[0]);

        foreach (['solutions', 'features', 'pricing', 'privacy', 'terms', 'contact'] as $page) {
            $this->assertContains('https://gyms.software/en/' . $page, $hrefs);
        }

        $this->assertStringContainsString('logo-black.png', $footer[0]);
        $this->assertSame(1, preg_match('#<title>(.*?)</title>#s', $html, $title));
        $this->assertStringContainsString('Gyms Software', $title[1]);
    }
}
