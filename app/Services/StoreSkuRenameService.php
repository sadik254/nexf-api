<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductVariation;
use Illuminate\Database\QueryException;
use Illuminate\Validation\ValidationException;

class StoreSkuRenameService
{
    /** Caller must hold the store row lock and run inside a transaction. */
    public function rename(?int $sellerId, ?string $oldPrefix, string $newPrefix): void
    {
        $oldPrefix = strtoupper(trim((string) $oldPrefix));
        $newPrefix = strtoupper(trim($newPrefix));
        if ($oldPrefix === '' || $oldPrefix === $newPrefix) return;

        $products = Product::query()->when($sellerId !== null, fn ($q) => $q->where('seller_id', $sellerId), fn ($q) => $q->whereNull('seller_id')->where('owner_unassigned', false))
            ->lockForUpdate()->get(['id', 'sku']);
        $variations = ProductVariation::query()->whereIn('product_id', $products->pluck('id'))->lockForUpdate()->get(['id', 'product_id', 'sku']);
        $changes = [];
        foreach ($products as $product) {
            if ($this->matches($product->sku, $oldPrefix)) $changes[] = ['model' => $product, 'product_id' => $product->id, 'sku' => $newPrefix.substr($product->sku, strlen($oldPrefix))];
        }
        foreach ($variations as $variation) {
            if ($this->matches($variation->sku, $oldPrefix)) $changes[] = ['model' => $variation, 'product_id' => $variation->product_id, 'sku' => $newPrefix.substr($variation->sku, strlen($oldPrefix))];
        }

        foreach ($changes as $change) {
            $model = $change['model'];
            $candidate = $change['sku'];
            $productConflict = Product::query()->whereRaw('LOWER(sku) = ?', [mb_strtolower($candidate)])
                ->when($model instanceof Product, fn ($q) => $q->whereKeyNot($model->id), fn ($q) => $q->whereKeyNot($change['product_id']))->exists();
            $variationConflict = ProductVariation::query()->whereRaw('LOWER(sku) = ?', [mb_strtolower($candidate)])
                ->when($model instanceof ProductVariation, fn ($q) => $q->whereKeyNot($model->id), fn ($q) => $q->where('product_id', '!=', $change['product_id']))->exists();
            if ($productConflict || $variationConflict) $this->conflict($candidate);
        }
        $seen = [];
        foreach ($changes as $change) {
            $key = mb_strtolower($change['sku']);
            $type = $change['model'] instanceof Product ? 'product' : 'variation';
            foreach ($seen[$key] ?? [] as $previous) {
                if ($previous['type'] === $type || $previous['product_id'] !== $change['product_id']) $this->conflict($change['sku']);
            }
            $seen[$key][] = ['type' => $type, 'product_id' => $change['product_id']];
        }
        foreach ($changes as $change) {
            try {
                $change['model']->sku = $change['sku'];
                $change['model']->save();
            } catch (QueryException $exception) {
                if (in_array((string) $exception->getCode(), ['23000', '23505'], true)) $this->conflict($change['sku']);
                throw $exception;
            }
        }
    }

    private function matches(?string $sku, string $prefix): bool
    {
        return $sku !== null && strncasecmp($sku, $prefix.'-', strlen($prefix) + 1) === 0;
    }

    private function conflict(string $sku): never
    {
        throw ValidationException::withMessages(['sku_prefix' => ["{$sku} is already used by another product. Change that SKU first."]]);
    }
}
