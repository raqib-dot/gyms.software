<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ValidateInternalApiRequestClientTokenResolutionTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function client_node_validates_signature_using_local_server_node_token_when_admin_node_id_matches(): void
    {
        config()->set('cluster.node_role', 'client');

        $localNodeUuid = (string) Str::uuid();
        $adminNodeUuid = (string) Str::uuid();
        config()->set('cluster.node_id', $localNodeUuid);
        config()->set('cluster.admin_node_uuid', $adminNodeUuid);

        ServerNode::query()->create([
            'uuid' => $localNodeUuid,
            'name' => 'client-eu-01',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('db-client-token'),
            'api_token_encrypted' => encrypt('db-client-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        ServerNode::query()->create([
            'uuid' => $adminNodeUuid,
            'name' => 'admin-01',
            'url' => 'https://admin.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
        ]);

        $nonce = Str::random(32);
        $timestamp = (string) time();
        $signature = $this->buildSignature(
            method: 'GET',
            path: '/api/internal/ping',
            body: '',
            token: 'db-client-token',
            timestamp: $timestamp,
            nonce: $nonce,
        );

        $response = $this->withHeaders([
            'X-Cluster-Node-Id' => $adminNodeUuid,
            'X-Cluster-Timestamp' => $timestamp,
            'X-Cluster-Nonce' => $nonce,
            'X-Cluster-Signature' => $signature,
        ])->get('/api/internal/ping');

        $response->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('node_role', 'client');
    }

    #[Test]
    public function client_node_returns_error_when_local_server_node_record_is_missing(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.node_id', (string) Str::uuid());
        config()->set('cluster.admin_node_uuid', (string) Str::uuid());

        $nonce = Str::random(32);
        $timestamp = (string) time();
        $signature = $this->buildSignature(
            method: 'GET',
            path: '/api/internal/ping',
            body: '',
            token: 'unused-token',
            timestamp: $timestamp,
            nonce: $nonce,
        );

        $response = $this->withHeaders([
            'X-Cluster-Node-Id' => (string) Str::uuid(),
            'X-Cluster-Timestamp' => $timestamp,
            'X-Cluster-Nonce' => $nonce,
            'X-Cluster-Signature' => $signature,
        ])->get('/api/internal/ping');

        $response->assertStatus(503)
            ->assertExactJson([
                'success' => false,
                'message' => 'Cluster authentication unavailable.',
            ]);
    }

    #[Test]
    public function client_node_rejects_requests_when_cluster_node_id_does_not_match_registered_admin_node(): void
    {
        config()->set('cluster.node_role', 'client');

        $localNodeUuid = (string) Str::uuid();
        $adminNodeUuid = (string) Str::uuid();
        config()->set('cluster.node_id', $localNodeUuid);
        config()->set('cluster.admin_node_uuid', $adminNodeUuid);

        ServerNode::query()->create([
            'uuid' => $localNodeUuid,
            'name' => 'client-eu-01',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('stale-db-token'),
            'api_token_encrypted' => encrypt('stale-db-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        ServerNode::query()->create([
            'uuid' => $adminNodeUuid,
            'name' => 'admin-01',
            'url' => 'https://admin.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
        ]);

        $nonce = Str::random(32);
        $timestamp = (string) time();
        $signature = $this->buildSignature(
            method: 'GET',
            path: '/api/internal/ping',
            body: '',
            token: 'stale-db-token',
            timestamp: $timestamp,
            nonce: $nonce,
        );

        $response = $this->withHeaders([
            'X-Cluster-Node-Id' => (string) Str::uuid(),
            'X-Cluster-Timestamp' => $timestamp,
            'X-Cluster-Nonce' => $nonce,
            'X-Cluster-Signature' => $signature,
        ])->get('/api/internal/ping');

        $response->assertUnauthorized()
            ->assertExactJson([
                'success' => false,
                'message' => 'Invalid cluster authentication.',
            ]);
    }

    #[Test]
    public function a_valid_cluster_request_can_be_used_only_once(): void
    {
        $cluster = $this->provisionClientCluster();
        $nonce = Str::random(32);
        $timestamp = (string) time();
        $headers = [
            'X-Cluster-Node-Id' => $cluster['admin_uuid'],
            'X-Cluster-Timestamp' => $timestamp,
            'X-Cluster-Nonce' => $nonce,
            'X-Cluster-Signature' => $this->buildSignature(
                'GET', '/api/internal/ping', '', $cluster['token'], $timestamp, $nonce,
            ),
        ];

        $this->withHeaders($headers)->get('/api/internal/ping')->assertOk();
        $this->withHeaders($headers)->get('/api/internal/ping')
            ->assertUnauthorized()
            ->assertExactJson(['success' => false, 'message' => 'Invalid cluster authentication.']);
    }

    #[Test]
    public function missing_and_malformed_nonces_are_rejected(): void
    {
        $cluster = $this->provisionClientCluster();

        foreach (['', str_repeat('a', 15)] as $nonce) {
            $timestamp = (string) time();
            $this->withHeaders([
                'X-Cluster-Node-Id' => $cluster['admin_uuid'],
                'X-Cluster-Timestamp' => $timestamp,
                'X-Cluster-Nonce' => $nonce,
                'X-Cluster-Signature' => $this->buildSignature(
                    'GET', '/api/internal/ping', '', $cluster['token'], $timestamp, $nonce,
                ),
            ])->get('/api/internal/ping')
                ->assertUnauthorized()
                ->assertExactJson(['success' => false, 'message' => 'Invalid cluster authentication.']);
        }
    }

    #[Test]
    public function admin_node_enforces_the_per_node_inbound_rate_limit(): void
    {
        config()->set('cluster.node_role', 'admin');
        $callerUuid = (string) Str::uuid();
        $token = 'db-client-token';

        ServerNode::query()->create([
            'uuid' => $callerUuid,
            'name' => 'client-eu-01',
            'url' => 'https://client-eu-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt($token),
            'api_token_encrypted' => encrypt($token),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
            'rate_limit_per_minute' => 2,
        ]);

        $call = function () use ($callerUuid, $token) {
            $nonce = Str::random(32);
            $timestamp = (string) time();

            return $this->withHeaders([
                'X-Cluster-Node-Id' => $callerUuid,
                'X-Cluster-Timestamp' => $timestamp,
                'X-Cluster-Nonce' => $nonce,
                'X-Cluster-Signature' => $this->buildSignature(
                    'GET', '/api/internal/ping', '', $token, $timestamp, $nonce,
                ),
            ])->get('/api/internal/ping');
        };

        $call()->assertOk();
        $call()->assertOk();
        $call()->assertStatus(429)
            ->assertHeader('Retry-After')
            ->assertJsonPath('message', 'Cluster node rate limit exceeded.');
    }

    /** @return array{admin_uuid:string,token:string} */
    private function provisionClientCluster(): array
    {
        config()->set('cluster.node_role', 'client');
        $localUuid = (string) Str::uuid();
        $adminUuid = (string) Str::uuid();
        $token = 'db-client-token';
        config()->set('cluster.node_id', $localUuid);
        config()->set('cluster.admin_node_uuid', $adminUuid);

        foreach ([
            [$localUuid, 'client-eu-01', false],
            [$adminUuid, 'admin-01', true],
        ] as [$uuid, $name, $isAdmin]) {
            ServerNode::query()->create([
                'uuid' => $uuid,
                'name' => $name,
                'url' => 'https://'.$name.'.gyms.software',
                'region' => 'eu-west',
                'api_token_hash' => bcrypt($token),
                'api_token_encrypted' => encrypt($token),
                'status' => 'active',
                'health_status' => 'healthy',
                'is_admin_node' => $isAdmin,
            ]);
        }

        return ['admin_uuid' => $adminUuid, 'token' => $token];
    }

    private function buildSignature(
        string $method,
        string $path,
        string $body,
        string $token,
        string $timestamp,
        string $nonce,
    ): string {
        $payload = implode('.', [
            strtoupper($method),
            $path,
            hash('sha256', $body),
            $timestamp,
            $nonce,
        ]);

        return hash_hmac('sha256', $payload, $token);
    }
}
