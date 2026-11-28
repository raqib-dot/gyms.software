<?php

namespace App\Models;

use App\Models\Concerns\ResolvesTenantStorageConnection;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Log;

class GymSmsAddon extends Model
{
    use HasFactory, BelongsToGym, ResolvesTenantStorageConnection {
        BelongsToGym::getConnectionName as private getBelongsToGymConnectionName;
        ResolvesTenantStorageConnection::getConnectionName as private getResolvedStorageConnectionName;
    }

    protected $fillable = [
        'gym_id',
        'status',
        'provisioning_status',
        'twilio_phone_number',
        'twilio_phone_number_sid',
        'twilio_messaging_service_sid',
        'alpha_sender_id',
        'alpha_sender_status',
        'twilio_alpha_sender_sid',
        'alpha_sender_last_synced_at',
        'alpha_sender_last_error',
        'number_country_iso',
        'number_type',
        'stripe_subscription_item_id',
        'monthly_charge_amount_pence',
        'credit_balance_pence',
    ];

    protected static function useTenantDatasetScope(): bool
    {
        return false;
    }

    public function getConnectionName()
    {
        $connection = $this->getBelongsToGymConnectionName();
        if (is_string($connection) && trim($connection) !== '') {
            return $connection;
        }

        return $this->getResolvedStorageConnectionName();
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function creditLedger(): HasMany
    {
        return $this->hasMany(SmsCreditLedger::class);
    }

    public function messages(): HasMany
    {
        return $this->hasMany(SmsMessage::class);
    }

    public function alphaSenderRegistrations(): HasMany
    {
        return $this->hasMany(GymSmsAlphaSenderRegistration::class);
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    /**
     * A bought number that was switched off because the subscription its
     * monthly charge was on has gone. The gym still has the number.
     */
    public function isNumberSwitchedOff(): bool
    {
        return $this->status === 'suspended'
            && $this->provisioning_status === 'complete'
            && $this->hasNumber();
    }

    /**
     * The monthly charge for a gym's number is an item on its platform
     * subscription. When the gym leaves that subscription the item goes with
     * it, and a new subscription starts with the package price only. So the
     * number is switched off here, and the owner turns it back on from the
     * SMS page, which adds the charge to the plan the gym is on then.
     */
    public static function switchOffNumberBilledOnOldSubscription(Gym $gym): void
    {
        // Without the tenant scope: the gym being saved is not always the gym
        // the request is signed in to.
        $addon = static::query()->withoutGlobalScope('gym')->where('gym_id', $gym->id)->first();
        if (!$addon instanceof self
            || $addon->provisioning_status !== 'complete'
            || trim((string) $addon->stripe_subscription_item_id) === '') {
            return;
        }

        $itemId = (string) $addon->stripe_subscription_item_id;
        $addon->forceFill([
            'status' => 'suspended',
            'stripe_subscription_item_id' => null,
        ])->save();

        Log::info('SMS number switched off because the gym left the subscription it was billed on', [
            'gym_id' => $gym->id,
            'stripe_subscription_item_id' => $itemId,
            'twilio_phone_number' => $addon->twilio_phone_number,
        ]);
    }

    public function isPendingProvision(): bool
    {
        return $this->provisioning_status === 'stripe_paid_twilio_pending';
    }

    public function hasNumber(): bool
    {
        return trim((string) $this->twilio_phone_number) !== '';
    }

    public function hasMessagingService(): bool
    {
        return trim((string) $this->twilio_messaging_service_sid) !== '';
    }

    public function canSend(): bool
    {
        return $this->isActive()
            && ($this->hasNumber() || $this->hasMessagingService())
            && (int) $this->credit_balance_pence > 0;
    }

    public function creditBalance(): string
    {
        return sprintf('GBP %.2f', ((int) $this->credit_balance_pence) / 100);
    }
}
