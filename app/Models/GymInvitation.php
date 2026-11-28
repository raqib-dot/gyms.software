<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * An invitation a software admin sent to a gym to sign up.
 *
 * Only the token's hash is stored. Opening the link puts the invitation's id
 * in the session, which lets that one address through /register while
 * public signups are closed.
 */
class GymInvitation extends Model
{
    public const SESSION_KEY = 'gym_invitation_id';

    public const LIFETIME_DAYS = 14;

    protected $fillable = [
        'uuid',
        'email',
        'contact_name',
        'gym_name',
        'token_hash',
        'reach_email_template_id',
        'invited_by_user_id',
        'sent_at',
        'expires_at',
        'accepted_at',
        'accepted_gym_id',
    ];

    protected function casts(): array
    {
        return [
            'sent_at' => 'datetime',
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $invitation): void {
            if (empty($invitation->uuid)) {
                $invitation->uuid = (string) Str::uuid();
            }
        });
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', $token);
    }

    public static function findUsableByToken(string $token): ?self
    {
        $token = trim($token);
        if ($token === '') {
            return null;
        }

        $invitation = self::query()->where('token_hash', self::hashToken($token))->first();

        return $invitation?->isUsable() ? $invitation : null;
    }

    /**
     * The invitation whose link was opened in this session, while it can
     * still be used.
     */
    public static function usableFromSession(Request $request): ?self
    {
        if (! $request->hasSession()) {
            return null;
        }

        $id = $request->session()->get(self::SESSION_KEY);
        if (! is_numeric($id)) {
            return null;
        }

        $invitation = self::query()->find((int) $id);

        return $invitation?->isUsable() ? $invitation : null;
    }

    public function isUsable(): bool
    {
        return $this->accepted_at === null
            && $this->expires_at !== null
            && $this->expires_at->isFuture();
    }

    public function matchesEmail(?string $email): bool
    {
        return strtolower(trim((string) $email)) === strtolower(trim((string) $this->email));
    }

    public function template(): BelongsTo
    {
        return $this->belongsTo(ReachEmailTemplate::class, 'reach_email_template_id')->withoutGlobalScope('gym');
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }
}
