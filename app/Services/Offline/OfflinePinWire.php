<?php

declare(strict_types=1);

namespace App\Services\Offline;

use App\Models\User;
use Illuminate\Encryption\Encrypter;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;

/**
 * Carrying a member's PIN between the gym's server and the PC in the gym.
 *
 * A PIN is stored encrypted with the app key of the machine that holds it,
 * and the two machines never share that key: the installer gives the PC a
 * fresh one, and the server's key must not leave the server because it opens
 * every gym hosted there. So a stored PIN copied across as it is could not be
 * read at the other end. Every PIN typed at a kiosk on the PC was refused as
 * wrong, and the refusals locked the tablet.
 *
 * On the way out the PIN is read with this machine's key and sealed with a
 * key made from the hub's own token, which both ends hold: the PC in its
 * .env, the server in the request the PC has just proved itself with. On the
 * way in it is opened with that key and stored under this machine's key. The
 * server keeps only a hash of the token, so the sealed copy it keeps in its
 * record of a push cannot be read from its database alone.
 */
final class OfflinePinWire
{
    /** Where AuthenticateOfflineHub leaves the token the hub proved itself with. */
    public const REQUEST_TOKEN = 'offline_hub_token';

    private const COLUMN = 'pin_code';

    private const PREFIX = 'offline-pin:v1:';

    public function __construct(
        private readonly OfflineMode $mode,
    ) {}

    /**
     * A users row as it should leave this machine.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function toWire(array $row): array
    {
        if (! array_key_exists(self::COLUMN, $row)) {
            return $row;
        }

        $stored = $row[self::COLUMN];

        // No PIN here means no PIN there. A PIN staff removed because it got
        // out must stop working on the PC too.
        if ($stored === null || $stored === '') {
            return $row;
        }

        // Very old rows hold a bcrypt hash. That needs no key, so it works
        // at both ends as it is.
        if (is_string($stored) && str_starts_with($stored, '$')) {
            return $row;
        }

        $sealer = $this->sealer();
        $pin = $sealer !== null && is_string($stored) ? User::decodePinFromStorage($stored) : null;

        if ($pin === null || $sealer === null) {
            // Unreadable here, or nothing to seal it with. Sent as it is it
            // would overwrite a PIN the other end can read with one it cannot.
            unset($row[self::COLUMN]);

            return $row;
        }

        $row[self::COLUMN] = self::PREFIX.$sealer->encryptString($pin);

        return $row;
    }

    /**
     * A users row as it arrived, with its PIN stored under this machine's key.
     *
     * $pushedByGymId is set when a hub sent the row up. A PIN the cloud gave
     * another member of the gym while the line was down is then refused: two
     * members with one PIN means the kiosk signs one of them in as the other.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    public function fromWire(array $row, ?int $pushedByGymId = null): array
    {
        if (! array_key_exists(self::COLUMN, $row)) {
            return $row;
        }

        $value = $row[self::COLUMN];

        if ($value === null || $value === '') {
            return $row;
        }

        if (! is_string($value)) {
            unset($row[self::COLUMN]);

            return $row;
        }

        if (str_starts_with($value, '$')) {
            // A legacy bcrypt hash works here as it is.
            $pin = null;
        } else {
            // Sealed for the trip, or, from a machine on an older build, the
            // stored value as it is.
            $pin = str_starts_with($value, self::PREFIX)
                ? $this->open(substr($value, strlen(self::PREFIX)))
                : User::decodePinFromStorage($value);

            if ($pin === null) {
                // Nothing this machine can read. Keep whatever PIN the member
                // already has here rather than one nobody can use.
                unset($row[self::COLUMN]);

                return $row;
            }
        }

        if ($pushedByGymId !== null && $this->heldByAnotherMember($pushedByGymId, $row, $pin, $value)) {
            Log::warning('Offline push left a member without a PIN, because another member of the gym already has it', [
                'gym_id' => $pushedByGymId,
                'user_uuid' => $row['uuid'] ?? null,
            ]);

            // On a new member this stores no PIN at all; staff can give them
            // one. An existing member keeps the PIN they have here.
            unset($row[self::COLUMN]);

            return $row;
        }

        if ($pin !== null) {
            $row[self::COLUMN] = User::encodePinForStorage($pin);
        }

        return $row;
    }

    private function open(string $sealed): ?string
    {
        $sealer = $this->sealer();

        if ($sealer === null) {
            return null;
        }

        try {
            $pin = trim((string) $sealer->decryptString($sealed));
        } catch (\Throwable) {
            return null;
        }

        return preg_match('/^\d{5}$/', $pin) === 1 ? $pin : null;
    }

    /**
     * Does another member of this gym already sign in with this PIN?
     *
     * @param  array<string, mixed>  $row
     */
    private function heldByAnotherMember(int $gymId, array $row, ?string $pin, string $value): bool
    {
        $uuid = isset($row['uuid']) && is_string($row['uuid']) ? $row['uuid'] : null;

        $others = DB::table('users')
            ->where('gym_id', $gymId)
            ->whereNull('deleted_at')
            ->whereNotNull(self::COLUMN)
            ->when($uuid !== null, fn ($query) => $query->where('uuid', '!=', $uuid))
            ->pluck(self::COLUMN);

        foreach ($others as $stored) {
            if (! is_string($stored) || $stored === '') {
                continue;
            }

            if ($pin === null) {
                // Only a legacy hash arrived. The same hash string is the
                // only comparison possible without the PIN itself.
                if (hash_equals($stored, $value)) {
                    return true;
                }

                continue;
            }

            $theirs = User::decodePinFromStorage($stored);

            if ($theirs !== null) {
                if (hash_equals($theirs, $pin)) {
                    return true;
                }

                continue;
            }

            try {
                if (str_starts_with($stored, '$') && Hash::check($pin, $stored)) {
                    return true;
                }
            } catch (\Throwable) {
                // Not a hash this app can check; it cannot match either.
            }
        }

        return false;
    }

    private function sealer(): ?Encrypter
    {
        $token = $this->token();

        if ($token === null) {
            return null;
        }

        return new Encrypter(hash_hmac('sha256', 'offline-pin-wire', $token, true), 'aes-256-cbc');
    }

    /**
     * The secret both ends hold: on the PC its own token, on the server the
     * token of the hub whose request this is. Outside such a request the
     * server has none, and PINs are left off rather than sent unreadable.
     */
    private function token(): ?string
    {
        if ($this->mode->isHub()) {
            return $this->mode->hubToken();
        }

        $request = app()->bound('request') ? app('request') : null;
        $token = $request?->attributes->get(self::REQUEST_TOKEN);

        return is_string($token) && $token !== '' ? $token : null;
    }
}
