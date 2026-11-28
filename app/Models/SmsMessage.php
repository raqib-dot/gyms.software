<?php

namespace App\Models;

use App\Models\Concerns\ResolvesTenantStorageConnection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsMessage extends Model
{
    use HasFactory, ResolvesTenantStorageConnection;

    protected $fillable = [
        'gym_sms_addon_id',
        'member_user_id',
        'direction',
        'body',
        'from_number',
        'to_number',
        'twilio_message_sid',
        'twilio_status',
        'country_iso',
        'rate_pence_per_segment',
        'segments',
        'amount_deducted_pence',
    ];

    public function addon(): BelongsTo
    {
        return $this->belongsTo(GymSmsAddon::class, 'gym_sms_addon_id');
    }

    public function member(): BelongsTo
    {
        return $this->belongsTo(User::class, 'member_user_id');
    }
}
