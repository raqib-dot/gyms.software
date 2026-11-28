<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class WebAuthnCredential extends Model
{
    use HasFactory;

    protected $table = 'webauthn_credentials';

    protected $fillable = [
        'user_id',
        'credential_id',
        'public_key',
        'counter',
        'transports',
        'attestation_object',
        'authenticator_type',
        'last_used_at',
    ];

    protected $casts = [
        'transports' => 'array',
        'counter' => 'integer',
        'last_used_at' => 'datetime',
    ];

    /**
     * Get the user that owns this credential.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Update the signature counter after successful authentication.
     */
    public function incrementCounter(int $newCounter): void
    {
        if ($newCounter > $this->counter) {
            $this->update([
                'counter' => $newCounter,
                'last_used_at' => now(),
            ]);
        }
    }

    /**
     * Mark this credential as recently used.
     */
    public function markAsUsed(): void
    {
        $this->update(['last_used_at' => now()]);
    }
}
