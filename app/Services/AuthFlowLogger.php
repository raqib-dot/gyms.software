<?php

namespace App\Services;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

class AuthFlowLogger
{
    public static function enabled(): bool
    {
        return (bool) config('logging.channels.auth_flow.enabled', true);
    }

    public static function traceId(?Request $request = null): string
    {
        $request ??= (app()->bound('request') ? app('request') : null);

        if ($request instanceof Request) {
            $existing = $request->attributes->get('auth_flow_trace_id');
            if (is_string($existing) && $existing !== '') {
                return $existing;
            }

            $headerTrace = $request->headers->get('X-Request-ID')
                ?: $request->headers->get('CF-Ray');

            $traceId = is_string($headerTrace) && trim($headerTrace) !== ''
                ? mb_substr(trim($headerTrace), 0, 80)
                : (string) Str::uuid();

            $request->attributes->set('auth_flow_trace_id', $traceId);

            return $traceId;
        }

        return (string) Str::uuid();
    }

    /**
     * @param array<string, mixed> $context
     */
    public static function log(string $event, array $context = [], string $level = 'debug', ?Request $request = null): void
    {
        if (!self::enabled()) {
            return;
        }

        try {
            $request ??= (app()->bound('request') ? app('request') : null);

            $baseContext = [
                'trace_id' => self::traceId($request instanceof Request ? $request : null),
                'node_role' => config('cluster.node_role'),
                'node_id' => config('cluster.node_id'),
                'host' => $request instanceof Request ? $request->getHost() : null,
                'path' => $request instanceof Request ? '/' . ltrim($request->path(), '/') : null,
                'method' => $request instanceof Request ? $request->method() : null,
                'ip' => $request instanceof Request ? $request->ip() : null,
                'session_id' => ($request instanceof Request && $request->hasSession())
                    ? $request->session()->getId()
                    : null,
            ];

            $merged = array_merge($baseContext, $context);
            $filtered = array_filter($merged, static fn ($value): bool => $value !== null && $value !== '');

            $normalizedLevel = in_array($level, ['debug', 'info', 'notice', 'warning', 'error'], true)
                ? $level
                : 'debug';

            Log::channel('auth_flow')->{$normalizedLevel}($event, $filtered);
        } catch (\Throwable) {
            // Never break auth flow due to logging failures.
        }
    }

    public static function normalizeEmail(?string $email): ?string
    {
        if (!is_string($email)) {
            return null;
        }

        $normalized = mb_strtolower(trim($email));

        return $normalized === '' ? null : $normalized;
    }

    public static function fingerprintToken(?string $token): ?string
    {
        if (!is_string($token) || $token === '') {
            return null;
        }

        return mb_substr(hash('sha256', $token), 0, 16);
    }
}

