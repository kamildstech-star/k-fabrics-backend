<?php

namespace App\Console\Commands;

use App\Models\ProductVariant;
use Illuminate\Console\Command;

class CheckCatalogVariants extends Command
{
    protected $signature = 'kf:catalog-check';

    protected $description = 'List legacy active variants that share a product, size and color without modifying stock or history';

    public function handle(): int
    {
        $normalize = "LOWER(TRIM(COALESCE(color, '')))";
        $duplicates = ProductVariant::query()->where('is_active', true)->select('product_id', 'size')
            ->selectRaw("{$normalize} as option_color")
            ->groupBy('product_id', 'size')->groupByRaw($normalize)->havingRaw('COUNT(*) > 1')
            ->orderBy('product_id')->get();
        if ($duplicates->isEmpty()) {
            $this->info('No duplicate active size/color variants.');

            return self::SUCCESS;
        }

        $rows = $duplicates->map(function (ProductVariant $option) use ($normalize): array {
            $skus = ProductVariant::query()->where('product_id', $option->product_id)->where('size', $option->size)
                ->where('is_active', true)->whereRaw("{$normalize} = ?", [$option->option_color])
                ->orderBy('id')->pluck('sku')->implode(', ');

            return [$option->product_id, $option->size, $option->option_color ?: '(no color)', $skus];
        });
        $this->table(['Product ID', 'Size', 'Color', 'Active SKUs'], $rows);
        $this->warn('Review these options and deactivate extra variants deliberately. No stock or history was changed.');

        return self::SUCCESS;
    }
}
