<?php

namespace App\Services;

use App\Models\ServerNode;
use GuzzleHttp\Middleware as GuzzleMiddleware;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Psr\Http\Message\RequestInterface;
use RuntimeException;

/**
 * ServerConnector
 *
 * Handles authenticated HTTP communication between cluster nodes.
 *
 * Every request is signed with an HMAC-SHA256 header so the receiving node
 * can verify the sender's identity without exposing the shared secret.
 *
 * The HMAC payload is: method + path + SHA256(body) + timestamp + nonce
 * A nonce is included to prevent replay attacks (cached for 10 minutes).
 *
 * Usage:
 *   $connector = app(ServerConnector::class);
 *   $response  = $connector->toAdmin()->get('/api/internal/ping');
 *   $response  = $connector->toNode($serverNode)->post('/api/internal/tenants/provision', $data);
 */
class ServerConnector
{
    public const SIGNATURE_HEADER = 'X-Cluster-Signature';
    public const NODE_ID_HEADER = 'X-Cluster-Node-Id';
    public const TIMESTAMP_HEADER = 'X-Cluster-Timestamp';
    public const NONCE_HEADER = 'X-Cluster-Nonce';

    /**
     * Create a pending request aimed at the admin (main) server.
     */
    public function toAdmin(): PendingRequest
    {
        $context = $this->resolveAdminRequestContext();

        return $this->buildRequest($context['base_url'], $context['token'], $context['node_id']);
    }

    /**
     * Create a pending request aimed at a specific client server node.
     */
    public function toNode(ServerNode $node): PendingRequest
    {
        $baseUrl = $this->resolveNodeBaseUrl($node, 'Target node');
        [$token, $nodeId] = $this->resolveTargetNodeSigningIdentity($node);

        return $this->buildRequest(
            $baseUrl,
            $token,
            $nodeId,
            timeoutSeconds: $node->requestTimeoutSeconds(),
            retryAttempts: $node->retryAttempts(),
        );
    }

    /**
     * Send a signed GET request to a node.
     */
    public function getFromNode(ServerNode $node, string $path, array $query = []): Response
    {
        return $this->toNode($node)->get($path, $query);
    }

    /**
     * Send the same signed GET request to several nodes at once, so the wait
     * is the slowest node's and not the sum of them all.
     *
     * The result is keyed by node id. A node that could not be asked, or did
     * not answer, gets the Throwable in place of a Response. Timeout and
     * retries fall back to each node's own settings when not given.
     *
     * @param iterable<ServerNode> $nodes
     * @return array<int, Response|\Throwable>
     */
    public function getFromNodes(
        iterable $nodes,
        string $path,
        array $query = [],
        ?int $timeoutSeconds = null,
        ?int $retryAttempts = null
    ): array {
        $results = [];
        $targets = [];

        foreach ($nodes as $node) {
            try {
                $baseUrl = $this->resolveNodeBaseUrl($node, 'Target node');
                [$token, $nodeId] = $this->resolveTargetNodeSigningIdentity($node);
            } catch (\Throwable $e) {
                $results[$node->id] = $e;

                continue;
            }

            $results[$node->id] = null;
            $targets[$node->id] = [
                $baseUrl,
                $token,
                $nodeId,
                $timeoutSeconds ?? $node->requestTimeoutSeconds(),
                $retryAttempts ?? $node->retryAttempts(),
            ];
        }

        if ($targets === []) {
            return $results;
        }

        try {
            $responses = Http::pool(function (Pool $pool) use ($targets, $path, $query): void {
                foreach ($targets as $id => [$baseUrl, $token, $nodeId, $timeout, $retries]) {
                    $this->buildRequest(
                        $baseUrl,
                        $token,
                        $nodeId,
                        timeoutSeconds: $timeout,
                        retryAttempts: $retries,
                        pending: $pool->as((string) $id),
                    )->get($path, $query);
                }
            });
        } catch (\Throwable $e) {
            $responses = array_fill_keys(array_keys($targets), $e);
        }

        foreach (array_keys($targets) as $id) {
            $response = $responses[$id] ?? null;
            $results[$id] = $response instanceof Response || $response instanceof \Throwable
                ? $response
                : new RuntimeException('The node did not answer.');
        }

        return $results;
    }

    /**
     * Send a signed POST request to a node.
     *
     * The node's own timeout and retry settings apply unless one is passed.
     * Pass 0 retries when an error answer is final, or when a second POST
     * would repeat something the first may already have done.
     */
    public function postToNode(
        ServerNode $node,
        string $path,
        array $data = [],
        ?int $timeoutSeconds = null,
        ?int $retryAttempts = null,
        ?int $connectTimeoutSeconds = null
    ): Response {
        $baseUrl = $this->resolveNodeBaseUrl($node, 'Target node');
        [$token, $nodeId] = $this->resolveTargetNodeSigningIdentity($node);

        return $this->buildRequest(
            $baseUrl,
            $token,
            $nodeId,
            timeoutSeconds: $timeoutSeconds ?? $node->requestTimeoutSeconds(),
            retryAttempts: $retryAttempts ?? $node->retryAttempts(),
            connectTimeoutSeconds: $connectTimeoutSeconds,
        )->post($path, $data);
    }

    /**
     * Send a signed GET request to the admin server.
     */
    public function getFromAdmin(string $path, array $query = [], ?int $timeoutSeconds = null): Response
    {
        $context = $this->resolveAdminRequestContext();

        return $this->buildRequest(
            $context['base_url'],
            $context['token'],
            $context['node_id'],
            timeoutSeconds: $timeoutSeconds
        )->get($path, $query);
    }

    /**
     * Send a signed POST request to the admin server.
     *
     * A failed request is sent again unless $retryAttempts is 0. Pass 0 when
     * a second POST would repeat something the first may already have done.
     */
    public function postToAdmin(string $path, array $data = [], ?int $timeoutSeconds = null, ?int $retryAttempts = null): Response
    {
        $context = $this->resolveAdminRequestContext();

        return $this->buildRequest(
            $context['base_url'],
            $context['token'],
            $context['node_id'],
            timeoutSeconds: $timeoutSeconds,
            retryAttempts: $retryAttempts
        )->post($path, $data);
    }

    /**
     * Verify an incoming request's HMAC signature (v2: method + path + body_hash + timestamp + nonce).
     *
     * Called by the ValidateInternalApiRequest middleware.
     */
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

    private static function matchesSignature(
        string $signature,
        string $timestamp,
        string $body,
        string $token,
        string $method,
        string $path,
        string $nonce
    ): bool {
        $normalizedMethod = strtoupper($method);
        $bodyHash = hash('sha256', $body);
        $paths = array_values(array_unique(array_filter([
            $path,
            self::alternatePathWithoutTrailingSlash($path),
            self::alternatePathWithTrailingSlash($path),
            self::alternateCollapsedSlashes($path),
            self::alternateUrlDecodedPath($path),
        ])));

        foreach ($paths as $candidatePath) {
            $payload = implode('.', [
                $normalizedMethod,
                $candidatePath,
                $bodyHash,
                $timestamp,
                $nonce,
            ]);
            $expected = hash_hmac('sha256', $payload, $token);
            if (hash_equals($expected, $signature)) {
                return true;
            }
        }

        return false;
    }

    private static function alternatePathWithoutTrailingSlash(string $path): ?string
    {
        if ($path === '' || $path === '/') {
            return null;
        }

        return rtrim($path, '/');
    }

    private static function alternatePathWithTrailingSlash(string $path): ?string
    {
        if ($path === '') {
            return null;
        }

        return rtrim($path, '/') . '/';
    }

    private static function alternateCollapsedSlashes(string $path): ?string
    {
        if ($path === '') {
            return null;
        }

        $collapsed = preg_replace('#/{2,}#', '/', $path);
        if (!is_string($collapsed) || $collapsed === $path) {
            return null;
        }

        return $collapsed;
    }

    private static function alternateUrlDecodedPath(string $path): ?string
    {
        if ($path === '') {
            return null;
        }

        $decoded = rawurldecode($path);
        if ($decoded === $path) {
            return null;
        }

        return $decoded;
    }

    /**
     * Resolve the ServerNode that sent the request (by UUID).
     */
    public static function resolveCallerNode(string $nodeId): ?ServerNode
    {
        return ServerNode::where('uuid', $nodeId)->first();
    }

    // ------------------------------------------------------------------
    // Private
    // ------------------------------------------------------------------

    private function buildRequest(
        string $baseUrl,
        string $token,
        string $nodeId,
        array $extraHeaders = [],
        ?int $timeoutSeconds = null,
        ?int $retryAttempts = null,
        ?int $connectTimeoutSeconds = null,
        ?PendingRequest $pending = null
    ): PendingRequest
    {
        // Laravel's retry() counts total attempts; the per-node setting counts retries after the first try.
        $totalAttempts = max(1, ($retryAttempts ?? ServerNode::DEFAULT_RETRY_ATTEMPTS) + 1);

        // Use Guzzle middleware to sign each request just before it hits the wire.
        // This is more reliable than beforeSending because:
        // - The return value is always used (Guzzle middleware contract).
        // - A fresh timestamp/nonce is generated per attempt (safe for retries).
        // - The body is read from the actual PSR-7 stream being sent.
        $signingMiddleware = GuzzleMiddleware::mapRequest(
            function (RequestInterface $request) use ($token, $nodeId): RequestInterface {
                $timestamp = (string) time();
                $nonce = Str::random(32);

                $method = strtoupper($request->getMethod());
                $path = $request->getUri()->getPath() ?: '/';
                $body = (string) $request->getBody();
                // Rewind the stream so Guzzle can read it again when sending.
                if ($request->getBody()->isSeekable()) {
                    $request->getBody()->rewind();
                }
                $bodyHash = hash('sha256', $body);

                $payload = implode('.', [$method, $path, $bodyHash, $timestamp, $nonce]);
                $signature = hash_hmac('sha256', $payload, $token);

                // Fallback for edge/proxy stacks that may strip custom nonce headers.
                // Signature still binds to the same nonce value.
                $uri = $request->getUri();
                parse_str($uri->getQuery(), $query);
                if (!is_array($query)) {
                    $query = [];
                }
                $query['__cn'] = $nonce;
                $query['cn'] = $nonce;
                $request = $request->withUri($uri->withQuery(http_build_query($query)), true);

                return $request
                    ->withHeader(self::NODE_ID_HEADER, $nodeId)
                    ->withHeader(self::TIMESTAMP_HEADER, $timestamp)
                    ->withHeader(self::NONCE_HEADER, $nonce)
                    ->withHeader('X-Nonce', $nonce)
                    ->withHeader(self::SIGNATURE_HEADER, $signature);
            }
        );

        // $pending is a request that already belongs to an Http::pool.
        $request = ($pending?->baseUrl($baseUrl) ?? Http::baseUrl($baseUrl))
            ->timeout($timeoutSeconds ?? ServerNode::DEFAULT_REQUEST_TIMEOUT_SECONDS)
            ->connectTimeout($connectTimeoutSeconds ?? 10)
            ->asJson()
            ->acceptJson()
            ->withMiddleware($signingMiddleware)
            // Use strict redirects to preserve HTTP method (POST stays POST) across 301/302.
            ->withOptions(['allow_redirects' => ['strict' => true, 'max' => 5]])
            ->retry($totalAttempts, 500, throw: false);

        if ($extraHeaders !== []) {
            $request = $request->withHeaders($extraHeaders);
        }

        return $request;
    }

    /**
     * @return array{0: string, 1: string} [token, nodeId]
     */
    private function resolveTargetNodeSigningIdentity(ServerNode $node): array
    {
        $currentNode = $this->resolveCurrentNodeFromRegistry();
        $token = $this->decryptNodeToken($node, 'target');
        $nodeId = (string) $currentNode->uuid;

        return [$token, $nodeId];
    }

    /**
     * @return array{base_url: string, token: string, node_id: string}
     */
    private function resolveAdminRequestContext(): array
    {
        $currentNode = $this->resolveCurrentNodeFromRegistry();
        $adminNode = $this->resolveAdminNodeFromRegistry();

        return [
            'base_url' => $this->resolveNodeBaseUrl($adminNode, 'Admin node'),
            'token' => $this->decryptNodeToken($currentNode, 'current'),
            'node_id' => (string) $currentNode->uuid,
        ];
    }

    private function resolveNodeBaseUrl(ServerNode $node, string $context): string
    {
        $url = rtrim(trim((string) $node->url), '/');
        if ($url !== '') {
            return $url;
        }

        throw new RuntimeException(sprintf(
            'Cluster routing error: %s node URL is missing in server_nodes (node_uuid=%s).',
            strtolower($context),
            (string) $node->uuid
        ));
    }

    private function decryptNodeToken(ServerNode $node, string $context): string
    {
        if (!is_string($node->api_token_encrypted) || trim($node->api_token_encrypted) === '') {
            throw new RuntimeException(sprintf(
                'Cluster routing error: %s node API token is missing in server_nodes (node_uuid=%s).',
                strtolower($context),
                (string) $node->uuid
            ));
        }

        try {
            $token = trim((string) decrypt($node->api_token_encrypted));
        } catch (\Throwable $e) {
            throw new RuntimeException(sprintf(
                'Cluster routing error: failed to decrypt %s node API token (node_uuid=%s). %s',
                strtolower($context),
                (string) $node->uuid,
                mb_substr($e->getMessage(), 0, 200)
            ));
        }

        if ($token !== '') {
            return $token;
        }

        throw new RuntimeException(sprintf(
            'Cluster routing error: %s node API token decrypted to an empty value (node_uuid=%s).',
            strtolower($context),
            (string) $node->uuid
        ));
    }

    private function resolveCurrentNodeFromRegistry(): ServerNode
    {
        $nodeId = trim((string) config('cluster.node_id', ''));
        if ($nodeId === '') {
            throw new RuntimeException('Cluster routing error: cluster.node_id is missing.');
        }

        $node = ServerNode::query()->where('uuid', $nodeId)->first();
        if ($node instanceof ServerNode) {
            return $node;
        }

        throw new RuntimeException(sprintf(
            "Cluster routing error: cluster.node_id '%s' is not registered in server_nodes.",
            $nodeId
        ));
    }

    private function resolveAdminNodeFromRegistry(): ServerNode
    {
        $adminUuid = trim((string) config('cluster.admin_node_uuid', ''));
        if ($adminUuid === '') {
            $adminNodes = ServerNode::query()->where('is_admin_node', true)->get();

            if ($adminNodes->count() === 1) {
                return $adminNodes->first();
            }

            if ($adminNodes->isEmpty()) {
                throw new RuntimeException('Cluster routing error: no admin node is registered in server_nodes.');
            }

            throw new RuntimeException('Cluster routing error: multiple admin nodes are registered in server_nodes; set cluster.admin_node_uuid.');
        }

        $adminNode = ServerNode::query()->where('uuid', $adminUuid)->first();
        if (!$adminNode) {
            throw new RuntimeException(sprintf(
                "Cluster routing error: cluster.admin_node_uuid '%s' is not registered in server_nodes.",
                $adminUuid
            ));
        }

        if (!(bool) $adminNode->is_admin_node) {
            throw new RuntimeException(sprintf(
                "Cluster routing error: node '%s' is configured as cluster.admin_node_uuid but is not marked is_admin_node.",
                $adminUuid
            ));
        }

        return $adminNode;
    }
}
