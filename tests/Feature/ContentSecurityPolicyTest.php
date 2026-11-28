<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class ContentSecurityPolicyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.admin_url' => 'https://gyms.software',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        $nodeId = (string) Str::uuid();
        ServerNode::query()->create([
            'uuid' => $nodeId,
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', $nodeId);
        config()->set('cluster.admin_node_uuid', $nodeId);
    }

    public function test_script_and_connection_sources_are_strict(): void
    {
        $response = $this->get('https://gyms.software/admin/login')->assertOk();
        $policy = (string) $response->headers->get('Content-Security-Policy');

        $script = $this->directive($policy, 'script-src');
        $this->assertStringNotContainsString("'unsafe-inline'", $script);
        $this->assertStringNotContainsString("'unsafe-eval'", $script);

        $connect = $this->directive($policy, 'connect-src');
        $this->assertDoesNotMatchRegularExpression(
            '/(?:^|\s)(?:https?|wss?):(?:\s|$)/',
            $connect,
        );
    }

    public function test_header_literal_scripts_and_vite_share_one_fresh_nonce(): void
    {
        $first = $this->get('https://gyms.software/admin/login')->assertOk();
        $policy = (string) $first->headers->get('Content-Security-Policy');
        $this->assertSame(1, preg_match("/'nonce-([^']+)'/", $policy, $matches));
        $nonce = $matches[1];

        $this->assertStringContainsString('nonce="'.$nonce.'"', $first->getContent());
        $this->assertMatchesRegularExpression(
            '/<script\b(?=[^>]*\bnonce="'.preg_quote($nonce, '/').'")(?=[^>]*\bsrc=)[^>]*>/i',
            $first->getContent(),
        );

        $second = $this->get('https://gyms.software/admin/login')->assertOk();
        $secondPolicy = (string) $second->headers->get('Content-Security-Policy');
        $this->assertSame(1, preg_match("/'nonce-([^']+)'/", $secondPolicy, $secondMatches));
        $this->assertNotSame($nonce, $secondMatches[1]);
    }

    private function directive(string $policy, string $name): string
    {
        foreach (explode(';', $policy) as $directive) {
            $directive = trim($directive);
            if (str_starts_with($directive, $name.' ')) {
                return $directive;
            }
        }

        $this->fail("Missing {$name} directive.");
    }
}
