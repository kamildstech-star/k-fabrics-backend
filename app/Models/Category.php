<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Validation\ValidationException;

class Category extends Model
{
    use HasFactory;

    protected $attributes = ['is_active' => true];

    protected static function booted(): void
    {
        static::deleting(fn () => throw ValidationException::withMessages(['is_active' => 'Deactivate catalog categories instead of deleting them.']));

        static::saving(function (self $category): void {
            if ($category->isDirty('parent_id') && $category->id
                && in_array((int) $category->parent_id, $category->treeIds(), true)) {
                throw ValidationException::withMessages(['data.parent_id' => 'A category cannot be its own parent or sit under one of its descendants.']);
            }

            if ($category->exists && ($category->isDirty('is_active') || $category->isDirty('parent_id'))
                && ! $category->hasActivePath()
                && Product::query()->whereIn('category_id', $category->treeIds())->where('status', 'active')->exists()) {
                throw ValidationException::withMessages(['data.is_active' => 'Archive all live products in this category and its descendants before hiding it.']);
            }
        });
    }

    /** @return list<int> */
    private function treeIds(): array
    {
        $found = $pending = [(int) $this->getKey()];
        while ($pending !== []) {
            $children = self::query()->whereIn('parent_id', $pending)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $pending = array_values(array_diff($children, $found));
            $found = [...$found, ...$pending];
        }

        return $found;
    }

    public function hasActivePath(): bool
    {
        $path = [];
        $category = $this;
        while ($category) {
            if (! $category->is_active || isset($path[$category->getKey()])) {
                return false;
            }
            $path[$category->getKey()] = true;
            if ($category->parent_id === null) {
                return true;
            }
            $category = self::query()->find($category->parent_id);
        }

        return false;
    }

    protected $fillable = [
        'name',
        'slug',
        'parent_id',
        'image_url',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function parent(): BelongsTo
    {
        return $this->belongsTo(Category::class, 'parent_id');
    }

    public function children(): HasMany
    {
        return $this->hasMany(Category::class, 'parent_id');
    }

    public function products(): HasMany
    {
        return $this->hasMany(Product::class);
    }
}
