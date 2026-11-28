<?php

namespace App\Models;

use App\Models\Concerns\ResolvesTenantStorageConnection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class GymSmsAlphaSenderRegistration extends Model
{
    use HasFactory, ResolvesTenantStorageConnection;

    protected $fillable = [
        'gym_sms_addon_id',
        'country_iso',
        'sender_id',
        'status',
        'twilio_destination_alpha_sender_sid',
        'admin_notes',
        'submitted_at',
        'reviewed_at',
        'approved_at',
    ];

    protected function casts(): array
    {
        return [
            'submitted_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'approved_at' => 'datetime',
        ];
    }

    public function addon(): BelongsTo
    {
        return $this->belongsTo(GymSmsAddon::class, 'gym_sms_addon_id');
    }
}
