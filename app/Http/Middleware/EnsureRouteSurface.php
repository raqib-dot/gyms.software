<?php

namespace App\Http\Middleware;

use App\Support\TenantHostContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureRouteSurface
{
    public function handle(Request $request, Closure $next, string $surface): Response
    {
        $hostContext = app(TenantHostContext::class);

        $allowed = match ($surface) {
            'master' => $hostContext->isMasterHost(),
            'tenant' => $hostContext->isTenantHost(),
            'master-or-tenant' => $hostContext->isMasterHost() || $hostContext->isTenantHost(),
            default => false,
        };

        if (!$allowed) {
            abort(404);
        }

        return $next($request);
    }
}
