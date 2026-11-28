<?php

namespace App\Models;

use App\Services\TenantContext;
use App\Support\ClientIp;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class LoginAttempt extends Model
{
    use HasFactory, BelongsToGym;

    /**
     * Cache table-column lookups per connection/table.
     *
     * @var array<string, bool>
     */
    protected static array $columnSupportCache = [];

    protected $fillable = [
        'gym_id',
        'user_id',
        'type',
        'method',
        'status',
        'email',
        'pin_code',
        'ip_address',
        'user_agent',
        'location',
        'device_type',
        'failure_reason',
        'failed_attempts',
        'blocked_until',
        'context',
    ];

    protected $casts = [
        'blocked_until' => 'datetime',
        'failed_attempts' => 'integer',
        'context' => 'array',
    ];

    // ==================
    // CONSTANTS
    // ==================

    const TYPE_LOGIN = 'login';
    const TYPE_LOGOUT = 'logout';
    const TYPE_PIN = 'pin';
    const TYPE_BIOMETRIC = 'biometric';
    const TYPE_FAILED = 'failed';

    const METHOD_EMAIL = 'email';
    const METHOD_PIN = 'pin';
    const METHOD_BIOMETRIC = 'biometric';
    const METHOD_QR_CODE = 'qr_code';

    const STATUS_SUCCESS = 'success';
    const STATUS_FAILED = 'failed';
    const STATUS_BLOCKED = 'blocked';

    // ==================
    // RELATIONSHIPS
    // ==================

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    // ==================
    // SCOPES
    // ==================

    public function scopeSuccessful($query)
    {
        return $query->where('status', self::STATUS_SUCCESS);
    }

    public function scopeFailed($query)
    {
        return $query->where('status', self::STATUS_FAILED);
    }

    public function scopeRecent($query, int $hours = 24)
    {
        return $query->where('created_at', '>=', now()->subHours($hours));
    }

    public function scopeForGym($query, int $gymId)
    {
        return $query->where('gym_id', $gymId);
    }

    public function scopeLogins($query)
    {
        return $query->where('type', self::TYPE_LOGIN);
    }

    public function scopeLogouts($query)
    {
        return $query->where('type', self::TYPE_LOGOUT);
    }

    // ==================
    // STATIC METHODS
    // ==================

    /**
     * Log a successful login.
     */
    public static function logSuccess(
        ?User $user,
        string $method = self::METHOD_EMAIL,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?array $context = null
    ): self {
        $gymId = is_numeric($user?->gym_id) ? (int) $user->gym_id : null;
        TenantContext::applyGymTimezoneByGymId($gymId);

        return static::persistAttempt([
            'gym_id' => $gymId,
            'user_id' => $user?->id,
            'type' => self::TYPE_LOGIN,
            'method' => $method,
            'status' => self::STATUS_SUCCESS,
            'email' => $user?->email,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'device_type' => static::detectDeviceType($userAgent),
            'failed_attempts' => 0,
        ], $context, 'success');
    }

    /**
     * Log a logout.
     */
    public static function logLogout(
        User $user,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?array $context = null
    ): self {
        TenantContext::applyGymTimezoneByGymId((int) $user->gym_id);

        return static::persistAttempt([
            'gym_id' => $user->gym_id,
            'user_id' => $user->id,
            'type' => self::TYPE_LOGOUT,
            'method' => self::METHOD_EMAIL,
            'status' => self::STATUS_SUCCESS,
            'email' => $user->email,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'device_type' => static::detectDeviceType($userAgent),
            'failed_attempts' => 0,
        ], $context, 'logout');
    }

    /**
     * Log a failed login attempt.
     */
    public static function logFailure(
        ?string $email,
        string $method = self::METHOD_EMAIL,
        string $reason = 'Invalid credentials',
        ?int $gymId = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        ?array $context = null
    ): self {
        TenantContext::applyGymTimezoneByGymId($gymId);

        $failedAttempts = static::getFailedAttemptCount($email, $ipAddress) + 1;

        return static::persistAttempt([
            'gym_id' => $gymId,
            'user_id' => null,
            'type' => self::TYPE_FAILED,
            'method' => $method,
            'status' => self::STATUS_FAILED,
            'email' => $email,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'device_type' => static::detectDeviceType($userAgent),
            'failure_reason' => $reason,
            'failed_attempts' => $failedAttempts,
        ], $context, 'failed');
    }

    /**
     * Log an explicitly blocked login attempt.
     */
    public static function logBlocked(
        ?string $email,
        string $method = self::METHOD_EMAIL,
        string $reason = 'IP temporarily blocked',
        ?int $gymId = null,
        ?string $ipAddress = null,
        ?string $userAgent = null,
        $blockedUntil = null,
        ?array $context = null
    ): self {
        TenantContext::applyGymTimezoneByGymId($gymId);

        $failedAttempts = static::getFailedAttemptCount($email, $ipAddress) + 1;

        return static::persistAttempt([
            'gym_id' => $gymId,
            'user_id' => null,
            'type' => self::TYPE_FAILED,
            'method' => $method,
            'status' => self::STATUS_BLOCKED,
            'email' => $email,
            'ip_address' => $ipAddress,
            'user_agent' => $userAgent,
            'device_type' => static::detectDeviceType($userAgent),
            'failure_reason' => $reason,
            'failed_attempts' => $failedAttempts,
            'blocked_until' => $blockedUntil,
        ], $context, 'blocked');
    }

    /**
     * Log a PIN check-in attempt.
     */
    public static function logPinAttempt(
        int $gymId,
        ?User $user,
        bool $success,
        ?string $pin = null,
        ?string $reason = null,
        ?string $ipAddress = null,
        ?array $context = null
    ): self {
        TenantContext::applyGymTimezoneByGymId($gymId);

        $failedAttempts = $success ? 0 : (static::getFailedAttemptCount($user?->email, $ipAddress) + 1);

        return static::persistAttempt([
            'gym_id' => $gymId,
            'user_id' => $user?->id,
            'type' => self::TYPE_PIN,
            'method' => self::METHOD_PIN,
            'status' => $success ? self::STATUS_SUCCESS : self::STATUS_FAILED,
            'pin_code' => $pin ? substr($pin, 0, 2) . '**' : null, // Mask PIN
            'ip_address' => $ipAddress,
            'email' => $user?->email,
            'failure_reason' => $reason,
            'failed_attempts' => $failedAttempts,
        ], $context, 'pin');
    }

    /**
     * Detect device type from user agent.
     */
    protected static function detectDeviceType(?string $userAgent): string
    {
        if (!$userAgent) {
            return 'unknown';
        }

        $userAgent = strtolower($userAgent);

        if (str_contains($userAgent, 'mobile') || str_contains($userAgent, 'android') || str_contains($userAgent, 'iphone')) {
            return 'mobile';
        }

        if (str_contains($userAgent, 'tablet') || str_contains($userAgent, 'ipad')) {
            return 'tablet';
        }

        return 'desktop';
    }

    /**
     * Check if IP is blocked due to too many failed attempts.
     */
    public static function isIpBlocked(string $ipAddress, int $maxAttempts = 5, int $blockMinutes = 30): bool
    {
        if (LoginIpBlock::activeForIp($ipAddress) !== null) {
            return true;
        }

        $recentFailures = static::where('ip_address', $ipAddress)
            ->where('status', self::STATUS_FAILED)
            ->where('created_at', '>=', now()->subMinutes($blockMinutes))
            ->count();

        return $recentFailures >= $maxAttempts;
    }

    /**
     * Get failed attempt count for an IP or email.
     */
    public static function getFailedAttemptCount(?string $email = null, ?string $ipAddress = null, int $minutes = 30): int
    {
        $query = static::where('status', self::STATUS_FAILED)
            ->where('created_at', '>=', now()->subMinutes($minutes));

        $hasEmail = is_string($email) && $email !== '';
        $hasIp = is_string($ipAddress) && $ipAddress !== '';

        if ($hasEmail || $hasIp) {
            $query->where(function ($inner) use ($email, $ipAddress, $hasEmail, $hasIp) {
                if ($hasEmail) {
                    $inner->where('email', $email);
                }

                if ($hasIp) {
                    $hasEmail
                        ? $inner->orWhere('ip_address', $ipAddress)
                        : $inner->where('ip_address', $ipAddress);
                }
            });
        }

        return $query->count();
    }

    /**
     * Persist and emit a structured log entry.
     */
    protected static function persistAttempt(array $attributes, ?array $context = null, string $event = 'login'): self
    {
        $enrichedContext = static::buildContext($context);
        $ipFromContext = static::resolveIpAddress($enrichedContext);
        $uaFromContext = isset($enrichedContext['user_agent']) && is_string($enrichedContext['user_agent'])
            ? $enrichedContext['user_agent']
            : null;

        $explicitIp = $attributes['ip_address'] ?? null;
        $explicitIp = is_string($explicitIp) ? trim($explicitIp) : null;
        $explicitIpValid = is_string($explicitIp) && filter_var($explicitIp, FILTER_VALIDATE_IP);
        $requestIpFromContext = isset($enrichedContext['request_ip']) && is_string($enrichedContext['request_ip'])
            ? trim($enrichedContext['request_ip'])
            : null;

        if (!$explicitIpValid) {
            $attributes['ip_address'] = $ipFromContext;
        } elseif (
            $ipFromContext !== null
            && $requestIpFromContext !== null
            && $explicitIp === $requestIpFromContext
        ) {
            // Caller provided the raw request IP (often proxy edge IP): upgrade to resolved client IP.
            $attributes['ip_address'] = $ipFromContext;
        } else {
            $attributes['ip_address'] = $explicitIp;
        }

        $attributes['user_agent'] = $attributes['user_agent'] ?? $uaFromContext;
        $attributes['device_type'] = $attributes['device_type'] ?? static::detectDeviceType($attributes['user_agent'] ?? null);
        $attributes['location'] = $attributes['location'] ?? static::resolveLocation($enrichedContext);

        if (static::supportsColumn('context')) {
            $attributes['context'] = $enrichedContext;
        }

        $attempt = static::create($attributes);
        static::writeStructuredLog($attempt, $event);

        return $attempt;
    }

    /**
     * Build request metadata for forensics and debugging.
     */
    protected static function buildContext(?array $context = null): array
    {
        $context = is_array($context) ? $context : [];

        $request = app()->bound('request') ? app('request') : null;
        if (!($request instanceof Request)) {
            return static::filterContext($context);
        }

        $route = $request->route();
        $clientIp = ClientIp::forRequest($request);

        $defaultContext = [
            'request_id' => $request->header('x-request-id') ?: $request->header('cf-ray'),
            'method' => $request->getMethod(),
            'path' => $request->path(),
            'full_url' => $request->fullUrl(),
            'route_name' => $route?->getName(),
            'route_uri' => $route && method_exists($route, 'uri') ? $route->uri() : null,
            'host' => $request->getHost(),
            'scheme' => $request->getScheme(),
            'referer' => $request->headers->get('referer'),
            'origin' => $request->headers->get('origin'),
            'accept_language' => $request->header('accept-language'),
            'remote_addr' => $request->server('REMOTE_ADDR'),
            'request_ip' => $request->ip(),
            // As it arrived; TrustProxies replaces the header with the resolved address.
            'forwarded_for' => $clientIp->forwardedFor,
            'real_ip' => $request->header('x-real-ip'),
            'forwarded' => $request->header('forwarded'),
            'via' => $request->header('via'),
            'cf_connecting_ip' => $request->header('cf-connecting-ip'),
            'cf_ipcountry' => $request->header('cf-ipcountry'),
            'cf_ray' => $request->header('cf-ray'),
            'cf_visitor' => $request->header('cf-visitor'),
            'user_agent' => $request->userAgent(),
            'session_id' => $request->hasSession() ? $request->session()->getId() : null,
            'node_role' => config('cluster.node_role'),
            'app_env' => app()->environment(),
        ];

        return static::filterContext(array_merge($defaultContext, static::resolveClientIpMetadata($clientIp), $context));
    }

    /**
     * Keep metadata compact and serializable.
     */
    protected static function filterContext(array $context): array
    {
        $filtered = [];

        foreach ($context as $key => $value) {
            if ($value === null || $value === '') {
                continue;
            }

            if (is_string($value) && mb_strlen($value) > 4096) {
                $filtered[$key] = mb_substr($value, 0, 4096);
                continue;
            }

            if (is_scalar($value) || is_array($value)) {
                $filtered[$key] = $value;
            }
        }

        return $filtered;
    }

    protected static function resolveLocation(array $context): ?string
    {
        $country = $context['cf_ipcountry'] ?? null;

        return is_string($country) && $country !== '' ? $country : null;
    }

    /**
     * Only the resolved address counts. The raw CF-Connecting-IP and
     * X-Forwarded-For values in the context can be sent by anyone.
     */
    protected static function resolveIpAddress(array $context): ?string
    {
        $ip = $context['resolved_client_ip'] ?? null;

        return is_string($ip) && filter_var($ip, FILTER_VALIDATE_IP) ? $ip : null;
    }

    /**
     * Where the client address came from, kept with the attempt so an admin can
     * see why that address was recorded.
     */
    protected static function resolveClientIpMetadata(ClientIp $clientIp): array
    {
        return [
            'proxy_type' => $clientIp->proxyType,
            'ip_source' => $clientIp->source,
            'resolved_client_ip' => $clientIp->address,
        ];
    }

    /**
     * The visitor's address, resolved as described on App\Support\ClientIp.
     * Inside a web request this is the same address $request->ip() returns.
     */
    public static function resolveClientIpForRequest(?Request $request = null): ?string
    {
        $request ??= app()->bound('request') ? app('request') : null;

        if (!($request instanceof Request)) {
            return null;
        }

        return ClientIp::forRequest($request)->address;
    }

    /**
     * Write to a dedicated rotating login-attempt log.
     */
    protected static function writeStructuredLog(self $attempt, string $event): void
    {
        try {
            Log::channel('login_attempts')->info('login_attempt.' . $event, [
                'attempt_id' => $attempt->id,
                'gym_id' => $attempt->gym_id,
                'user_id' => $attempt->user_id,
                'email' => $attempt->email,
                'type' => $attempt->type,
                'method' => $attempt->method,
                'status' => $attempt->status,
                'ip_address' => $attempt->ip_address,
                'device_type' => $attempt->device_type,
                'failure_reason' => $attempt->failure_reason,
                'failed_attempts' => $attempt->failed_attempts,
                'blocked_until' => $attempt->blocked_until?->toIso8601String(),
                'context' => $attempt->context,
                'created_at' => $attempt->created_at?->toIso8601String(),
            ]);
        } catch (\Throwable) {
            // Never fail login/logout flow because audit logging fails.
        }
    }

    protected static function supportsColumn(string $column): bool
    {
        $model = new static();
        $connection = $model->getConnectionName() ?? config('database.default');
        $table = $model->getTable();
        $cacheKey = "{$connection}.{$table}.{$column}";

        if (array_key_exists($cacheKey, static::$columnSupportCache)) {
            return static::$columnSupportCache[$cacheKey];
        }

        try {
            static::$columnSupportCache[$cacheKey] = Schema::connection($connection)->hasColumn($table, $column);
        } catch (\Throwable) {
            static::$columnSupportCache[$cacheKey] = false;
        }

        return static::$columnSupportCache[$cacheKey];
    }
}
