<?php

declare(strict_types=1);

namespace App\Support;

use Illuminate\Database\Connection;

/**
 * The zone a MySQL or MariaDB session reads and writes TIMESTAMP columns in.
 *
 * TenantContext gives the session the gym's zone name where the server has
 * MySQL's zone tables, and today's offset where it does not (the usual case
 * on a gym PC's MariaDB). A clock time read from, or written to, a TIMESTAMP
 * column is in that zone, not in PHP's: with an offset session, a July visit
 * read back in winter comes out at the winter offset. Code that turns such a
 * clock time into a moment, or a moment into one, has to use this zone.
 */
final class DatabaseSessionZone
{
    /**
     * The session's zone name, when it has one PHP knows, or else the offset
     * in force ("+01:00"). Null when the connection is not MySQL or MariaDB,
     * or cannot be asked.
     */
    public static function of(Connection $connection): ?string
    {
        try {
            if (! in_array($connection->getDriverName(), ['mysql', 'mariadb'], true)) {
                return null;
            }

            // A named zone reads each time with the offset of its own date.
            $sessionZone = trim((string) ($connection->selectOne('SELECT @@session.time_zone AS session_zone')->session_zone ?? ''));
            if ($sessionZone !== '' && strtoupper($sessionZone) !== 'SYSTEM' && preg_match('/^[+-]\d/', $sessionZone) !== 1) {
                try {
                    new \DateTimeZone($sessionZone);

                    return $sessionZone;
                } catch (\Throwable) {
                    // A name PHP does not know: fall back to the offset.
                }
            }

            // NOW() follows the session time zone, whether it is an offset, a
            // named zone or SYSTEM, so the difference is the offset in force.
            $diff = (string) ($connection->selectOne('SELECT TIMEDIFF(NOW(), UTC_TIMESTAMP()) AS offset_diff')->offset_diff ?? '');
            if (preg_match('/^(-)?(\d{1,2}):(\d{2})/', $diff, $m) !== 1) {
                return null;
            }

            return sprintf('%s%02d:%s', $m[1] === '-' ? '-' : '+', (int) $m[2], $m[3]);
        } catch (\Throwable) {
            return null;
        }
    }

    /** Whether a zone from of() reads clock times as UTC. */
    public static function isUtc(string $zone): bool
    {
        return in_array(strtoupper(trim($zone)), ['UTC', 'ETC/UTC', 'Z', '+00:00', '-00:00', 'GMT', 'ETC/GMT'], true);
    }
}
