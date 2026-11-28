<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Crypt;

/**
 * Carrying a gym's encrypted values to another node when the gym moves.
 *
 * Member PINs, two-factor secrets, payment provider tokens and kiosk link
 * tokens are stored encrypted with the app key of the node that holds them,
 * and every node has a key of its own. Copied across as they are, the target
 * cannot read them: every PIN is refused at the kiosk, staff with two-factor
 * cannot sign in, and reading a payment token throws.
 *
 * On the way out, each value this node can read is added to its row under
 * READABLE, next to the stored value. The package only travels over the
 * signed internal API and is not kept. On the way in, those values are stored
 * again under the target's key. A value the source could not read stays as it
 * was stored, and a target on an older build ignores READABLE and copies the
 * stored value as before.
 */
final class TenantMoveSecrets
{
    public const READABLE = '_readable';

    private const PIN = 'pin_code';

    /** users columns written with encrypt(), which serializes. */
    private const USER_COLUMNS = ['two_factor_secret', 'two_factor_recovery_codes'];

    /** Columns of the gym's own tables, written with Crypt::encryptString(). */
    private const TABLE_COLUMNS = [
        'gym_payment_connections' => ['access_token', 'refresh_token'],
        'kiosk_links' => ['token_encrypted', 'secret_encrypted'],
    ];

    /**
     * A users row as it should leave this node.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public static function openUser(array $row): array
    {
        $readable = [];

        // A legacy bcrypt PIN decodes to null. It needs no key, so it works
        // on the target as it is.
        $pin = is_string($row[self::PIN] ?? null) ? User::decodePinFromStorage($row[self::PIN]) : null;
        if ($pin !== null) {
            $readable[self::PIN] = $pin;
        }

        foreach (self::USER_COLUMNS as $column) {
            $plain = self::read($row[$column] ?? null, true);
            if ($plain !== null) {
                $readable[$column] = $plain;
            }
        }

        return self::withReadable($row, $readable);
    }

    /**
     * The gym's exported table rows as they should leave this node.
     *
     * @param  array<string, mixed>  $tables
     * @return array<string, mixed>
     */
    public static function openTables(array $tables): array
    {
        foreach (self::TABLE_COLUMNS as $table => $columns) {
            if (! is_array($tables[$table] ?? null)) {
                continue;
            }

            foreach ($tables[$table] as $index => $row) {
                if (! is_array($row)) {
                    continue;
                }

                $readable = [];
                foreach ($columns as $column) {
                    $plain = self::read($row[$column] ?? null, false);
                    if ($plain !== null) {
                        $readable[$column] = $plain;
                    }
                }

                $tables[$table][$index] = self::withReadable($row, $readable);
            }
        }

        return $tables;
    }

    /**
     * The attributes to store for a users row that arrived in a package.
     *
     * @param  array<string, mixed>  $row  the row as it arrived
     * @param  array<string, mixed>  $attrs  the attributes picked from it
     * @return array<string, mixed>
     */
    public static function sealUser(array $row, array $attrs): array
    {
        $readable = is_array($row[self::READABLE] ?? null) ? $row[self::READABLE] : [];

        $pin = $readable[self::PIN] ?? null;
        if (is_string($pin) && preg_match('/^\d{5}$/', $pin) === 1) {
            $attrs[self::PIN] = User::encodePinForStorage($pin);
        }

        foreach (self::USER_COLUMNS as $column) {
            $plain = $readable[$column] ?? null;
            if (is_string($plain) && $plain !== '') {
                $attrs[$column] = Crypt::encrypt($plain);
            }
        }

        return $attrs;
    }

    /**
     * The columns to store for a table row that arrived in a package.
     *
     * @param  array<string, mixed>  $row  the row as it arrived
     * @param  array<string, mixed>  $new  the columns picked from it
     * @return array<string, mixed>
     */
    public static function sealRow(string $table, array $row, array $new): array
    {
        $readable = is_array($row[self::READABLE] ?? null) ? $row[self::READABLE] : [];

        foreach (self::TABLE_COLUMNS[$table] ?? [] as $column) {
            $plain = $readable[$column] ?? null;
            if (array_key_exists($column, $new) && is_string($plain) && $plain !== '') {
                $new[$column] = Crypt::encryptString($plain);
            }
        }

        return $new;
    }

    private static function read(mixed $stored, bool $serialized): ?string
    {
        if (! is_string($stored) || $stored === '') {
            return null;
        }

        try {
            $plain = $serialized ? Crypt::decrypt($stored) : Crypt::decryptString($stored);
        } catch (\Throwable) {
            return null;
        }

        // The package is sent as JSON, which takes valid UTF-8 only.
        return is_string($plain) && $plain !== '' && mb_check_encoding($plain, 'UTF-8') ? $plain : null;
    }

    /**
     * @param  array<string, mixed>  $row
     * @param  array<string, string>  $readable
     * @return array<string, mixed>
     */
    private static function withReadable(array $row, array $readable): array
    {
        if ($readable !== []) {
            $row[self::READABLE] = $readable;
        }

        return $row;
    }
}
