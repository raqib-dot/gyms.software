<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\IpUtils;

class LoginIpBlock extends Model
{
    use HasFactory;

    protected $fillable = [
        'ip_address',
        'reason',
        'blocked_by_user_id',
        'blocked_until',
        'is_active',
        'context',
    ];

    protected $casts = [
        'blocked_until' => 'datetime',
        'is_active' => 'boolean',
        'context' => 'array',
    ];

    public function blockedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'blocked_by_user_id');
    }

    public function scopeActive($query)
    {
        return $query
            ->where('is_active', true)
            ->where(function ($inner) {
                $inner->whereNull('blocked_until')
                    ->orWhere('blocked_until', '>', now());
            });
    }

    public static function activeForIp(?string $ipAddress): ?self
    {
        if (!is_string($ipAddress) || !filter_var($ipAddress, FILTER_VALIDATE_IP)) {
            return null;
        }

        return static::query()
            ->active()
            ->where('ip_address', $ipAddress)
            ->first();
    }

    public static function activeForIpAndRole(?string $ipAddress, ?string $role = null): ?self
    {
        $activeBlock = static::activeForIp($ipAddress);
        if ($activeBlock === null) {
            return null;
        }

        if (static::isAdminBypassWhitelisted($ipAddress, $role)) {
            return null;
        }

        return $activeBlock;
    }

    public static function block(
        string $ipAddress,
        ?int $blockedByUserId = null,
        ?int $durationMinutes = null,
        ?string $reason = null,
        ?array $context = null
    ): self {
        $blockMinutes = is_numeric($durationMinutes)
            ? max(1, (int) $durationMinutes)
            : max(1, (int) config('security.auth.ip_blocking.default_manual_block_minutes', 60));

        return static::query()->updateOrCreate(
            ['ip_address' => $ipAddress],
            [
                'reason' => $reason ?: 'Manually blocked from admin login-attempt controls.',
                'blocked_by_user_id' => $blockedByUserId,
                'blocked_until' => now()->addMinutes($blockMinutes),
                'is_active' => true,
                'context' => $context,
            ]
        );
    }

    public static function autoBlockFromFailures(?string $ipAddress, ?int $gymId = null, ?string $role = null): ?self
    {
        if (!(bool) config('security.auth.ip_blocking.enabled', true)) {
            return null;
        }

        if (!is_string($ipAddress) || !filter_var($ipAddress, FILTER_VALIDATE_IP)) {
            return null;
        }

        if (static::isAdminBypassWhitelisted($ipAddress, $role)) {
            return null;
        }

        $existingBlock = static::activeForIp($ipAddress);
        if ($existingBlock !== null) {
            return $existingBlock;
        }

        $windowMinutes = max(1, (int) config('security.auth.ip_blocking.window_minutes', 30));
        $maxFailedAttempts = max(1, (int) config('security.auth.ip_blocking.max_failed_attempts', 10));
        $autoBlockMinutes = max(1, (int) config('security.auth.ip_blocking.auto_block_minutes', 30));

        $recentFailureCount = LoginAttempt::query()
            ->withoutGymScope()
            ->where('ip_address', $ipAddress)
            ->whereIn('status', [LoginAttempt::STATUS_FAILED, LoginAttempt::STATUS_BLOCKED])
            ->where('type', LoginAttempt::TYPE_FAILED)
            ->where('created_at', '>=', now()->subMinutes($windowMinutes))
            ->count();

        if ($recentFailureCount < $maxFailedAttempts) {
            return null;
        }

        $reason = sprintf(
            'Auto-blocked after %d failed login attempts within %d minutes.',
            $recentFailureCount,
            $windowMinutes
        );

        return static::query()->updateOrCreate(
            ['ip_address' => $ipAddress],
            [
                'reason' => $reason,
                'blocked_by_user_id' => null,
                'blocked_until' => now()->addMinutes($autoBlockMinutes),
                'is_active' => true,
                'context' => [
                    'source' => 'auto_bruteforce_protection',
                    'window_minutes' => $windowMinutes,
                    'failed_attempt_count' => $recentFailureCount,
                    'gym_id' => $gymId,
                ],
            ]
        );
    }

    public function unblock(): void
    {
        $this->is_active = false;
        $this->blocked_until = now();
        $this->save();
    }

    public static function terminateActiveSessionsForIp(
        string $ipAddress,
        ?string $role = null,
        ?int $excludeUserId = null,
        ?string $excludeSessionId = null
    ): int
    {
        if (!filter_var($ipAddress, FILTER_VALIDATE_IP)) {
            return 0;
        }

        if ((string) config('session.driver') !== 'database') {
            return 0;
        }

        $sessionTable = (string) config('session.table', 'sessions');
        if ($sessionTable === '' || !Schema::hasTable($sessionTable)) {
            return 0;
        }

        $query = DB::table($sessionTable)->where('ip_address', $ipAddress);

        if (is_string($role) && trim($role) !== '') {
            $query->whereIn('user_id', User::query()->select('id')->where('role', trim($role)));
        }
        if (is_numeric($excludeUserId)) {
            $query->where(function ($inner) use ($excludeUserId) {
                $inner->whereNull('user_id')
                    ->orWhere('user_id', '!=', (int) $excludeUserId);
            });
        }
        if (is_string($excludeSessionId) && trim($excludeSessionId) !== '') {
            $query->where('id', '!=', trim($excludeSessionId));
        }

        $terminatedSessions = $query->delete();

        // If session rows are written with edge proxy IPs (instead of client IP),
        // terminate sessions for users recently authenticated from this client IP.
        $roleFilter = is_string($role) ? trim($role) : '';
        $lookbackMinutes = max(30, (int) config('session.lifetime', 120) * 2);

        $userIdsFromRecentLogin = LoginAttempt::query()
            ->withoutGymScope()
            ->where('ip_address', $ipAddress)
            ->where('status', LoginAttempt::STATUS_SUCCESS)
            ->where('type', LoginAttempt::TYPE_LOGIN)
            ->whereNotNull('user_id')
            ->where('created_at', '>=', now()->subMinutes($lookbackMinutes))
            ->when($roleFilter !== '', function ($inner) use ($roleFilter) {
                $inner->whereHas('user', function ($userQuery) use ($roleFilter) {
                    $userQuery->where('role', $roleFilter);
                });
            })
            ->distinct()
            ->pluck('user_id')
            ->filter(static fn ($id): bool => is_numeric($id))
            ->map(static fn ($id): int => (int) $id)
            ->values();

        if (is_numeric($excludeUserId)) {
            $userIdsFromRecentLogin = $userIdsFromRecentLogin
                ->reject(static fn (int $id): bool => $id === (int) $excludeUserId)
                ->values();
        }

        if ($userIdsFromRecentLogin->isNotEmpty()) {
            $fallbackQuery = DB::table($sessionTable)
                ->whereIn('user_id', $userIdsFromRecentLogin->all());

            if (is_string($excludeSessionId) && trim($excludeSessionId) !== '') {
                $fallbackQuery->where('id', '!=', trim($excludeSessionId));
            }

            $terminatedSessions += $fallbackQuery->delete();
        }

        return $terminatedSessions;
    }

    public static function isAdminBypassWhitelisted(?string $ipAddress, ?string $role): bool
    {
        if ($role !== 'software_admin') {
            return false;
        }

        if (!is_string($ipAddress) || !filter_var($ipAddress, FILTER_VALIDATE_IP)) {
            return false;
        }

        $dbWhitelistMatch = LoginIpWhitelist::activeMatchForIpAndRole($ipAddress, $role);
        if ($dbWhitelistMatch !== null) {
            return true;
        }

        $configCidrs = config('security.auth.ip_blocking.admin_bypass_cidrs', []);
        if (!is_array($configCidrs)) {
            return false;
        }

        foreach ($configCidrs as $cidr) {
            if (!is_string($cidr) || trim($cidr) === '') {
                continue;
            }

            try {
                if (IpUtils::checkIp($ipAddress, trim($cidr))) {
                    return true;
                }
            } catch (\Throwable) {
                // Ignore malformed CIDR entries.
            }
        }

        return false;
    }
}
