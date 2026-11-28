<?php

namespace App\Support\Kiosk;

use App\Models\Gym;
use Illuminate\Http\Request;

/**
 * The address a page opens to reach the fingerprint reader on the gym PC
 * (kiosk-service, ws://127.0.0.1:8765 by default), with a ticket that lets the
 * page in.
 *
 * The reader only answers pages it trusts, so a stranger's site open on the
 * same PC cannot read members' fingerprints. The ticket is how it knows a page
 * came from this site: an HMAC of the host name the page was served from and an
 * expiry time, keyed with the gym's biometric engine API key, which the PC has
 * as FINGERPRINT_ENGINE_API_KEY. The PC checks it against the Origin the browser
 * sends, so a ticket copied onto another site is no use there, and a gym whose
 * address changes (a custom domain, the offline hub on a LAN address) keeps its
 * reader without anyone editing the PC.
 *
 * Must match readerTicketProblem in kiosk-service/src/fingerprint/websocket.mjs.
 */
final class FingerprintReaderUrl
{
    /**
     * Only the first page from a new address needs a ticket that has not run
     * out; the PC remembers the address after that. A week covers a kiosk left
     * on one screen through a holiday closure.
     */
    public const TICKET_LIFETIME_SECONDS = 7 * 24 * 60 * 60;

    private const CONTEXT = 'fingerprint-reader.v1';

    /** Example values from .env.example files, which the PC will not check tickets against. */
    private const PLACEHOLDER_KEYS = ['change-me', 'changeme'];

    /**
     * config('kiosk.fingerprint_ws_url') with a ticket for the page being
     * served, or without one when there is no engine key to sign with.
     */
    public static function for(Request $request, ?Gym $gym): string
    {
        $base = trim((string) config('kiosk.fingerprint_ws_url', ''));
        if ($base === '') {
            return '';
        }

        $key = self::engineApiKey($gym);
        $host = strtolower($request->getHost());
        if ($key === null || $host === '') {
            return $base;
        }

        return self::withTicket($base, self::ticket($key, $host, now()->getTimestamp() + self::TICKET_LIFETIME_SECONDS));
    }

    /**
     * `v1.<expires>.<signature>`: `expires` in Unix seconds, `signature` the
     * unpadded base64url HMAC-SHA256 of `fingerprint-reader.v1|<host>|<expires>`.
     */
    public static function ticket(string $key, string $host, int $expiresAt): string
    {
        $signature = hash_hmac('sha256', self::CONTEXT.'|'.strtolower($host).'|'.$expiresAt, trim($key), true);

        return 'v1.'.$expiresAt.'.'.rtrim(strtr(base64_encode($signature), '+/', '-_'), '=');
    }

    /**
     * The key BiometricService calls the gym's engine with: the gym's own
     * biometric.api_key setting, else BIOMETRIC_API_KEY.
     */
    public static function engineApiKey(?Gym $gym): ?string
    {
        $gymKey = $gym?->getSetting('biometric.api_key');
        $key = is_string($gymKey) && trim($gymKey) !== ''
            ? trim($gymKey)
            : trim((string) config('services.biometric.api_key', ''));

        if ($key === '' || in_array(strtolower($key), self::PLACEHOLDER_KEYS, true)) {
            return null;
        }

        return $key;
    }

    private static function withTicket(string $base, string $ticket): string
    {
        $fragment = '';
        $hash = strpos($base, '#');
        if ($hash !== false) {
            $fragment = substr($base, $hash);
            $base = substr($base, 0, $hash);
        }

        return $base.(str_contains($base, '?') ? '&' : '?').'ticket='.$ticket.$fragment;
    }
}
