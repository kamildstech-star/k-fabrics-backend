<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

class CatalogStockAdjustment extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        $immutable = fn () => throw new LogicException('Stock adjustment history is append-only.');
        static::updating($immutable);
        static::deleting($immutable);
    }

    protected $fillable = [
        'product_variant_id',
        'adjusted_by',
        'staff_name',
        'quantity_change',
        'quantity_before',
        'quantity_after',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'quantity_change' => 'integer',
            'quantity_before' => 'integer',
            'quantity_after' => 'integer',
        ];
    }

    public function variant(): BelongsTo
    {
        return $this->belongsTo(ProductVariant::class, 'product_variant_id');
    }

    public function operator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adjusted_by');
    }
}
