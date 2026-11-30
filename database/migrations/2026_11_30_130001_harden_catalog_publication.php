<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const RESTRICTED_KEYS = [
        ['categories', 'parent_id', 'categories', 'set null'],
        ['products', 'category_id', 'categories', 'cascade'],
        ['product_variants', 'product_id', 'products', 'cascade'],
        ['order_items', 'product_id', 'products', 'set null'],
        ['order_items', 'variant_id', 'product_variants', 'set null'],
        ['product_reviews', 'product_id', 'products', 'cascade'],
        ['wishlists', 'product_id', 'products', 'cascade'],
        ['stock_alerts', 'product_variant_id', 'product_variants', 'cascade'],
    ];

    public function up(): void
    {
        Schema::table('products', fn (Blueprint $table) => $table
            ->enum('status', ['draft', 'active', 'archived'])->default('draft')->change());

        foreach (self::RESTRICTED_KEYS as [$tableName, $column, $references]) {
            $this->changeForeignKey($tableName, $column, $references, 'restrict');
        }
    }

    public function down(): void
    {
        foreach (self::RESTRICTED_KEYS as [$tableName, $column, $references, $originalDelete]) {
            $this->changeForeignKey($tableName, $column, $references, $originalDelete);
        }

        Schema::table('products', fn (Blueprint $table) => $table
            ->enum('status', ['draft', 'active', 'archived'])->default('active')->change());
    }

    private function changeForeignKey(string $tableName, string $column, string $references, string $onDelete): void
    {
        Schema::table($tableName, function (Blueprint $table) use ($column, $references, $onDelete) {
            $table->dropForeign([$column]);
            $table->foreign($column)->references('id')->on($references)->onDelete($onDelete);
        });
    }
};
