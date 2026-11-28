<?php

namespace App\Services;

class ClusterUserSyncContext
{
    private static bool $suppressed = false;

    private static bool $savingPasswordFromAdmin = false;

    public static function isSuppressed(): bool
    {
        return self::$suppressed;
    }

    public static function isSavingPasswordFromAdmin(): bool
    {
        return self::$savingPasswordFromAdmin;
    }

    /**
     * Save a password the admin node sent to this node. The account still
     * goes back to the admin node with its password as it now stands, but
     * not marked as a change made here, which would end the owner's sessions
     * on the admin node while they are changing their password there.
     *
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public static function savingPasswordFromAdmin(callable $callback): mixed
    {
        $previous = self::$savingPasswordFromAdmin;
        self::$savingPasswordFromAdmin = true;

        try {
            return $callback();
        } finally {
            self::$savingPasswordFromAdmin = $previous;
        }
    }

    /**
     * @template T
     * @param callable():T $callback
     * @return T
     */
    public static function withoutDispatch(callable $callback): mixed
    {
        $previous = self::$suppressed;
        self::$suppressed = true;

        try {
            return $callback();
        } finally {
            self::$suppressed = $previous;
        }
    }
}

