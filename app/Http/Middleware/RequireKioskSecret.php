<?php

namespace App\Http\Middleware;

use App\Models\Gym;
use App\Models\KioskLink;
use App\Services\TenantContext;
use Closure;
use Illuminate\Contracts\Encryption\Encrypter as EncrypterContract;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cookie;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

class RequireKioskSecret
{
    private const SECRET_QUERY_PARAM = 'secret';
    private const SECRET_HEADER = 'X-Kiosk-Secret';

    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->route('token');

        $link = KioskLink::resolveToken($token);
        if (!$link) {
            return $this->invalidToken($request);
        }

        $gym = Gym::query()->find((int) $link->gym_id);
        if (!$gym) {
            return $this->invalidToken($request);
        }

        // The controller needs this same link and gym; stash them so it does
        // not resolve the token and load the gym a second time per request.
        $request->attributes->set('kiosk_resolved_token', $token);
        $request->attributes->set('kiosk_resolved_link', $link);
        $request->attributes->set('kiosk_resolved_gym', $gym);

        if (!$gym->allowsKioskLinkType((string) $link->type)) {
            return $this->forbidden($request, 'This kiosk terminal type is not enabled for this gym package.');
        }

        // Non-POS kiosk flows still respect kiosk-level settings.
        if ($link->type !== KioskLink::TYPE_POS) {
            $gymSettings = is_array($gym->kiosk_settings ?? null) ? $gym->kiosk_settings : [];
            $linkSettings = is_array($link->settings ?? null) ? $link->settings : [];

            $enabled = array_key_exists('enabled', $linkSettings)
                ? (bool) ($linkSettings['enabled'] ?? true)
                : (array_key_exists('enabled', $gymSettings)
                    ? (bool) ($gymSettings['enabled'] ?? true)
                    : (bool) $gym->getSetting('kiosk_enabled', true));

            if (!$enabled) {
                return $this->forbidden($request, 'Kiosk is not enabled for this gym.');
            }
        }

        // Node-locality check: if the gym is assigned to a different server node,
        // redirect the kiosk request to the correct server so the Android app
        // (and any browser) automatically ends up on the right host.
        $redirect = $this->redirectToCorrectNode($request, $gym);
        if ($redirect !== null) {
            return $redirect;
        }

        // Kiosk routes are unauthenticated, so TenantScope cannot resolve a tenant.
        TenantContext::setCurrentGym((int) $gym->id);

        $cookieName = $this->cookieName($link);

        // If secret is provided in the URL, always redirect to strip it once we accept it.
        $querySecret = $request->query(self::SECRET_QUERY_PARAM);
        $headerSecret = $request->header(self::SECRET_HEADER);

        $providedSecret = null;
        $shouldRedirect = false;

        if (is_string($querySecret) && trim($querySecret) !== '') {
            $providedSecret = $querySecret;
            $shouldRedirect = !$this->wantsJson($request);
        } elseif (is_string($headerSecret) && trim($headerSecret) !== '') {
            $providedSecret = $headerSecret;
        }

        // Cookie-based authentication.
        $cookieValue = $request->cookie($cookieName);
        if ($this->cookieIsValid($cookieName, $cookieValue, $link)) {
            // Still strip secret from URL if it was present.
            if ($shouldRedirect && $providedSecret !== null) {
                return $this->redirectWithoutSecret($request, $cookieName, $link);
            }

            return $next($request);
        }

        if ($providedSecret === null) {
            return $this->secretRequired($request, $gym);
        }

        if (!$link->verifySecret($providedSecret)) {
            return $this->secretRequired($request, $gym, invalid: true);
        }

        if ($shouldRedirect) {
            return $this->redirectWithoutSecret($request, $cookieName, $link);
        }

        $response = $next($request);
        return $this->attachCookie($response, $cookieName, $link);
    }

    private function wantsJson(Request $request): bool
    {
        return $request->expectsJson() || $request->is('api/*');
    }

    /**
     * If the gym is assigned to a remote server node that is NOT the current node,
     * reject the request with a 404 so the Android kiosk wrapper detects the stale
     * URL and prompts the operator to scan a new QR code / enter a new setup code.
     *
     * Returns null when the request is on the correct node (no rejection needed).
     */
    private function redirectToCorrectNode(Request $request, Gym $gym): ?Response
    {
        // Only the admin node needs to reject. Client nodes serve their own tenants.
        if (config('cluster.node_role') !== 'admin') {
            return null;
        }

        // If the gym has no server node assignment, it lives on the admin node.
        if (!$gym->server_node_id) {
            return null;
        }

        $gym->loadMissing('serverNode');
        $node = $gym->serverNode;

        // If the node is the admin node itself, no redirect needed.
        if (!$node || $node->is_admin_node) {
            return null;
        }

        // The gym is assigned to a remote (non-admin) server node but the request
        // arrived on the admin node. Return 404 so kiosk apps detect the stale URL.
        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => false,
                'message' => 'This kiosk has moved to a different server. Please reconfigure with a new kiosk link.',
            ], 404);
        }

        abort(404, 'This kiosk has moved to a different server. Please reconfigure with a new kiosk link.');
    }

    private function invalidToken(Request $request): Response
    {
        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid kiosk link',
            ], 404);
        }

        abort(404, 'Invalid kiosk link');
    }

    private function forbidden(Request $request, string $message): Response
    {
        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => false,
                'message' => $message,
            ], 403);
        }

        abort(403, $message);
    }

    private function secretRequired(Request $request, Gym $gym, bool $invalid = false): Response
    {
        if ($this->wantsJson($request)) {
            return response()->json([
                'success' => false,
                'message' => $invalid ? 'Invalid kiosk secret' : 'Kiosk secret required',
            ], 401);
        }

        return response()->view('kiosk.secret', [
            'gym' => $gym,
            'kioskToken' => (string) $request->route('token'),
            'invalidSecret' => $invalid,
        ], 200);
    }

    private function cookieName(KioskLink $link): string
    {
        return 'kiosk_auth_' . (int) $link->id;
    }

    private function cookieIsValid(string $cookieName, ?string $cookieValue, KioskLink $link): bool
    {
        if (!is_string($cookieValue) || trim($cookieValue) === '') {
            return false;
        }

        $stripLaravelCookiePrefix = function (string $value) use ($cookieName): string {
            // When cookies are encrypted by Laravel's EncryptCookies middleware, the plaintext includes
            // a 40-char HMAC prefix + '|'. If the API middleware stack doesn't run EncryptCookies,
            // we need to strip this prefix ourselves after decrypting.
            try {
                /** @var EncrypterContract $encrypter */
                $encrypter = app(EncrypterContract::class);
                $validated = CookieValuePrefix::validate($cookieName, $value, $encrypter->getAllKeys());
                if (is_string($validated) && $validated !== '') {
                    return $validated;
                }
            } catch (\Throwable) {
                // Fall back to best-effort stripping below.
            }

            // Best-effort fallback: remove an apparent sha1-hmac prefix without validating keys.
            if (preg_match('/^[0-9a-f]{40}\|/i', $value) === 1) {
                return CookieValuePrefix::remove($value);
            }

            return $value;
        };

        $tryDecode = static function (string $value): ?array {
            $value = trim($value);
            if ($value === '') {
                return null;
            }

            try {
                $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
            } catch (\Throwable) {
                return null;
            }

            return is_array($decoded) ? $decoded : null;
        };

        // This cookie can be encountered in three forms depending on middleware stack:
        // - Plain JSON (if something upstream decrypted it already)
        // - Single-encrypted (our own Crypt::encryptString)
        // - Double-encrypted (our encryption + Laravel's EncryptCookies wrapping on web responses)
        $data = $tryDecode($cookieValue);
        if ($data === null) {
            try {
                $once = Crypt::decryptString($cookieValue);
            } catch (\Throwable) {
                return false;
            }

            $once = $stripLaravelCookiePrefix($once);

            $data = $tryDecode($once);
            if ($data === null) {
                try {
                    $twice = Crypt::decryptString($once);
                } catch (\Throwable) {
                    return false;
                }

                $data = $tryDecode($twice);
                if ($data === null) {
                    return false;
                }
            }
        }

        $id = (int) ($data['id'] ?? 0);
        $hash = (string) ($data['secret_hash'] ?? '');

        $expectedHash = (string) ($link->secret_hash ?? '');
        if ($expectedHash === '') {
            return false;
        }

        return $id === (int) $link->id && $hash !== '' && hash_equals($expectedHash, $hash);
    }

    private function attachCookie(Response $response, string $cookieName, KioskLink $link): Response
    {
        $value = Crypt::encryptString(json_encode([
            'id' => (int) $link->id,
            'secret_hash' => (string) ($link->secret_hash ?? ''),
        ], JSON_THROW_ON_ERROR));

        $minutes = 60 * 24 * 365;
        $secure = (bool) config('session.secure', false);
        if (!$secure) {
            $secure = request()->isSecure();
        }

        $cookie = Cookie::make(
            $cookieName,
            $value,
            $minutes,
            '/',
            null,
            $secure,
            true,
            false,
            'lax'
        );

        $response->headers->setCookie($cookie);

        return $response;
    }

    private function redirectWithoutSecret(Request $request, string $cookieName, KioskLink $link): Response
    {
        $query = $request->query();
        unset($query[self::SECRET_QUERY_PARAM]);

        $target = $request->url();
        if (!empty($query)) {
            $target .= '?' . http_build_query($query);
        }

        $response = redirect()->to($target);
        return $this->attachCookie($response, $cookieName, $link);
    }
}
