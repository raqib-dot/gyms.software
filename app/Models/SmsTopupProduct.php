<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SmsTopupProduct extends Model
{
    use HasFactory;

    protected $fillable = [
        'name',
        'credit_amount_pence',
        'price_pence',
        'stripe_price_id',
        'is_active',
        'display_order',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }
}
