<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/**
 * A three-word pairing code a kiosk is showing on its setup screen, waiting
 * for staff to type it into their gym's Terminals page. Lives on the admin
 * node; see KioskPairingService.
 */
class KioskPairing extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_CLAIMED = 'claimed';

    public const STATUS_CONSUMED = 'consumed';

    public const STATUS_EXPIRED = 'expired';

    protected $fillable = [
        'code',
        'poll_token_hash',
        'kiosk_type',
        'device',
        'status',
        'gym_id',
        'gym_uuid',
        'kiosk_link_id',
        'payload_encrypted',
        'claimed_at',
        'consumed_at',
        'last_polled_at',
        'expires_at',
    ];

    protected function casts(): array
    {
        return [
            'device' => 'array',
            'claimed_at' => 'datetime',
            'consumed_at' => 'datetime',
            'last_polled_at' => 'datetime',
            'expires_at' => 'datetime',
        ];
    }

    public function scopeLive(Builder $query): Builder
    {
        return $query->where('expires_at', '>', now())
            ->whereIn('status', [self::STATUS_PENDING, self::STATUS_CLAIMED]);
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED || $this->expires_at === null || $this->expires_at->isPast();
    }

    public function isPending(): bool
    {
        return $this->status === self::STATUS_PENDING && ! $this->isExpired();
    }

    public function isClaimed(): bool
    {
        return $this->status === self::STATUS_CLAIMED && ! $this->isExpired();
    }

    public function pollTokenMatches(string $token): bool
    {
        $token = trim($token);

        return $token !== '' && hash_equals((string) $this->poll_token_hash, hash('sha256', $token));
    }

    /**
     * @param  array{url: string, secret: string, type: string, gym_name?: string}  $payload
     */
    public function storePayload(array $payload): void
    {
        $this->payload_encrypted = Crypt::encryptString(json_encode($payload, JSON_THROW_ON_ERROR));
    }

    /**
     * @return array{url: string, secret: string, type: string, gym_name?: string}|null
     */
    public function payload(): ?array
    {
        $encrypted = (string) ($this->payload_encrypted ?? '');
        if ($encrypted === '') {
            return null;
        }

        try {
            $decoded = json_decode(Crypt::decryptString($encrypted), true, 8, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }
}
