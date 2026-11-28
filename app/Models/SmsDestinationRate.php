<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class SmsDestinationRate extends Model
{
    use HasFactory;

    protected $fillable = [
        'iso_code',
        'country_name',
        'rate_pence_per_segment',
        'source_price_gbp',
        'is_active',
        'imported_at',
    ];

    protected function casts(): array
    {
        return [
            'source_price_gbp' => 'decimal:6',
            'is_active' => 'boolean',
            'imported_at' => 'datetime',
        ];
    }
}
