<?php

namespace App\Http\Controllers\Internal;

use App\Http\Controllers\Controller;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin → client: the Security tab's emergency actions and login lockout
 * settings. Staff and members of gyms hosted here sign in on this server, so
 * "Revoke all active sessions", "Clear remembered sign-ins" and "Force
 * password reset" taken on the admin node have to be applied here too. So do
 * emergency lockdown and read-only mode: EnforcePlatformSecurityModes reads
 * them from this server's own settings.
 */
class SecurityEmergencyClusterController extends Controller
{
    private const LOGIN_SETTINGS_SYNCED_AT = 'security.login.synced_at';

    /** Action → the setting EnforcePlatformSecurityModes reads. */
    private const EMERGENCY_MODES = [
        'lockdown' => 'security.emergency.lockdown',
        'read_only' => 'security.emergency.read_only',
    ];

    public function store(Request $request): JsonResponse
    {
        if ((string) config('cluster.node_role', 'admin') !== 'client') {
            return response()->json([
                'success' => false,
                'message' => 'This endpoint is intended for client nodes only.',
            ], 400);
        }

        $validated = $request->validate([
            'action' => ['required', 'string', 'in:revoke_sessions,clear_remembered_logins,force_password_reset,login_settings,lockdown,read_only'],
            'issued_at' => ['required', 'date'],
            'enabled' => ['required_if:action,lockdown,read_only', 'boolean'],
            'login_throttle_enabled' => ['required_if:action,login_settings', 'boolean'],
            'login_max_attempts' => ['required_if:action,login_settings', 'integer', 'min:3', 'max:10'],
            'login_lockout_minutes' => ['required_if:action,login_settings', 'integer', 'min:1', 'max:60'],
        ]);

        $action = (string) $validated['action'];

        return match ($action) {
            'revoke_sessions' => response()->json([
                'success' => true,
                'action' => $action,
                'sessions_removed' => $this->deleteAllSessions(),
                'remembered_sign_ins_cleared' => $this->forgetRememberedSignIns(),
            ]),
            'clear_remembered_logins' => response()->json([
                'success' => true,
                'action' => $action,
                'remembered_sign_ins_cleared' => $this->forgetRememberedSignIns(),
            ]),
            'force_password_reset' => response()->json([
                'success' => true,
                'action' => $action,
                'users_affected' => (int) User::withoutGlobalScopes()
                    ->where('must_change_password', false)
                    ->update(['must_change_password' => true]),
            ]),
            'login_settings' => $this->applyLoginSettings($validated),
            'lockdown', 'read_only' => $this->applyEmergencyMode($action, $validated),
        };
    }

    /**
     * Switch emergency lockdown or read-only mode on or off for this server.
     *
     * @param  array<string, mixed>  $validated
     */
    private function applyEmergencyMode(string $action, array $validated): JsonResponse
    {
        $settingKey = self::EMERGENCY_MODES[$action];
        $syncedAtKey = $settingKey.'_synced_at';
        $issuedAt = Carbon::parse((string) $validated['issued_at']);
        $lastApplied = Setting::get($syncedAtKey);

        // Failed sends are retried for hours; an "on" arriving after the
        // admin has switched the mode off again must not lock the gyms here.
        if (is_string($lastApplied) && $lastApplied !== '' && Carbon::parse($lastApplied)->greaterThan($issuedAt)) {
            return response()->json([
                'success' => true,
                'action' => $action,
                'applied' => false,
                'message' => 'This server already has a newer change to this mode.',
            ]);
        }

        Setting::set($settingKey, (bool) $validated['enabled'], 'boolean');
        Setting::set($syncedAtKey, $issuedAt->toIso8601String());

        return response()->json([
            'success' => true,
            'action' => $action,
            'applied' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function applyLoginSettings(array $validated): JsonResponse
    {
        $issuedAt = Carbon::parse((string) $validated['issued_at']);
        $lastApplied = Setting::get(self::LOGIN_SETTINGS_SYNCED_AT);

        // Failed sends are retried for hours; an older save arriving after a
        // newer one must not put the old lockout rules back.
        if (is_string($lastApplied) && $lastApplied !== '' && Carbon::parse($lastApplied)->greaterThan($issuedAt)) {
            return response()->json([
                'success' => true,
                'action' => 'login_settings',
                'applied' => false,
                'message' => 'This server already has newer login settings.',
            ]);
        }

        Setting::set('security.login.throttle_enabled', (bool) $validated['login_throttle_enabled'], 'boolean');
        Setting::set('security.login.max_attempts', (int) $validated['login_max_attempts'], 'integer');
        Setting::set('security.login.lockout_minutes', (int) $validated['login_lockout_minutes'], 'integer');
        Setting::set(self::LOGIN_SETTINGS_SYNCED_AT, $issuedAt->toIso8601String());

        return response()->json([
            'success' => true,
            'action' => 'login_settings',
            'applied' => true,
        ]);
    }

    /**
     * Every session on this server ends, as on the admin node. A remembered
     * device would sign straight back in, so the caller also clears the
     * remember-me tokens.
     */
    private function deleteAllSessions(): int
    {
        if ((string) config('session.driver') !== 'database') {
            return 0;
        }

        $table = (string) config('session.table', 'sessions');
        if (! Schema::hasTable($table)) {
            return 0;
        }

        return (int) DB::table($table)->delete();
    }

    private function forgetRememberedSignIns(): int
    {
        return (int) User::withoutGlobalScopes()
            ->whereNotNull('remember_token')
            ->update(['remember_token' => null]);
    }
}
