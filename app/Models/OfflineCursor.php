<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

/**
 * How far down one mirrored table this hub has pulled.
 *
 * The watermark is a pair, not a timestamp. Rows are ordered by (updated_at,
 * id) and a page can end in the middle of a second — twenty members imported
 * in one go share a timestamp to the second. A cursor holding only the
 * timestamp would either re-pull the whole second forever or skip the rest of
 * it, so the id rides along as the tie-break.
 */
class OfflineCursor extends Model
{
    use HasFactory;

    protected $table = 'offline_cursors';

    protected $fillable = [
        'gym_id',
        'table_name',
        'since_at',
        'since_id',
        'rows_pulled',
        'last_pulled_at',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'since_at' => 'datetime',
            'since_id' => 'integer',
            'rows_pulled' => 'integer',
            'last_pulled_at' => 'datetime',
        ];
    }

    /**
     * The cursor for one table, made if this is the first time we have asked.
     *
     * A fresh cursor has a null watermark, which the cloud reads as "send me
     * everything" — the full mirror a newly activated hub needs.
     */
    public static function forTable(int $gymId, string $table): self
    {
        return static::query()->firstOrCreate(
            ['gym_id' => $gymId, 'table_name' => $table],
            ['since_id' => 0, 'rows_pulled' => 0],
        );
    }

    /** What the hub sends the cloud to say where it got to. */
    public function toRequest(): array
    {
        return [
            'since_at' => $this->since_at?->toDateTimeString(),
            'since_id' => (int) ($this->since_id ?? 0),
        ];
    }

    /**
     * Has this table ever been pulled?
     *
     * A hub with no watermark anywhere has been activated but never filled,
     * which is worth saying plainly on the status page rather than showing a
     * gym an empty member list and letting them guess.
     */
    public function isEmpty(): bool
    {
        return $this->since_at === null && (int) $this->since_id === 0;
    }
}
