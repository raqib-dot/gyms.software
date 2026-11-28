<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Permission for one staff member on one till.
 *
 * No row means that person cannot open that till. Owners, managers and
 * software admins do not need a row — see PosRegisterUser::allows().
 */
class PosRegisterUser extends Model
{
    use BelongsToGym, HasFactory;

    /** Roles that are allowed on every till in their own gym. */
    public const BYPASS_ROLES = [
        User::ROLE_SOFTWARE_ADMIN,
        User::ROLE_GYM_OWNER,
        User::ROLE_GYM_MANAGER,
    ];

    /** Roles that reach the till but only work the tills they are added to. */
    public const ASSIGNABLE_ROLES = [
        User::ROLE_GYM_FRONT_DESK,
    ];

    protected $table = 'pos_register_users';

    protected $fillable = [
        'gym_id',
        'pos_register_id',
        'user_id',
        'can_discount',
        'can_refund',
    ];

    protected function casts(): array
    {
        return [
            'can_discount' => 'boolean',
            'can_refund' => 'boolean',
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

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Whether this role skips the pivot entirely.
     */
    public static function roleBypassesPivot(?string $role): bool
    {
        return in_array((string) $role, self::BYPASS_ROLES, true);
    }
}
