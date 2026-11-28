<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Cash in or out of the drawer that was not a sale.
 */
class PosCashMovement extends Model
{
    use BelongsToGym, HasFactory;

    public const TYPE_DROP = 'drop';

    public const TYPE_PICKUP = 'pickup';

    public const TYPE_PAID_IN = 'paid_in';

    public const TYPE_PAID_OUT = 'paid_out';

    public const TYPE_NO_SALE = 'no_sale';

    public const TYPES = [
        self::TYPE_DROP,
        self::TYPE_PICKUP,
        self::TYPE_PAID_IN,
        self::TYPE_PAID_OUT,
        self::TYPE_NO_SALE,
    ];

    /** Types that add to the drawer. */
    public const TYPES_IN = [self::TYPE_PICKUP, self::TYPE_PAID_IN];

    /** Types that take from the drawer. */
    public const TYPES_OUT = [self::TYPE_DROP, self::TYPE_PAID_OUT];

    protected $fillable = [
        'gym_id',
        'pos_register_id',
        'pos_register_session_id',
        'user_id',
        'type',
        'amount',
        'reason',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'occurred_at' => 'datetime',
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

    public function session(): BelongsTo
    {
        return $this->belongsTo(PosRegisterSession::class, 'pos_register_session_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * What this movement does to the expected drawer balance: +1, -1 or 0.
     */
    public function drawerDirection(): int
    {
        if (in_array($this->type, self::TYPES_IN, true)) {
            return 1;
        }

        return in_array($this->type, self::TYPES_OUT, true) ? -1 : 0;
    }
}
