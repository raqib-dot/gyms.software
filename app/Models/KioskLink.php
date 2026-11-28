<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class KioskLink extends Model
{
    use BelongsToGym, HasFactory;

    protected static ?bool $shortCodeColumnExists = null;

    protected static ?bool $licenseTierColumnExists = null;

    public const TYPE_CHECK_IN = 'check_in';

    public const TYPE_CHECK_OUT = 'check_out';

    public const TYPE_REGISTRATION = 'registration';

    public const TYPE_CLASSES = 'classes';

    public const TYPE_POS = 'pos';

    public const TIER_STANDARD = 'standard';

    public const TIER_PLUS = 'plus';

    /**
     * The kiosk app reports in every 30 seconds while it is on screen. Three
     * missed reports and the Terminals page stops calling it active.
     */
    public const APP_ACTIVE_WINDOW_SECONDS = 90;

    protected $fillable = [
        'gym_id',
        'type',
        'license_tier',
        'settings',
        'short_code',
        'token_hash',
        'token_encrypted',
        'token_prefix',
        'secret_hash',
        'secret_encrypted',
        'secret_prefix',
        'last_used_at',
        'app_active_at',
        'revoked_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'settings' => 'array',
            'last_used_at' => 'datetime',
            'app_active_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    /**
     * Kiosk links are stored in the central/shared DB even in multi_db mode.
     */
    protected function usesTenantConnection(): bool
    {
        return false;
    }

    /**
     * Kiosk links should be scoped to the active gym only.
     */
    protected static function useTenantDatasetScope(): bool
    {
        return false;
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeActive($query)
    {
        return $query->whereNull('revoked_at');
    }

    public function isActive(): bool
    {
        return $this->revoked_at === null;
    }

    /**
     * Whether the kiosk app is open on the terminal right now and showing
     * members its options, going by its last report.
     */
    public function isAppActive(): bool
    {
        return $this->revoked_at === null
            && $this->app_active_at !== null
            && $this->app_active_at->gte(now()->subSeconds(self::APP_ACTIVE_WINDOW_SECONDS));
    }

    /**
     * Decrypt and return the raw token.
     *
     * Returns null when decryption fails (e.g. APP_KEY changed after a
     * server migration).  Callers should handle null gracefully and offer
     * the user a "Rotate" action to re-encrypt with the current key.
     */
    public function token(): ?string
    {
        try {
            return Crypt::decryptString((string) $this->token_encrypted);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return null;
        }
    }

    /**
     * Decrypt and return the raw kiosk secret (if present).
     *
     * Returns null when the column is empty **or** when decryption fails
     * (e.g. APP_KEY changed after a server migration).
     */
    public function secret(): ?string
    {
        $encrypted = (string) ($this->secret_encrypted ?? '');
        if (trim($encrypted) === '') {
            return null;
        }

        try {
            return Crypt::decryptString($encrypted);
        } catch (\Illuminate\Contracts\Encryption\DecryptException) {
            return null;
        }
    }

    public function verifySecret(string $secret): bool
    {
        $secret = trim($secret);
        if ($secret === '') {
            return false;
        }

        $expectedHash = (string) ($this->secret_hash ?? '');
        if ($expectedHash === '') {
            return false;
        }

        return hash_equals($expectedHash, hash('sha256', $secret));
    }

    public static function supportsShortCode(): bool
    {
        if (static::$shortCodeColumnExists !== null) {
            return static::$shortCodeColumnExists;
        }

        try {
            static::$shortCodeColumnExists = Schema::hasColumn('kiosk_links', 'short_code');
        } catch (\Throwable) {
            static::$shortCodeColumnExists = false;
        }

        return static::$shortCodeColumnExists;
    }

    public static function supportsLicenseTier(): bool
    {
        if (static::$licenseTierColumnExists !== null) {
            return static::$licenseTierColumnExists;
        }

        try {
            static::$licenseTierColumnExists = Schema::hasColumn('kiosk_links', 'license_tier');
        } catch (\Throwable) {
            static::$licenseTierColumnExists = false;
        }

        return static::$licenseTierColumnExists;
    }

    /**
     * Resolve an active kiosk link from a raw token.
     */
    public static function resolveToken(string $token): ?self
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        $hash = hash('sha256', $token);
        $short = strtoupper($token);

        // The token is the terminal's identity, whoever else is signed in on
        // the device, so the lookup ignores the session's gym scope. The
        // token/short-code match is grouped: left bare, "OR short_code" sat
        // outside the revoked check and a revoked link still resolved by its
        // full token.
        /** @var self|null $link */
        $link = static::query()
            ->withoutGlobalScope('gym')
            ->whereNull('revoked_at')
            ->where(function ($query) use ($hash, $short): void {
                $query->where('token_hash', $hash);
                if (static::supportsShortCode()) {
                    $query->orWhere('short_code', $short);
                }
            })
            ->first();

        // last_used_at feeds the Terminals page's "last seen" column; minute
        // precision is plenty, and an UPDATE on every kiosk request is not.
        if ($link && ($link->last_used_at === null || $link->last_used_at->lt(now()->subMinutes(5)))) {
            $link->forceFill(['last_used_at' => now()])->save();
        }

        return $link;
    }

    /**
     * Resolve an active kiosk link from its raw secret alone.
     *
     * The kiosk app asks for updates with nothing but the secret: a POS tablet
     * opens /pos, so its stored address has no token in it, while every linked
     * tablet keeps the secret it was given. A secret is 32 random characters,
     * so one identifies a licence as surely as a token does.
     */
    public static function resolveSecret(string $secret): ?self
    {
        $secret = trim($secret);
        if ($secret === '') {
            return null;
        }

        /** @var self|null $link */
        $link = static::query()
            ->where('secret_hash', hash('sha256', $secret))
            ->whereNull('revoked_at')
            ->first();

        // A POS tablet sits on /pos and never touches a token route, so its
        // update check is the only thing that keeps "last seen" honest for it.
        if ($link && ($link->last_used_at === null || $link->last_used_at->lt(now()->subMinutes(5)))) {
            $link->forceFill(['last_used_at' => now()])->save();
        }

        return $link;
    }

    /**
     * Rotate (revoke + re-issue) the token for a given gym + type.
     *
     * Returns the newly created link.
     */
    public static function rotateForGym(int $gymId, string $type, string|int|null $tierOrCreatedBy = null, ?int $createdByUserId = null): self
    {
        $type = static::normalizeType($type);

        $tier = self::TIER_STANDARD;
        if (is_string($tierOrCreatedBy) && in_array($tierOrCreatedBy, static::validTiers(), true)) {
            $tier = static::normalizeTier($tierOrCreatedBy);
        } elseif (is_int($tierOrCreatedBy) && $createdByUserId === null) {
            $createdByUserId = $tierOrCreatedBy;
        }

        return \DB::transaction(function () use ($gymId, $type, $tier, $createdByUserId) {
            // Revoke any existing active token for this type.
            $activeQuery = static::query()
                ->where('gym_id', $gymId)
                ->where('type', $type);

            if (static::supportsLicenseTier()) {
                $activeQuery->where('license_tier', $tier);
            }

            $activeQuery
                ->whereNull('revoked_at')
                ->update(['revoked_at' => now()]);

            $rawToken = static::generateToken();
            $rawSecret = static::generateSecret();

            $attrs = [
                'gym_id' => $gymId,
                'type' => $type,
                'token_hash' => hash('sha256', $rawToken),
                'token_encrypted' => Crypt::encryptString($rawToken),
                'token_prefix' => substr($rawToken, 0, 12),
                'secret_hash' => hash('sha256', $rawSecret),
                'secret_encrypted' => Crypt::encryptString($rawSecret),
                'secret_prefix' => substr($rawSecret, 0, 12),
                'created_by' => $createdByUserId,
            ];

            if (static::supportsLicenseTier()) {
                $attrs['license_tier'] = $tier;
            }

            if (static::supportsShortCode()) {
                $attrs['short_code'] = static::generateUniqueShortCode();
            }

            return static::create($attrs);
        });
    }

    /**
     * Issue an additional active kiosk link without revoking existing links.
     */
    public static function issueForGym(
        int $gymId,
        string $type,
        string $tier = self::TIER_STANDARD,
        ?int $createdByUserId = null,
        array $settings = []
    ): self {
        $type = static::normalizeType($type);
        $tier = static::normalizeTier($tier);

        $gym = Gym::query()->find($gymId);
        if ($gym instanceof Gym && ! $gym->canIssueKioskLink($type, $tier)) {
            throw new \RuntimeException('No terminal licenses are available for this type.');
        }

        $rawToken = static::generateToken();
        $rawSecret = static::generateSecret();

        $attrs = [
            'gym_id' => $gymId,
            'type' => $type,
            'settings' => $settings !== [] ? $settings : null,
            'token_hash' => hash('sha256', $rawToken),
            'token_encrypted' => Crypt::encryptString($rawToken),
            'token_prefix' => substr($rawToken, 0, 12),
            'secret_hash' => hash('sha256', $rawSecret),
            'secret_encrypted' => Crypt::encryptString($rawSecret),
            'secret_prefix' => substr($rawSecret, 0, 12),
            'created_by' => $createdByUserId,
        ];

        if (static::supportsLicenseTier()) {
            $attrs['license_tier'] = $tier;
        }

        if (static::supportsShortCode()) {
            $attrs['short_code'] = static::generateUniqueShortCode();
        }

        return static::create($attrs);
    }

    public static function activeForGym(int $gymId, string $type, string $tier = self::TIER_STANDARD): ?self
    {
        $type = static::normalizeType($type);
        $tier = static::normalizeTier($tier);

        /** @var self|null $link */
        $query = static::query()
            ->where('gym_id', $gymId)
            ->where('type', $type);

        if (static::supportsLicenseTier()) {
            $query->where('license_tier', $tier);
        }

        $link = $query
            ->whereNull('revoked_at')
            ->orderByDesc('id')
            ->first();

        return $link;
    }

    public function revoke(): void
    {
        if ($this->revoked_at !== null) {
            return;
        }

        $this->update(['revoked_at' => now()]);
    }

    public function isPlusEnabled(): bool
    {
        $settings = is_array($this->settings ?? null) ? $this->settings : [];
        if (array_key_exists('plus_enabled', $settings)) {
            return (bool) $settings['plus_enabled'];
        }

        if (static::supportsLicenseTier()) {
            return (string) ($this->license_tier ?? self::TIER_STANDARD) === self::TIER_PLUS;
        }

        return false;
    }

    /**
     * The card reader this terminal takes payments on, if one is assigned.
     *
     * A reader serves the room it sits in, not the gym, so which one a terminal
     * pushes to belongs to the licence rather than to the gym's settings: a
     * sign-in kiosk on the front desk and a registration kiosk in the studio
     * are two different devices with two different readers beside them.
     *
     * Returns null when nothing is assigned and when the assigned reader has
     * been removed — both mean the same thing to a caller: no reader here.
     */
    public function cardReader(): ?StripeTerminalReader
    {
        $readerId = $this->cardReaderId();
        if ($readerId <= 0) {
            return null;
        }

        if (! Schema::hasTable('stripe_terminal_readers')) {
            return null;
        }

        return StripeTerminalReader::query()
            ->where('id', $readerId)
            ->where('gym_id', (int) $this->gym_id)
            ->whereNull('archived_at')
            ->first();
    }

    public function cardReaderId(): int
    {
        $settings = is_array($this->settings ?? null) ? $this->settings : [];

        return (int) ($settings['card_reader_id'] ?? 0);
    }

    /**
     * @return array<int, string>
     */
    public static function validTypes(): array
    {
        return [
            self::TYPE_CHECK_IN,
            self::TYPE_CHECK_OUT,
            self::TYPE_REGISTRATION,
            self::TYPE_CLASSES,
            self::TYPE_POS,
        ];
    }

    /**
     * Staff-facing name for a terminal type ("Sign-in", "Registration", ...).
     */
    public static function typeLabel(?string $type): string
    {
        return match ($type) {
            self::TYPE_CHECK_IN => 'Sign-in',
            self::TYPE_CHECK_OUT => 'Check-out',
            self::TYPE_REGISTRATION => 'Registration',
            self::TYPE_CLASSES => 'Classes',
            self::TYPE_POS => 'POS',
            default => ucwords(str_replace('_', ' ', (string) $type)),
        };
    }

    /**
     * @return array<int, string>
     */
    public static function validTiers(): array
    {
        return [
            self::TIER_STANDARD,
            self::TIER_PLUS,
        ];
    }

    /**
     * Resolve the kiosk page route name for a given terminal link type.
     */
    public static function routeNameForType(?string $type): string
    {
        return match ($type) {
            self::TYPE_CHECK_OUT => 'kiosk.checkout',
            self::TYPE_REGISTRATION => 'kiosk.registration',
            self::TYPE_CLASSES => 'kiosk.classes',
            self::TYPE_POS => 'kiosk.pos',
            default => 'kiosk.index',
        };
    }

    protected static function normalizeType(string $type): string
    {
        $type = trim($type);
        if (! in_array($type, static::validTypes(), true)) {
            throw new \InvalidArgumentException('Invalid kiosk link type');
        }

        return $type;
    }

    protected static function normalizeTier(string $tier): string
    {
        $tier = trim($tier);
        if (! in_array($tier, static::validTiers(), true)) {
            throw new \InvalidArgumentException('Invalid kiosk link license tier');
        }

        return $tier;
    }

    /**
     * Generate a URL-safe token.
     */
    protected static function generateToken(): string
    {
        // 64 chars, alphanumeric; URL-safe and high entropy.
        return Str::random(64);
    }

    /**
     * Generate a URL-safe kiosk secret.
     */
    protected static function generateSecret(): string
    {
        // 32 chars, alphanumeric; URL-safe and high entropy.
        return Str::random(32);
    }

    /**
     * Generate a short, human-enterable code used by kiosk wrapper apps.
     */
    protected static function generateShortCode(int $length = 10): string
    {
        // Uppercase base62 for readability.
        return strtoupper(Str::random($length));
    }

    /**
     * Generate a unique short code (best-effort) with a hard failure if we can't.
     */
    public static function generateUniqueShortCode(): string
    {
        if (! static::supportsShortCode()) {
            throw new \RuntimeException('short_code column is not available; run migrations first');
        }

        for ($i = 0; $i < 20; $i++) {
            $candidate = static::generateShortCode(10);
            if (! static::query()->where('short_code', $candidate)->exists()) {
                return $candidate;
            }
        }

        throw new \RuntimeException('Failed to generate a unique kiosk short code');
    }
}
