<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class KioskDownloadAccess
{
    private const SETTING_KEY = 'kiosk_app.download_password_hash';

    private const SESSION_KEY = 'kiosk_download_access';

    public function isConfigured(): bool
    {
        return $this->passwordHash() !== '';
    }

    public function setPassword(string $password): void
    {
        if (strlen($password) > 72) {
            throw new \InvalidArgumentException('Download passwords must not exceed 72 bytes.');
        }
        Setting::set(self::SETTING_KEY, Hash::make($password));
    }

    public function isUnlocked(Request $request): bool
    {
        $grant = $request->session()->get(self::SESSION_KEY);
        $hash = $this->passwordHash();

        return $hash !== ''
            && is_array($grant)
            && (int) ($grant['expires_at'] ?? 0) > now()->timestamp
            && hash_equals($this->fingerprint($hash), (string) ($grant['fingerprint'] ?? ''));
    }

    public function unlock(Request $request, string $password): bool
    {
        $hash = $this->passwordHash();
        if ($hash === '' || strlen($password) > 72 || ! Hash::check($password, $hash)) {
            return false;
        }

        $request->session()->regenerate(true);
        $request->session()->put(self::SESSION_KEY, [
            'fingerprint' => $this->fingerprint($hash),
            'expires_at' => now()->addHours(8)->timestamp,
        ]);

        return true;
    }

    public function lock(Request $request): void
    {
        $request->session()->forget(self::SESSION_KEY);
    }

    private function passwordHash(): string
    {
        return (string) Setting::get(self::SETTING_KEY, '');
    }

    private function fingerprint(string $hash): string
    {
        return hash_hmac('sha256', $hash, (string) config('app.key'));
    }
}
