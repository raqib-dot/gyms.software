# Internal HMAC Replay Protection Implementation Plan

> **For agentic workers:** REQUIRED SUB-SKILL: Use superpowers:subagent-driven-development (recommended) or superpowers:executing-plans to implement this plan task-by-task. Steps use checkbox (`- [ ]`) syntax for tracking.

**Goal:** Make every cluster HMAC request require a well-formed, node-scoped, atomically reserved nonce and fail closed when replay storage is unavailable.

**Architecture:** Tighten the existing replay check in `ServerConnector::verifySignature()` instead of adding a second mechanism. The middleware validates request shape and passes the authenticated node scope; `ServerConnector` verifies the HMAC before reserving a hashed replay key in a dedicated cache store.

**Tech Stack:** Laravel cache stores, HMAC-SHA256, cluster middleware, PHPUnit

## Global Constraints

- Preserve the existing canonical payload: method, path, SHA-256 body hash, timestamp, and nonce.
- Accept clock drift of at most 300 seconds.
- Retain replay keys for 600 seconds.
- Require a 16–128 character nonce matching `[A-Za-z0-9._:-]+`.
- Never reserve a nonce before a signature is valid.
- Production must configure an atomic shared cache store.
- Authentication failures must not disclose which credential field failed.

---

## File Structure

- Modify `config/cluster.php`: replay store, nonce pattern, timestamp window, and TTL.
- Modify `phpunit.xml`: deterministic atomic replay store for tests.
- Modify `app/Services/ServerConnector.php`: node-scoped fail-closed replay reservation.
- Modify `app/Http/Middleware/ValidateInternalApiRequest.php`: required nonce and generic errors.
- Create `tests/Unit/ServerConnectorReplayProtectionTest.php`: signature/replay unit tests.
- Modify `tests/Feature/ValidateInternalApiRequestClientTokenResolutionTest.php`: generic failure contract and nonce coverage.

### Task 1: Specify required nonce and replay behavior

**Files:**
- Create: `tests/Unit/ServerConnectorReplayProtectionTest.php`

**Interfaces:**
- Consumes: `ServerConnector::verifySignature(signature, timestamp, body, token, method, path, nonce, nodeId): bool`.
- Produces: tests for required nonce, node scoping, post-signature reservation, replay rejection, and unavailable-store failure.

- [ ] **Step 1: Create the replay protection test**

```php
<?php

namespace Tests\Unit;

use App\Services\ServerConnector;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ServerConnectorReplayProtectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.replay.cache_store', 'array');
        config()->set('cluster.replay.ttl_seconds', 600);
        config()->set('cluster.replay.timestamp_window_seconds', 300);
        config()->set('cluster.replay.nonce_pattern', '/\A[A-Za-z0-9._:-]{16,128}\z/');
        Cache::store('array')->flush();
    }

    public function test_nonce_is_required_and_a_valid_request_can_be_used_only_once(): void
    {
        $timestamp = (string) time();
        $nonce = 'nonce-1234567890abcdef';
        $signature = $this->signature($timestamp, $nonce);

        $this->assertFalse($this->verify($this->signature($timestamp, ''), $timestamp, ''));
        $this->assertTrue($this->verify($signature, $timestamp, $nonce));
        $this->assertFalse($this->verify($signature, $timestamp, $nonce));
    }

    public function test_invalid_signature_does_not_poison_the_nonce(): void
    {
        $timestamp = (string) time();
        $nonce = 'nonce-abcdef1234567890';

        $this->assertFalse($this->verify(str_repeat('0', 64), $timestamp, $nonce));
        $this->assertTrue($this->verify($this->signature($timestamp, $nonce), $timestamp, $nonce));
    }

    public function test_the_same_nonce_is_scoped_by_node(): void
    {
        $timestamp = (string) time();
        $nonce = 'nonce-shared-12345678';
        $signature = $this->signature($timestamp, $nonce);

        $this->assertTrue($this->verify($signature, $timestamp, $nonce, 'node-a'));
        $this->assertTrue($this->verify($signature, $timestamp, $nonce, 'node-b'));
    }

    public function test_unavailable_replay_store_fails_closed(): void
    {
        config()->set('cluster.replay.cache_store', 'store-that-does-not-exist');
        $timestamp = (string) time();
        $nonce = 'nonce-store-123456789';

        $this->assertFalse($this->verify($this->signature($timestamp, $nonce), $timestamp, $nonce));
    }

    public function test_expired_and_future_timestamps_are_rejected(): void
    {
        foreach ([time() - 301, time() + 301] as $outsideWindow) {
            $timestamp = (string) $outsideWindow;
            $nonce = 'nonce-window-'.$outsideWindow;
            $this->assertFalse($this->verify($this->signature($timestamp, $nonce), $timestamp, $nonce));
        }
    }

    private function verify(string $signature, string $timestamp, string $nonce, string $nodeId = 'node-a'): bool
    {
        return ServerConnector::verifySignature(
            $signature,
            $timestamp,
            '{"ok":true}',
            'shared-secret',
            'POST',
            '/api/internal/example',
            $nonce,
            $nodeId,
        );
    }

    private function signature(string $timestamp, string $nonce): string
    {
        $payload = implode('.', [
            'POST',
            '/api/internal/example',
            hash('sha256', '{"ok":true}'),
            $timestamp,
            $nonce,
        ]);

        return hash_hmac('sha256', $payload, 'shared-secret');
    }
}
```

- [ ] **Step 2: Run the test and verify failure**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/ServerConnectorReplayProtectionTest.php --no-coverage
```

Expected: FAIL because `verifySignature()` does not accept a node scope, accepts an empty nonce, uses the default store, and retains keys for only 300 seconds.

### Task 2: Make replay reservation explicit and fail closed

**Files:**
- Modify: `config/cluster.php`
- Modify: `phpunit.xml`
- Modify: `app/Services/ServerConnector.php:112-143`

**Interfaces:**
- Consumes: configured cache store and an authenticated node ID.
- Produces: `verifySignature(string $signature, string $timestamp, string $body, string $token, string $method = '', string $path = '', string $nonce = '', string $nodeId = ''): bool` with no replay exception escaping the method.

- [ ] **Step 1: Add replay configuration**

Add to `config/cluster.php`:

```php
'replay' => [
    // Required in deployed environments; use a shared database, Redis,
    // Memcached, or DynamoDB store whose add operation is atomic.
    'cache_store' => env('CLUSTER_REPLAY_CACHE_STORE'),
    'timestamp_window_seconds' => 300,
    'ttl_seconds' => 600,
    'nonce_pattern' => '/\A[A-Za-z0-9._:-]{16,128}\z/',
],
```

Add to `phpunit.xml`:

```xml
<env name="CLUSTER_REPLAY_CACHE_STORE" value="array"/>
```

- [ ] **Step 2: Replace the replay portion of `verifySignature()`**

Use this signature and flow:

```php
public static function verifySignature(
    string $signature,
    string $timestamp,
    string $body,
    string $token,
    string $method = '',
    string $path = '',
    string $nonce = '',
    string $nodeId = '',
): bool {
    $window = (int) config('cluster.replay.timestamp_window_seconds', 300);
    $pattern = (string) config('cluster.replay.nonce_pattern', '/\A[A-Za-z0-9._:-]{16,128}\z/');

    if ($nodeId === '' || preg_match($pattern, $nonce) !== 1) {
        return false;
    }

    if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > $window) {
        return false;
    }

    if (! self::matchesSignature($signature, $timestamp, $body, $token, $method, $path, $nonce)) {
        return false;
    }

    $store = trim((string) config('cluster.replay.cache_store'));
    if ($store === '') {
        Log::critical('Cluster replay cache store is not configured', ['node_id' => $nodeId]);
        return false;
    }

    $key = 'cluster_nonce:'.hash('sha256', $nodeId."\0".$nonce);

    try {
        return Cache::store($store)
            ->add($key, true, (int) config('cluster.replay.ttl_seconds', 600));
    } catch (\Throwable $exception) {
        Log::error('Cluster replay cache is unavailable', [
            'node_id' => $nodeId,
            'exception' => $exception::class,
        ]);

        return false;
    }
}
```

Add `use Illuminate\Support\Facades\Log;` to `ServerConnector.php`.

- [ ] **Step 3: Run the unit test**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/ServerConnectorReplayProtectionTest.php --no-coverage
```

Expected: all five tests pass.

### Task 3: Enforce the contract in middleware without credential disclosure

**Files:**
- Modify: `app/Http/Middleware/ValidateInternalApiRequest.php:24-195`
- Modify: `tests/Feature/ValidateInternalApiRequestClientTokenResolutionTest.php`

**Interfaces:**
- Consumes: required nonce from `X-Cluster-Nonce`, compatibility `X-Nonce`, or signed query fallback.
- Produces: `401 Invalid cluster authentication` for every signature/replay verification failure and `503 Cluster authentication unavailable` only for failures detected before verification, such as absent local configuration or unusable token material.

- [ ] **Step 1: Add failing feature assertions**

Add this helper and the two complete cases to `ValidateInternalApiRequestClientTokenResolutionTest`:

```php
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
```

Change the existing unknown-node expectation to:

```php
$response->assertUnauthorized()
    ->assertExactJson([
        'success' => false,
        'message' => 'Invalid cluster authentication.',
    ]);
```

Change the missing-local-record expectation from 500 to 503 with message `Cluster authentication unavailable.` Use a fresh 32-character nonce in every other signed request in this test file.

- [ ] **Step 2: Run the feature test and verify failure**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/ValidateInternalApiRequestClientTokenResolutionTest.php --no-coverage
```

Expected: the new missing/malformed/replay cases or generic response assertions fail.

- [ ] **Step 3: Validate nonce shape before resolving secrets**

Immediately after reading the nonce fallbacks, add:

```php
$noncePattern = (string) config('cluster.replay.nonce_pattern', '/\A[A-Za-z0-9._:-]{16,128}\z/');
if (preg_match($noncePattern, $nonce) !== 1) {
    return $this->invalidAuthentication();
}
```

Pass the node scope to signature verification:

```php
ServerConnector::verifySignature(
    $signature,
    $timestamp,
    $body,
    $candidateToken,
    $candidateMethod,
    $candidatePath,
    $nonce,
    (string) $nodeId,
)
```

- [ ] **Step 4: Replace credential-specific responses and remove debug signature material**

Use these helpers:

```php
private function invalidAuthentication(): Response
{
    return response()->json([
        'success' => false,
        'message' => 'Invalid cluster authentication.',
    ], 401);
}

private function authenticationUnavailable(): Response
{
    return response()->json([
        'success' => false,
        'message' => 'Cluster authentication unavailable.',
    ], 503);
}
```

Use `invalidAuthentication()` for missing headers, timestamp drift, unknown callers, malformed nonce, invalid/replayed signatures, and the fail-closed `false` returned when the replay store throws. Use `authenticationUnavailable()` for missing local node configuration, token decryption failure, and an empty candidate-token list. This distinction is deliberate: the existing boolean verification boundary must not expose whether a valid-looking request reached replay storage. Delete the debug response block that exposes signature fragments and token hints.

- [ ] **Step 5: Run focused and cluster tests**

Run:

```powershell
php -d memory_limit=512M vendor/bin/phpunit tests/Unit/ServerConnectorReplayProtectionTest.php tests/Feature/ValidateInternalApiRequestClientTokenResolutionTest.php tests/Feature/RequireClusterRoleMiddlewareTest.php --no-coverage
```

Expected: all tests pass.

- [ ] **Step 6: Commit replay protection**

```powershell
git add config/cluster.php phpunit.xml app/Services/ServerConnector.php app/Http/Middleware/ValidateInternalApiRequest.php tests/Unit/ServerConnectorReplayProtectionTest.php tests/Feature/ValidateInternalApiRequestClientTokenResolutionTest.php
git commit -m "fix: reject replayed cluster requests"
```
