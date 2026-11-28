<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ShopProduct extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'uuid',
        'shop_category_id',
        'name',
        'slug',
        'description',
        'description_html',
        'description_editor_state_json',
        'short_description',
        'price',
        'currency',
        'sku',
        'image_path',
        'is_active',
        'is_featured',
        'display_order',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'description_editor_state_json' => 'array',
            'is_active' => 'boolean',
            'is_featured' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $model): void {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
            if (empty($model->slug)) {
                $model->slug = Str::slug($model->name).'-'.Str::random(5);
            }
        });
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ShopCategory::class, 'shop_category_id');
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(ShopOrderItem::class);
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    public function scopeOrdered($query)
    {
        return $query->orderBy('display_order')->orderBy('name');
    }

    public function formattedPrice(): string
    {
        $symbol = match(strtoupper($this->currency ?? 'GBP')) {
            'USD' => '$',
            'EUR' => '€',
            'AUD' => 'A$',
            'CAD' => 'C$',
            default => '£',
        };

        return $symbol.number_format((float) $this->price, 2);
    }
}
