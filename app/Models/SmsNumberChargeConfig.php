<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SmsNumberChargeConfig extends Model
{
    use HasFactory;

    protected $fillable = [
        'country_iso',
        'number_type',
        'monthly_charge_pence',
        'stripe_price_id',
        'is_visible',
    ];

    protected function casts(): array
    {
        return [
            'is_visible' => 'boolean',
        ];
    }
}
