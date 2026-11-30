<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Validation\ValidationException;

class ProductImage extends Model
{
    use HasFactory;

    protected static function booted(): void
    {
        static::saving(function (self $image): void {
            if ($image->exists && $image->isDirty('product_id')) {
                throw ValidationException::withMessages(['image_url' => 'Upload or add the photo separately for the other product.']);
            }

            if ($image->product()->value('status') !== 'active') {
                return;
            }

            if ($image->exists && (bool) $image->getOriginal('is_primary')) {
                if (! $image->is_primary) {
                    throw ValidationException::withMessages(['is_primary' => 'Make another photo primary before demoting this one.']);
                }
                if ($image->isDirty('image_url') && self::isWebUrl($image->getOriginal('image_url'))) {
                    throw ValidationException::withMessages(['image_url' => 'Add the replacement as another photo, then make it primary.']);
                }
                if (trim((string) $image->getOriginal('alt_text')) !== '' && ! $image->hasAltText()) {
                    throw ValidationException::withMessages(['alt_text' => 'The live primary photo must keep descriptive alt text.']);
                }
            }

            if ($image->is_primary && (! $image->exists || $image->isDirty('is_primary'))) {
                if (! self::isWebUrl($image->image_url) || ! $image->hasAltText()) {
                    throw ValidationException::withMessages(['alt_text' => 'A live primary photo needs a web URL and descriptive alt text.']);
                }
                $alreadyPrimary = self::query()->where('product_id', $image->product_id)->where('is_primary', true)
                    ->when($image->exists, fn ($photos) => $photos->whereKeyNot($image->getKey()))->exists();
                if ($alreadyPrimary) {
                    throw ValidationException::withMessages(['is_primary' => 'Use Make primary to replace the current live cover.']);
                }
            }
        });

        static::deleting(function (self $image): void {
            if ($image->product()->value('status') !== 'active') {
                return;
            }
            if ($image->is_primary) {
                throw ValidationException::withMessages(['image_url' => 'Make another photo primary before removing the live cover.']);
            }

            // Legacy active listings may use their first photo as the cover.
            if (self::isWebUrl($image->image_url)) {
                $otherUrls = self::query()->where('product_id', $image->product_id)
                    ->whereKeyNot($image->getKey())->pluck('image_url');
                if (! $otherUrls->contains(fn ($url): bool => self::isWebUrl($url))) {
                    throw ValidationException::withMessages(['image_url' => 'Add a new working photo before removing the final gallery photo from the live product.']);
                }
            }
        });
    }

    public static function isWebUrl(?string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) !== false
            && in_array(strtolower((string) parse_url((string) $url, PHP_URL_SCHEME)), ['http', 'https'], true);
    }

    public function hasAltText(): bool
    {
        return trim((string) $this->alt_text) !== '';
    }

    protected $fillable = [
        'product_id',
        'image_url',
        'alt_text',
        'is_primary',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'is_primary' => 'boolean',
            'sort_order' => 'integer',
        ];
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }
}
