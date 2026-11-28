<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A shift on a till: who opened it, what the drawer started with, what it
 * ended with and how far out the count was.
 */
class PosRegisterSession extends Model
{
    use BelongsToGym, HasFactory;

    protected $fillable = [
        'gym_id',
        'pos_register_id',
        'opened_by_user_id',
        'closed_by_user_id',
        'opened_at',
        'closed_at',
        'opening_float',
        'closing_float',
        'counted_total',
        'expected_total',
        'variance',
        'summary',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'opened_at' => 'datetime',
            'closed_at' => 'datetime',
            'opening_float' => 'decimal:2',
            'closing_float' => 'decimal:2',
            'counted_total' => 'decimal:2',
            'expected_total' => 'decimal:2',
            'variance' => 'decimal:2',
            'summary' => 'array',
        ];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function register(): BelongsTo
    {
        return $this->belongsTo(PosRegister::class, 'pos_register_id');
    }

    public function openedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'opened_by_user_id');
    }

    public function closedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'closed_by_user_id');
    }

    /** @return HasMany<Transaction> */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class, 'pos_register_session_id');
    }

    /** @return HasMany<PosCashMovement> */
    public function cashMovements(): HasMany
    {
        return $this->hasMany(PosCashMovement::class, 'pos_register_session_id');
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereNull('closed_at');
    }

    public function isOpen(): bool
    {
        return $this->closed_at === null;
    }

    /**
     * Append a stamped line to the shift's notes rather than overwriting what
     * is already there — a shift can be noted more than once.
     */
    public function appendNote(string $line, ?User $author = null): void
    {
        $line = trim($line);
        if ($line === '') {
            return;
        }

        $stamp = now()->format('Y-m-d H:i');
        $who = $author?->name ? ' '.$author->name : '';
        $entry = "[{$stamp}{$who}] {$line}";

        $existing = trim((string) ($this->notes ?? ''));
        $this->notes = $existing === '' ? $entry : $existing."\n".$entry;
        $this->save();
    }
}
