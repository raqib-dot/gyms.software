<?php

namespace App\Http\Middleware;

use App\Models\ServerNode;
use App\Services\ServerConnector;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Symfony\Component\HttpFoundation\Response;

/**
 * Validates that an incoming request to /api/internal/* was sent by a
 * trusted cluster node using a valid HMAC signature.
 *
 * The middleware:
 * 1. Reads X-Cluster-Node-Id, X-Cluster-Timestamp, X-Cluster-Signature, and X-Cluster-Nonce headers.
 * 2. Resolves the sending ServerNode by UUID.
 * 3. Verifies the HMAC-SHA256 signature against the node's API token.
 * 4. Enforces nonce uniqueness (10-minute cache) to prevent replay attacks.
 * 5. Binds the authenticated ServerNode as `cluster_caller` in the container.
 *
 * Routes that only the admin node may call (admin → node) pass the `admin`
 * parameter. A client node holds its own token so it can make client → admin
 * calls; on the admin that token must not also open the admin's copies of the
 * admin → node endpoints (provision, purge, export, credential checks...).
 */
class ValidateInternalApiRequest
{
    public const ADMIN_CALLERS_ONLY = 'admin';

    public function handle(Request $request, Closure $next, string $allowedCallers = 'any'): Response
    {
        $nodeId = $request->header('X-Cluster-Node-Id');
        $timestamp = $request->header('X-Cluster-Timestamp');
        $signature = $request->header('X-Cluster-Signature');
        $nonce = $request->header('X-Cluster-Nonce', '');
        if (! is_string($nonce) || $nonce === '') {
            $nonce = (string) $request->header('X-Nonce', '');
        }
        if (! is_string($nonce) || $nonce === '') {
            $nonce = (string) $request->query('__cn', '');
        }
        if (! is_string($nonce) || $nonce === '') {
            $nonce = (string) $request->query('cn', '');
        }

        $noncePattern = (string) config('cluster.replay.nonce_pattern', '/\A[A-Za-z0-9._:-]{16,128}\z/');
        if (preg_match($noncePattern, $nonce) !== 1) {
            return $this->invalidAuthentication();
        }

        if (! $nodeId || ! $timestamp || ! $signature) {
            return $this->invalidAuthentication();
        }

        $timeDiffSeconds = abs(time() - (int) $timestamp);
        if (! ctype_digit((string) $timestamp) || $timeDiffSeconds > (int) config('cluster.replay.timestamp_window_seconds', 300)) {
            return $this->invalidAuthentication();
        }

        $body = $request->getContent();
        $method = $request->method();
        $path = '/' . ltrim($request->path(), '/');

        // On the admin node, look up the caller in the server_nodes table.
        // On a client node, we verify against our own local config token
        // (the admin node is the only entity that calls client nodes).
        $callerNode = null;
        $candidateTokens = [];

        if (config('cluster.node_role') === 'admin') {
            $callerNode = ServerConnector::resolveCallerNode($nodeId);

            if (! $callerNode) {
                return $this->invalidAuthentication();
            }

            try {
                $token = $this->decryptNodeToken($callerNode);
            } catch (\Throwable) {
                return $this->authenticationUnavailable();
            }

            if (is_string($token) && trim($token) !== '') {
                $candidateTokens[] = trim($token);
            }
        } else {
            // Client node: verify that the request comes from the admin node.
            $localNode = $this->resolveLocalNodeRecordStrict();
            if (! $localNode) {
                return $this->authenticationUnavailable();
            }

            $adminNode = $this->resolveAdminNodeRecordStrict();
            if (! $adminNode) {
                return $this->authenticationUnavailable();
            }

            if ((string) $adminNode->uuid !== (string) $nodeId) {
                return $this->invalidAuthentication();
            }

            try {
                $localNodeToken = $this->decryptNodeToken($localNode);
            } catch (\Throwable) {
                return $this->authenticationUnavailable();
            }

            $candidateTokens[] = $localNodeToken;
        }

        if ($candidateTokens === []) {
            return $this->authenticationUnavailable();
        }

        $rawUriPath = parse_url((string) $request->getRequestUri(), PHP_URL_PATH);
        $rawUriPath = is_string($rawUriPath) && $rawUriPath !== ''
            ? '/' . ltrim($rawUriPath, '/')
            : $path;
        $methodCandidates = [strtoupper($method)];
        if (strtoupper($method) === 'HEAD') {
            $methodCandidates[] = 'GET';
        }
        $pathCandidates = array_values(array_unique(array_filter([$path, $rawUriPath])));

        $signatureValid = false;
        foreach ($candidateTokens as $candidateToken) {
            foreach ($methodCandidates as $candidateMethod) {
                foreach ($pathCandidates as $candidatePath) {
                    if (ServerConnector::verifySignature(
                        $signature,
                        $timestamp,
                        $body,
                        $candidateToken,
                        $candidateMethod,
                        $candidatePath,
                        $nonce,
                        (string) $nodeId,
                    )) {
                        $signatureValid = true;
                        break 3;
                    }
                }
            }
        }

        if (! $signatureValid) {
            return $this->invalidAuthentication();
        }

        // A client node only ever accepts the admin node (checked above), so the
        // direction check matters on the admin: there the caller must be the
        // admin's own record, never one of the client nodes.
        if (
            $allowedCallers === self::ADMIN_CALLERS_ONLY
            && $callerNode
            && ! (bool) $callerNode->is_admin_node
        ) {
            return response()->json([
                'success' => false,
                'message' => 'This internal endpoint only accepts calls from the admin node.',
            ], 403);
        }

        // Per-node inbound rate limit (admin node only; configured on the node's edit page).
        if ($callerNode && ($limit = $callerNode->rateLimitPerMinute()) !== null) {
            $rateKey = 'cluster-node-inbound:' . $callerNode->uuid;
            if (RateLimiter::tooManyAttempts($rateKey, $limit)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cluster node rate limit exceeded.',
                ], 429)->header('Retry-After', (string) RateLimiter::availableIn($rateKey));
            }
            RateLimiter::hit($rateKey, 60);
        }

        // Bind caller context.
        app()->instance('cluster_caller_node_id', $nodeId);
        if ($callerNode) {
            app()->instance('cluster_caller', $callerNode);
        }

        return $next($request);
    }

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

    private function resolveLocalNodeRecordStrict(): ?ServerNode
    {
        $nodeId = trim((string) config('cluster.node_id', ''));
        if ($nodeId === '') {
            return null;
        }

        return ServerNode::query()
            ->where('uuid', $nodeId)
            ->where('is_admin_node', false)
            ->first(['id', 'uuid', 'api_token_encrypted', 'url', 'is_admin_node']);
    }

    private function resolveAdminNodeRecordStrict(): ?ServerNode
    {
        $adminUuid = trim((string) config('cluster.admin_node_uuid', ''));
        if ($adminUuid === '') {
            return null;
        }

        return ServerNode::query()
            ->where('uuid', $adminUuid)
            ->where('is_admin_node', true)
            ->first(['id', 'uuid', 'api_token_encrypted', 'url', 'is_admin_node']);
    }

    private function decryptNodeToken(ServerNode $node): string
    {
        if (! is_string($node->api_token_encrypted) || trim($node->api_token_encrypted) === '') {
            throw new \RuntimeException('Missing encrypted API token.');
        }

        $token = trim((string) decrypt($node->api_token_encrypted));
        if ($token === '') {
            throw new \RuntimeException('Decrypted API token is empty.');
        }

        return $token;
    }
}
