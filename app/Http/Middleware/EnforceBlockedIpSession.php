<?php

namespace App\Http\Middleware;

use App\Models\LoginAttempt;
use App\Models\LoginIpBlock;
use App\Support\AuthSurfaceRedirector;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceBlockedIpSession
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if (!$user) {
            return $next($request);
        }

        $clientIp = LoginAttempt::resolveClientIpForRequest($request) ?? $request->ip();
        $role = is_string($user->role) ? $user->role : null;
        $activeBlock = LoginIpBlock::activeForIpAndRole($clientIp, $role);

        if ($activeBlock === null) {
            return $next($request);
        }

        LoginAttempt::logBlocked(
            $user->email,
            LoginAttempt::METHOD_EMAIL,
            'Active session terminated because this IP is blocked.',
            is_numeric($user->gym_id) ? (int) $user->gym_id : null,
            $clientIp,
            $request->userAgent(),
            $activeBlock->blocked_until,
            [
                'reason_code' => 'session_terminated_ip_blocked',
                'auth_surface' => 'session_middleware',
                'ip_block_id' => $activeBlock->id,
            ]
        );

        Auth::guard('web')->logout();

        if ($request->hasSession()) {
            $request->session()->invalidate();
            $request->session()->regenerateToken();
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Your session has been terminated because this IP address is blocked.',
            ], 423);
        }

        return redirect()->to(app(AuthSurfaceRedirector::class)->loginUrlForRequest($request, $user))->withErrors([
            'email' => 'Your session was terminated because this IP address is blocked.',
        ]);
    }
}
