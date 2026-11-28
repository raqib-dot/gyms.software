<?php

namespace App\Http\Middleware;

use App\Services\ClusterContext;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireClusterRole
{
    public function __construct(
        private readonly ClusterContext $clusterContext,
    ) {}

    public function handle(Request $request, Closure $next, string $role): Response
    {
        $requiredRole = strtolower(trim($role));
        if (!in_array($requiredRole, ['admin', 'client'], true)) {
            abort(500, 'Invalid cluster role middleware argument.');
        }

        if ($this->clusterContext->role() !== $requiredRole) {
            abort(404);
        }

        return $next($request);
    }
}
