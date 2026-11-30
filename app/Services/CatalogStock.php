<?php

namespace App\Services;

use App\Models\CatalogStockAdjustment;
use App\Models\ProductVariant;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CatalogStock
{
    public function adjust(ProductVariant $variant, int $change, string $reason, ?User $operator): CatalogStockAdjustment
    {
        abort_unless($operator?->exists && $operator->role === 'admin', 403);
        $reason = trim($reason);
        if ($change === 0 || abs($change) > 1_000_000) {
            throw ValidationException::withMessages(['quantity_change' => 'Enter a nonzero whole number between -1,000,000 and 1,000,000.']);
        }
        if (mb_strlen($reason) < 5 || mb_strlen($reason) > 255) {
            throw ValidationException::withMessages(['reason' => 'Enter a reason between 5 and 255 characters.']);
        }

        return DB::transaction(function () use ($variant, $change, $reason, $operator): CatalogStockAdjustment {
            $current = ProductVariant::query()->lockForUpdate()->findOrFail($variant->getKey());
            if ($current->size === 'Custom') {
                throw ValidationException::withMessages(['quantity_change' => 'Custom fitting variants do not use ready-to-wear stock.']);
            }

            $before = (int) $current->stock_quantity;
            $after = $before + $change;
            if ($after < 0 || $after > 2_147_483_647) {
                throw ValidationException::withMessages(['quantity_change' => 'This change would put the current stock outside the permitted range.']);
            }

            $current->stock_quantity = $after;
            $current->save();

            return $current->stockAdjustments()->create([
                'adjusted_by' => $operator->getKey(),
                'staff_name' => $operator->name,
                'quantity_change' => $change,
                'quantity_before' => $before,
                'quantity_after' => $after,
                'reason' => $reason,
            ]);
        }, 3);
    }
}
