<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductImage;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CatalogImages
{
    public function save(Product $product, array $data, ?ProductImage $image = null): ProductImage
    {
        return DB::transaction(function () use ($product, $data, $image): ProductImage {
            $owner = Product::query()->lockForUpdate()->findOrFail($product->getKey());
            $record = $image ? $this->lockedImage($owner, $image) : $owner->images()->make(['is_primary' => false]);

            // A photo edit never changes primary ownership, even if a caller sends the field.
            $record->fill(Arr::only($data, ['image_url', 'alt_text', 'sort_order']));
            if (! ProductImage::isWebUrl($record->image_url)) {
                throw ValidationException::withMessages(['image_url' => 'Enter an HTTP or HTTPS image URL.']);
            }
            $record->save();

            return $record;
        }, 3);
    }

    public function makePrimary(Product $product, ProductImage $image): ProductImage
    {
        return DB::transaction(function () use ($product, $image): ProductImage {
            $owner = Product::query()->lockForUpdate()->findOrFail($product->getKey());
            $record = $this->lockedImage($owner, $image);
            if (! ProductImage::isWebUrl($record->image_url)) {
                throw ValidationException::withMessages(['image_url' => 'Update the image with a valid web URL before making it primary.']);
            }
            if ($owner->status === 'active' && ! $record->hasAltText()) {
                throw ValidationException::withMessages(['alt_text' => 'Add descriptive alt text before making this the live cover.']);
            }

            // Former covers remain in the gallery. Readers never see the flag swap halfway through.
            ProductImage::query()->where('product_id', $owner->getKey())
                ->where('is_primary', true)->whereKeyNot($record->getKey())->update(['is_primary' => false]);
            $record->forceFill(['is_primary' => true])->save();

            return $record;
        }, 3);
    }

    public function remove(Product $product, ProductImage $image): void
    {
        DB::transaction(function () use ($product, $image): void {
            $owner = Product::query()->lockForUpdate()->findOrFail($product->getKey());
            $this->lockedImage($owner, $image)->delete();
        }, 3);
    }

    private function lockedImage(Product $owner, ProductImage $image): ProductImage
    {
        return ProductImage::query()->where('product_id', $owner->getKey())
            ->lockForUpdate()->findOrFail($image->getKey());
    }
}
