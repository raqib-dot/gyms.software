<?php

declare(strict_types=1);

namespace App\Services\Offline;

use App\Models\Gym;
use App\Models\OfflineHub;
use App\Support\Kiosk\PairingWords;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * The one time a hub has to be online.
 *
 * A PC in a gym is useless until it has been told which gym it is a copy of
 * and been given something to prove it. That happens once, over the internet:
 *
 *   1. the owner generates a code on their gym's page;
 *   2. the installer on the PC sends the code up;
 *   3. we hand back a uuid and a token and write the PC into the register;
 *   4. the PC pulls the whole gym down and is on its own from then on.
 *
 * The code is three words, the same shape staff already type when pairing a
 * kiosk, because it gets read down a phone line to whoever is standing next to
 * the PC. It is single-use and dies after half an hour.
 *
 * The token is returned in plaintext exactly once and stored hashed. There is
 * no way to read it back afterwards; a gym that loses it activates again.
 */
class OfflineHubActivationService
{
    public const CODE_TTL_MINUTES = 30;

    private const CACHE_PREFIX = 'offline:hub:activation:';

    /**
     * Cloud side. Make a code the gym can read out.
     *
     * @return array{code: string, display: string, expires_at: string}
     */
    public function issueCode(Gym $gym, ?string $label = null): array
    {
        // A live code must be unique; retry on the (very unlikely) collision.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = PairingWords::generate();

            if (Cache::has(self::CACHE_PREFIX.$code)) {
                continue;
            }

            Cache::put(
                self::CACHE_PREFIX.$code,
                ['gym_id' => (int) $gym->id, 'label' => $label],
                now()->addMinutes(self::CODE_TTL_MINUTES),
            );

            return [
                'code' => $code,
                'display' => PairingWords::display($code),
                'expires_at' => now()->addMinutes(self::CODE_TTL_MINUTES)->toIso8601String(),
            ];
        }

        throw new \RuntimeException('Could not allocate an activation code.');
    }

    /**
     * Cloud side. Turn a code into a hub.
     *
     * @return array{hub: OfflineHub, token: string}|null  null when the code is wrong or expired
     */
    public function redeem(string $code, array $meta = []): ?array
    {
        $code = PairingWords::normalize($code);

        if ($code === null) {
            return null;
        }

        $key = self::CACHE_PREFIX.$code;
        $claim = Cache::get($key);

        if (! is_array($claim) || ! isset($claim['gym_id'])) {
            return null;
        }

        // Single use. Pulled before the hub is written so two installers
        // racing the same code cannot both get one.
        Cache::forget($key);

        $gym = Gym::query()->find((int) $claim['gym_id']);

        if (! $gym instanceof Gym) {
            return null;
        }

        $token = Str::random(64);

        $hub = OfflineHub::query()->create([
            'gym_id' => (int) $gym->id,
            'uuid' => (string) Str::uuid(),
            'token_hash' => Hash::make($token),
            'label' => $this->shortString($meta['label'] ?? $claim['label'] ?? null, 191),
            'lan_url' => $this->lanUrl($meta['lan_url'] ?? null),
            'app_version' => $this->shortString($meta['app_version'] ?? null, 32),
            'status' => OfflineHub::STATUS_ACTIVE,
            'activated_at' => now(),
        ]);

        return ['hub' => $hub, 'token' => $token];
    }

    /**
     * Cloud side. Is this the hub it says it is?
     *
     * Checked on every request, not just at activation: a token that was
     * revoked this morning must stop working this afternoon.
     */
    public function authenticate(?string $uuid, ?string $token): ?OfflineHub
    {
        if (! is_string($uuid) || $uuid === '' || ! is_string($token) || $token === '') {
            return null;
        }

        $hub = OfflineHub::query()->withoutGlobalScopes()->where('uuid', $uuid)->first();

        if (! $hub instanceof OfflineHub || ! $hub->isActive()) {
            return null;
        }

        if (! Hash::check($token, (string) $hub->token_hash)) {
            return null;
        }

        return $hub;
    }

    /**
     * Cloud side. Stop a hub syncing.
     *
     * Revoking does not delete what it already sent. The gym's takings from
     * the week the PC was stolen are still the gym's takings.
     *
     * From the next request its token is refused (authenticate() checks the
     * status every time), and kiosks are no longer given its address.
     * Run from `php artisan offline:hub-revoke`.
     */
    public function revoke(OfflineHub $hub): void
    {
        $hub->forceFill(['status' => OfflineHub::STATUS_REVOKED])->save();
    }

    /**
     * The address a hub reports for itself, or null when it is not one a
     * kiosk should be sent to.
     *
     * The server hands this to every kiosk page of the gym as the place to
     * send PINs and fingerprints when the line drops, and it arrives from
     * the PC. So only a plain http(s) address with a host is kept: no
     * user:password part, nothing that is not a web address, no loopback.
     */
    public function lanUrl(mixed $value): ?string
    {
        $url = $this->shortString($value, 191);

        if ($url === null) {
            return null;
        }

        $parts = parse_url($url);

        if (! is_array($parts)
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user'])
            || isset($parts['pass'])) {
            return null;
        }

        $host = strtolower(trim((string) $parts['host'], '[]'));

        if ($host === 'localhost' || $host === '::1' || str_starts_with($host, '127.')) {
            return null;
        }

        return rtrim($url, '/');
    }

    private function shortString(mixed $value, int $length): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
