<?php

namespace Tests\Feature;

use App\Services\TenantHostResolver;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class TenantHostResolverMissingServerNodesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('database.default', 'sqlite');
        config()->set('database.connections.sqlite.database', ':memory:');
        DB::purge('sqlite');
        DB::setDefaultConnection('sqlite');

        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_node_uuid', '00000000-0000-4000-8000-000000000001');
        config()->set('cluster.admin_url', 'http://127.0.0.1:8000');
        config()->set('cluster.cloudflare.base_domain', '');
    }

    public function test_local_admin_host_resolves_when_server_nodes_table_is_missing(): void
    {
        $request = Request::create('http://127.0.0.1:8000/admin/packages');

        $context = app(TenantHostResolver::class)->resolve($request);

        $this->assertTrue($context->isMasterHost());
        $this->assertSame('127.0.0.1', $context->host);
        $this->assertSame('127.0.0.1', $context->canonicalHost);
    }
}
