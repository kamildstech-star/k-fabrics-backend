<?php

namespace App\Services;

use App\Models\Category;
use App\Models\Product;
use App\Models\ProductVariant;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CatalogPublication
{
    /** @return list<string> */
    public function issues(Product $product): array
    {
        $issues = [];
        $category = $product->category()->first();
        if (! $category || ! $category->hasActivePath()) {
            $issues[] = 'Assign an active category under active parent categories.';
        }

        $description = html_entity_decode(strip_tags((string) $product->description), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (! preg_match('/[\p{L}\p{N}]/u', $description)
            || trim((string) $product->fabric_type) === ''
            || trim((string) $product->name) === ''
            || trim((string) $product->slug) === '') {
            $issues[] = 'Add a name, URL slug, fabric and a readable product description.';
        }

        if ((float) $product->base_price <= 0 || ($product->sale_price !== null
            && ((float) $product->sale_price <= 0 || (float) $product->sale_price >= (float) $product->base_price))) {
            $issues[] = 'Set a positive regular price. If used, the sale price must be positive and lower.';
        }

        $primary = $product->images()->where('is_primary', true)->get();
        $imageUrl = (string) $primary->first()?->image_url;
        $validImage = filter_var($imageUrl, FILTER_VALIDATE_URL)
            && in_array(strtolower((string) parse_url($imageUrl, PHP_URL_SCHEME)), ['http', 'https'], true);
        if ($primary->count() !== 1 || ! $validImage || trim((string) $primary->first()?->alt_text) === '') {
            $issues[] = 'Set exactly one primary image with a valid web URL and descriptive alt text.';
        }

        $activeVariants = $product->variants()->where('is_active', true)->get();
        $duplicate = $product->variants()->where('is_active', true)->select('size')->groupBy('size')
            ->groupByRaw("LOWER(TRIM(COALESCE(color, '')))")->havingRaw('COUNT(*) > 1')->first();
        if ($duplicate) {
            $issues[] = 'Resolve duplicate active size/color options by deactivating the extra SKU.';
        }
        if ($activeVariants->contains(fn (ProductVariant $variant) => trim((string) $variant->sku) === ''
            || ($variant->price_override !== null && (float) $variant->price_override <= 0))) {
            $issues[] = 'Give every active variant a SKU and a positive price override if used.';
        }
        if (! $activeVariants->contains(fn (ProductVariant $variant) => $variant->size === 'Custom' || $variant->stock_quantity > 0)) {
            $issues[] = 'Add an active custom-fit option or a ready-to-wear variant with stock.';
        }

        return $issues;
    }

    public function publish(Product $product): Product
    {
        return DB::transaction(function () use ($product): Product {
            $categoryId = Product::query()->whereKey($product->getKey())->value('category_id');
            if ($categoryId) {
                Category::query()->whereKey($categoryId)->lockForUpdate()->first();
            }
            $current = Product::query()->lockForUpdate()->findOrFail($product->getKey());

            $issues = $this->issues($current);
            if ($issues !== []) {
                throw ValidationException::withMessages(['readiness' => $issues]);
            }
            $current->forceFill(['status' => 'active'])->save();

            return $current;
        }, 3);
    }

    public function archive(Product $product): Product
    {
        return DB::transaction(function () use ($product): Product {
            $current = Product::query()->lockForUpdate()->findOrFail($product->getKey());
            $current->forceFill(['status' => 'archived', 'is_featured' => false])->save();

            return $current;
        }, 3);
    }
}
