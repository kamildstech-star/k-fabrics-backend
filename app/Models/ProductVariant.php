<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class ProductVariant extends Model
{
    use HasFactory;

    protected $attributes = ['is_active' => true, 'stock_quantity' => 0];

    protected static function booted(): void
    {
        static::deleting(fn () => throw ValidationException::withMessages(['is_active' => 'Deactivate catalog variants instead of deleting them.']));
        static::saving(function (self $variant): void {
            if ($variant->isDirty('color')) {
                $color = trim((string) $variant->color);
                $variant->color = $color === '' ? null : $color;
            }

            if ($variant->exists && $variant->isDirty(['sku', 'size', 'color', 'product_id'])
                && $variant->orderItems()->exists()) {
                throw ValidationException::withMessages(['sku' => 'This SKU is linked to order history. Deactivate it and create a replacement instead of changing its identity.']);
            }

            if ($variant->is_active && (! $variant->exists || $variant->isDirty(['product_id', 'size', 'color', 'is_active']))) {
                $exists = self::query()->where('product_id', $variant->product_id)
                    ->where('size', $variant->size)->where('is_active', true)
                    ->whereRaw("LOWER(TRIM(COALESCE(color, ''))) = LOWER(?)", [(string) $variant->color])
                    ->when($variant->exists, fn (Builder $query) => $query->whereKeyNot($variant->getKey()))
                    ->exists();
                if ($exists) {
                    throw ValidationException::withMessages(['color' => 'An active variant already has this size and color. Deactivate it first or choose a different option.']);
                }
            }
        });
    }

    protected $fillable = [
        'product_id',
        'sku',
        'size',
        'color',
        'color_hex',
        'price_override',
        'stock_quantity',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'price_override' => 'decimal:2',
            'stock_quantity' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function scopeLowStock(Builder $query): Builder
    {
        return $query->where('is_active', true)
            ->where('size', '!=', 'Custom')
            ->where('stock_quantity', '<=', 3)
            ->whereHas('product', fn (Builder $product) => $product->where('status', 'active'));
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class, 'variant_id');
    }

    public function stockAdjustments(): HasMany
    {
        return $this->hasMany(CatalogStockAdjustment::class);
    }

    public function stockAlerts(): HasMany
    {
        return $this->hasMany(StockAlert::class, 'product_variant_id');
    }
}
