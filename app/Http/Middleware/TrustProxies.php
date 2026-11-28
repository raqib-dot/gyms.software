<?php

namespace App\Http\Middleware;

use App\Support\ClientIp;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Stands in for Laravel's TrustProxies (see bootstrap/app.php). That one was
 * never given a proxy list, so $request->ip() returned the Cloudflare edge in
 * front of every node and every visitor behind one edge shared its rate limits.
 *
 * ClientIp decides the visitor's address. This puts it where Symfony's Request
 * reads it, so ip(), the rate limiters, Turnstile and the audit logs all agree.
 */
class TrustProxies
{
    public function handle(Request $request, Closure $next): Response
    {
        $clientIp = ClientIp::resolve($request);
        $request->attributes->set(ClientIp::class, $clientIp);

        $peer = (string) $request->server->get('REMOTE_ADDR', '');

        // Trusted proxies are static on Symfony's Request, so set them on every
        // request instead of inheriting the previous one's.
        if ($clientIp->address !== null && $clientIp->address !== $peer) {
            // Replace X-Forwarded-For instead of trusting it as sent: entries a
            // visitor adds must never reach ip(). The connecting address is
            // trusted for the client address only, not for host, port or scheme.
            $request->headers->set('X-Forwarded-For', $clientIp->address);
            Request::setTrustedProxies([$peer], Request::HEADER_X_FORWARDED_FOR);
        } else {
            Request::setTrustedProxies([], Request::HEADER_X_FORWARDED_FOR);
        }

        return $next($request);
    }
}
