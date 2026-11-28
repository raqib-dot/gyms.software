<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class Product extends Model
{
    use HasFactory, SoftDeletes, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'product_category_id',
        'uuid',
        'name',
        'slug',
        'description',
        'sku',
        'barcode',
        'price',
        'cost_price',
        'currency',
        'tax_rate',
        'price_includes_tax',
        'eligible_for_member_discount',
        'member_discount_percentage',
        'member_price',
        'track_inventory',
        'stock_quantity',
        'low_stock_threshold',
        'allow_backorder',
        'product_type',
        'image_path',
        'thumbnail_path',
        'display_order',
        'is_featured',
        'show_on_pos',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'price' => 'decimal:2',
            'cost_price' => 'decimal:2',
            'tax_rate' => 'decimal:2',
            'member_discount_percentage' => 'decimal:2',
            'member_price' => 'decimal:2',
            'price_includes_tax' => 'boolean',
            'eligible_for_member_discount' => 'boolean',
            'track_inventory' => 'boolean',
            'allow_backorder' => 'boolean',
            'is_featured' => 'boolean',
            'show_on_pos' => 'boolean',
            'is_active' => 'boolean',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($product) {
            if (empty($product->uuid)) {
                $product->uuid = (string) Str::uuid();
            }
            if (empty($product->slug)) {
                $product->slug = Str::slug($product->name);
            }
        });
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'product_category_id');
    }

    public function transactionItems(): HasMany
    {
        return $this->hasMany(TransactionItem::class);
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    public function scopeForPos($query)
    {
        return $query->where('show_on_pos', true)->where('is_active', true);
    }

    public function scopeFeatured($query)
    {
        return $query->where('is_featured', true);
    }

    public function scopeInStock($query)
    {
        return $query->where(function ($q) {
            $q->where('track_inventory', false)
              ->orWhere('stock_quantity', '>', 0)
              ->orWhere('allow_backorder', true);
        });
    }

    public function scopeLowStock($query)
    {
        return $query->where('track_inventory', true)
                     ->whereColumn('stock_quantity', '<=', 'low_stock_threshold');
    }

    // Accessors
    public function getImageUrlAttribute(): ?string
    {
        return $this->image_path ? asset('storage/' . $this->image_path) : null;
    }

    public function getThumbnailUrlAttribute(): ?string
    {
        return $this->thumbnail_path ? asset('storage/' . $this->thumbnail_path) : null;
    }

    public function getFormattedPriceAttribute(): string
    {
        return '£' . number_format($this->price, 2);
    }

    public function getFormattedMemberPriceAttribute(): string
    {
        $memberPrice = $this->getMemberPrice();
        return '£' . number_format($memberPrice, 2);
    }

    public function getPriceExcludingTaxAttribute(): float
    {
        if ($this->price_includes_tax) {
            return $this->price / (1 + ($this->tax_rate / 100));
        }
        return $this->price;
    }

    public function getTaxAmountAttribute(): float
    {
        return $this->price_excluding_tax * ($this->tax_rate / 100);
    }

    // Methods
    public function getMemberPrice(): float
    {
        if ($this->member_price !== null) {
            return $this->member_price;
        }

        if ($this->eligible_for_member_discount && $this->member_discount_percentage > 0) {
            return $this->price * (1 - ($this->member_discount_percentage / 100));
        }

        return $this->price;
    }

    public function getPriceForUser(?User $user): float
    {
        if ($user && $user->hasActiveMembership() && $this->eligible_for_member_discount) {
            $membership = $user->getCurrentMembership();
            $planDiscount = $membership->membershipPlan->epos_discount_percentage ?? 0;
            
            // Use product member price if set, otherwise calculate
            if ($this->member_price !== null) {
                return $this->member_price;
            }
            
            // Use product discount or plan discount, whichever is greater
            $discount = max($this->member_discount_percentage ?? 0, $planDiscount);
            if ($discount > 0) {
                return $this->price * (1 - ($discount / 100));
            }
        }

        return $this->price;
    }

    public function isInStock(): bool
    {
        if (!$this->track_inventory) {
            return true;
        }

        return $this->stock_quantity > 0 || $this->allow_backorder;
    }

    public function hasStock(int $quantity = 1): bool
    {
        if ($quantity < 1) {
            return true;
        }

        if (!$this->track_inventory) {
            return true;
        }

        return $this->stock_quantity >= $quantity || $this->allow_backorder;
    }

    public function isLowStock(): bool
    {
        if (!$this->track_inventory) {
            return false;
        }

        return $this->stock_quantity <= $this->low_stock_threshold;
    }

    public function decrementStock(int $quantity = 1): void
    {
        if ($this->track_inventory) {
            $this->decrement('stock_quantity', $quantity);
        }
    }

    public function incrementStock(int $quantity = 1): void
    {
        if ($this->track_inventory) {
            $this->increment('stock_quantity', $quantity);
        }
    }

    public function getProfit(): ?float
    {
        if ($this->cost_price === null) {
            return null;
        }

        return $this->price_excluding_tax - $this->cost_price;
    }

    public function getProfitMargin(): ?float
    {
        $profit = $this->getProfit();
        if ($profit === null || $this->price_excluding_tax == 0) {
            return null;
        }

        return ($profit / $this->price_excluding_tax) * 100;
    }
}