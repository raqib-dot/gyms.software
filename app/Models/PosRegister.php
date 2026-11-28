<?php

declare(strict_types=1);

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * A till.
 *
 * `code` is what a sale is stamped with: it goes into transactions.terminal_id
 * and payments.terminal_id, so it is the string an owner reads on a report to
 * know which desk took the money.
 */
class PosRegister extends Model
{
    use BelongsToGym, HasFactory;

    public const TAX_DISPLAY_INHERIT = 'inherit';

    public const TAX_DISPLAY_INCLUSIVE = 'inclusive';

    public const TAX_DISPLAY_EXCLUSIVE = 'exclusive';

    /** Every tender the till can be told to offer. */
    public const PAYMENT_METHODS = ['cash', 'card', 'card_present', 'bank_transfer', 'other'];

    protected $fillable = [
        'gym_id',
        'uuid',
        'name',
        'code',
        'is_active',
        'default_float',
        'kiosk_link_id',
        'stripe_terminal_reader_id',
        'settings',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'default_float' => 'decimal:2',
            'settings' => 'array',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $register): void {
            if (empty($register->uuid)) {
                $register->uuid = (string) Str::uuid();
            }
        });
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function kioskLink(): BelongsTo
    {
        return $this->belongsTo(KioskLink::class);
    }

    public function cardReader(): BelongsTo
    {
        return $this->belongsTo(StripeTerminalReader::class, 'stripe_terminal_reader_id');
    }

    /** @return HasMany<PosRegisterUser> */
    public function registerUsers(): HasMany
    {
        return $this->hasMany(PosRegisterUser::class);
    }

    /** @return HasMany<PosRegisterSession> */
    public function sessions(): HasMany
    {
        return $this->hasMany(PosRegisterSession::class);
    }

    /** @return HasMany<PosRegisterActiveSession> */
    public function activeSessions(): HasMany
    {
        return $this->hasMany(PosRegisterActiveSession::class);
    }

    /** @return HasMany<PosCashMovement> */
    public function cashMovements(): HasMany
    {
        return $this->hasMany(PosCashMovement::class);
    }

    /** @return HasMany<Transaction> */
    public function transactions(): HasMany
    {
        return $this->hasMany(Transaction::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /**
     * The shift that is open on this till right now, if any.
     */
    public function openSession(): ?PosRegisterSession
    {
        return $this->sessions()
            ->whereNull('closed_at')
            ->orderByDesc('id')
            ->first();
    }

    public function setting(string $key, mixed $default = null): mixed
    {
        return data_get($this->settings ?? [], $key, $default);
    }

    /**
     * Which tenders this till offers. Null means the owner never chose, so
     * every method is on; an empty array means they switched them all off.
     *
     * @return array<int, string>|null
     */
    public function enabledPaymentMethods(): ?array
    {
        $methods = $this->setting('enabled_payment_methods');

        if (! is_array($methods)) {
            return null;
        }

        return array_values(array_filter(
            array_map(static fn ($method): string => (string) $method, $methods),
            static fn (string $method): bool => in_array($method, self::PAYMENT_METHODS, true)
        ));
    }

    public function cashConfirmRequired(): bool
    {
        return (bool) $this->setting('cash_confirm_required', true);
    }

    /**
     * 'inherit' hands the decision back to the gym's own POS setting.
     */
    public function taxDisplay(): string
    {
        $display = (string) $this->setting('tax_display', self::TAX_DISPLAY_INHERIT);

        return in_array($display, [
            self::TAX_DISPLAY_INHERIT,
            self::TAX_DISPLAY_INCLUSIVE,
            self::TAX_DISPLAY_EXCLUSIVE,
        ], true) ? $display : self::TAX_DISPLAY_INHERIT;
    }

    public function receiptPrinterId(): ?int
    {
        $id = (int) $this->setting('receipt_printer_id', 0);

        return $id > 0 ? $id : null;
    }
}
