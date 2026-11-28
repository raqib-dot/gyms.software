<?php

namespace App\Http\Middleware;

use App\Models\Gym;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureGymSettingEnabled
{
    public function handle(Request $request, Closure $next, string $settingKey): Response
    {
        $user = $request->user();
        if (!$user) {
            return $next($request);
        }

        // Software admins bypass tenant/gym restrictions.
        if ($user->isSoftwareAdmin()) {
            return $next($request);
        }

        if (!isset($user->gym_id)) {
            abort(403, 'Gym context is required.');
        }

        $gym = Gym::query()->findOrFail((int) $user->gym_id);

        $enabled = (bool) data_get($gym->settings, $settingKey, false);
        if ($enabled) {
            return $next($request);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'This feature is not enabled for your gym.',
            ], 403);
        }

        return redirect()
            ->route('dashboard')
            ->with('error', 'This feature is not enabled for your gym.');
    }
}
