<?php

namespace App\Support;

final class LocalBillingSetupNotice
{
    public static function flashKey(string $message, string $default = 'error'): string
    {
        return self::shouldShowAsInfo($message) ? 'info' : $default;
    }

    public static function shouldShowAsInfo(string $message): bool
    {
        return self::isLocalRuntime() && self::isSetupMessage($message);
    }

    private static function isLocalRuntime(): bool
    {
        return app()->environment('local') || (string) config('app.env') === 'local';
    }

    private static function isSetupMessage(string $message): bool
    {
        $message = strtolower(trim($message));

        if ($message === '') {
            return false;
        }

        return str_contains($message, 'stripe billing is not configured')
            || str_contains($message, 'stripe billing is not enabled')
            || str_contains($message, 'missing stripe recurring price configuration')
            || str_contains($message, 'missing its stripe price configuration')
            || str_contains($message, 'not configured for stripe billing')
            || str_contains($message, 'stripe price not configured');
    }
}
