<?php

namespace App\Models;

use App\Models\Concerns\ResolvesTenantStorageConnection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SmsCreditLedger extends Model
{
    use HasFactory, ResolvesTenantStorageConnection;

    protected $table = 'sms_credit_ledger';

    protected $fillable = [
        'gym_sms_addon_id',
        'type',
        'amount_pence',
        'balance_after_pence',
        'description',
        'reference',
        'performed_by_user_id',
    ];

    public function addon(): BelongsTo
    {
        return $this->belongsTo(GymSmsAddon::class, 'gym_sms_addon_id');
    }
}
