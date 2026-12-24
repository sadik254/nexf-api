<?php

namespace App\Services;

use App\Models\ProductLot;
use App\Models\ProductVariation;
use Illuminate\Support\Facades\DB;

class InventoryStockAlertStateService
{
    public function subjectKey(?int $productId, ?int $variationId): string
    {
        return $variationId !== null ? "variation:{$variationId}" : "product:{$productId}";
    }

    /** Called for stock increases, including new lots and order returns. */
    public function resetIfRestocked(ProductLot $lot): void
    {
        $variationId = $lot->variation_id ? (int) $lot->variation_id : null;
        $productId = $variationId ? ProductVariation::whereKey($variationId)->value('product_id') : $lot->product_id;
        if (! $productId) {
            return;
        }

        $query = ProductLot::query();
        $variationId ? $query->where('variation_id', $variationId) : $query->where('product_id', $productId)->whereNull('variation_id');
        if ((int) $query->sum('quantity_remaining') <= 5) {
            return;
        }

        DB::table('inventory_stock_alert_states')
            ->where('subject_key', $this->subjectKey((int) $productId, $variationId))
            ->update(['low_sent' => false, 'out_sent' => false, 'updated_at' => now()]);
    }

    /** Claim one alert while the caller's inventory transaction is open. */
    public function claim(int $productId, ?int $variationId, int $available): bool
    {
        $key = $this->subjectKey($productId, $variationId);
        DB::table('inventory_stock_alert_states')->insertOrIgnore([
            'subject_key' => $key, 'product_id' => $productId, 'variation_id' => $variationId,
            'low_sent' => false, 'out_sent' => false, 'created_at' => now(), 'updated_at' => now(),
        ]);
        $column = $available === 0 ? 'out_sent' : 'low_sent';

        return DB::table('inventory_stock_alert_states')->where('subject_key', $key)->where($column, false)
            ->update([$column => true, 'updated_at' => now()]) === 1;
    }
}
