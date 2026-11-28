<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ShopOrderItem extends Model
{
    protected $fillable = [
        'shop_order_id',
        'shop_product_id',
        'product_uuid',
        'product_name',
        'sku',
        'currency',
        'unit_price',
        'quantity',
        'line_total',
        'product_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'unit_price' => 'decimal:2',
            'quantity' => 'integer',
            'line_total' => 'decimal:2',
            'product_snapshot' => 'array',
        ];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(ShopOrder::class, 'shop_order_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(ShopProduct::class, 'shop_product_id');
    }

    public function formattedLineTotal(): string
    {
        $symbol = match (strtoupper($this->currency ?? 'GBP')) {
            'USD' => '$',
            'EUR' => "\u{20AC}",
            'AUD' => 'A$',
            'CAD' => 'C$',
            default => "\u{00A3}",
        };

        return $symbol.number_format((float) $this->line_total, 2);
    }
}
