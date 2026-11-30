<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;

class CatalogVariants
{
    public function save(Product $owner, array $data, ?ProductVariant $variant = null): ProductVariant
    {
        return DB::transaction(function () use ($owner, $data, $variant): ProductVariant {
            // Existing variant edits follow checkout's variant-before-product lock order.
            // Every admin add/edit/reactivation also serializes on the shared product row.
            $record = $variant
                ? ProductVariant::query()->where('product_id', $owner->getKey())->lockForUpdate()->findOrFail($variant->getKey())
                : null;
            $owner = Product::query()->lockForUpdate()->findOrFail($owner->getKey());
            $record ??= $owner->variants()->make();
            // Ready-to-wear inventory belongs to the separate audited adjustment action.
            $record->fill(Arr::only($data, ['sku', 'size', 'color', 'color_hex', 'price_override', 'is_active']));
            $record->save();

            return $record;
        }, 3);
    }
}
