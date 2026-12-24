<?php

namespace App\Services;

use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductLotMovement;
use App\Models\OrderItem;
use App\Models\ProductVariation;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class InventoryService
{
    public function previewProduct(Product $product, int $quantity, bool $allowShortfall = false): array
    {
        return $this->previewLots(productId: $product->id, variationId: null, quantityRequested: $quantity, sellingPrice: $this->sellingPrice($product->default_selling_price), allowShortfall: $allowShortfall);
    }

    public function previewVariation(ProductVariation $variation, int $quantity, bool $allowShortfall = false): array
    {
        return $this->previewLots(productId: null, variationId: $variation->id, quantityRequested: $quantity, sellingPrice: $this->sellingPrice($variation->default_selling_price ?? $variation->product->default_selling_price), allowShortfall: $allowShortfall);
    }
    public function unitSellingPrice(Product $product, ?ProductVariation $variation = null): float
    { return $this->sellingPrice($variation ? ($variation->default_selling_price ?? $product->default_selling_price) : $product->default_selling_price); }

    public function restoreOrderItem(OrderItem $item, $actor, string $reason = 'order_cancellation'): void
    {
        foreach ($item->lot_allocations ?? [] as $allocation) {
            $lotId = (int) ($allocation['lot_id'] ?? 0);
            $quantity = (int) ($allocation['quantity'] ?? 0);

            if ($lotId <= 0 || $quantity <= 0) {
                throw ValidationException::withMessages([
                    'order' => ['Order inventory allocation data is invalid.'],
                ]);
            }

            $lot = ProductLot::query()->lockForUpdate()->find($lotId);
            if (!$lot) {
                throw ValidationException::withMessages([
                    'order' => ['Cannot cancel an order whose inventory lot no longer exists.'],
                ]);
            }

            $lot->increment('quantity_remaining', $quantity);

            ProductLotMovement::create([
                'product_lot_id' => $lot->id,
                'quantity_change' => $quantity,
                'reason' => $reason,
                'actor_type' => $actor ? $actor::class : 'system',
                'actor_id' => $actor?->id ?? 0,
                'meta' => [
                    'order_id' => $item->order_id,
                    'order_item_id' => $item->id,
                    'restored_from_order_sale' => true,
                    'actor_name' => $actor?->name ?? $actor?->seller_name ?? 'System',
                ],
            ]);
            app(RestockAlertService::class)->notify($lot->product_id ?? $lot->variation?->product_id ?? 0, $lot->variation_id);
        }
    }

    public function restoreOrderItemQuantity(OrderItem $item, int $quantity, $actor, string $reason, array $meta = []): void
    {
        if ($quantity < 1 || $quantity > (int) $item->quantity) {
            throw ValidationException::withMessages(['quantity' => ['The restock quantity is outside this order item.']]);
        }
        if ($item->bundle_items) {
            $this->restoreBundleOrderItemQuantity($item, $quantity, $actor, $reason, $meta);
            return;
        }
        $remaining = $quantity;
        foreach ($item->lot_allocations ?? [] as $allocation) {
            if ($remaining <= 0) break;
            $lotId = (int) ($allocation['lot_id'] ?? 0);
            $allocated = (int) ($allocation['quantity'] ?? 0);
            if ($lotId <= 0 || $allocated <= 0) {
                throw ValidationException::withMessages(['order' => ['Order inventory allocation data is invalid.']]);
            }
            $take = min($remaining, $allocated);
            $lot = ProductLot::query()->lockForUpdate()->find($lotId);
            if (!$lot) {
                throw ValidationException::withMessages(['order' => ['Cannot restock an order item whose inventory lot no longer exists.']]);
            }
            $lot->increment('quantity_remaining', $take);
            ProductLotMovement::create([
                'product_lot_id' => $lot->id,
                'quantity_change' => $take,
                'reason' => $reason,
                'actor_type' => $actor ? $actor::class : 'system',
                'actor_id' => $actor?->id ?? 0,
                'meta' => array_merge($meta, [
                    'order_id' => $item->order_id,
                    'order_item_id' => $item->id,
                    'restored_from_order_sale' => true,
                    'actor_name' => $actor?->name ?? $actor?->seller_name ?? 'System',
                ]),
            ]);
            app(RestockAlertService::class)->notify($lot->product_id ?? $lot->variation?->product_id ?? 0, $lot->variation_id);
            $remaining -= $take;
        }
        if ($remaining > 0) {
            throw ValidationException::withMessages(['order' => ['The order item does not contain enough lot allocation data to restock this quantity.']]);
        }
    }

    private function restoreBundleOrderItemQuantity(OrderItem $item, int $quantity, $actor, string $reason, array $meta): void
    {
        $needed = [];
        foreach ($item->bundle_items as $index => $piece) $needed[$index] = (int) ($piece['quantity'] ?? 0) * $quantity;
        foreach ($item->lot_allocations ?? [] as $allocation) {
            $component = $allocation['bundle_component'] ?? null;
            if ($component === null || empty($needed[$component])) continue;
            $take = min((int) $needed[$component], (int) ($allocation['quantity'] ?? 0));
            if ($take <= 0) continue;
            $lot = ProductLot::query()->lockForUpdate()->find((int) ($allocation['lot_id'] ?? 0));
            if (!$lot) throw ValidationException::withMessages(['order' => ['Cannot restock an order whose inventory lot no longer exists.']]);
            $lot->increment('quantity_remaining', $take);
            ProductLotMovement::create([
                'product_lot_id' => $lot->id, 'quantity_change' => $take, 'reason' => $reason,
                'actor_type' => $actor ? $actor::class : 'system', 'actor_id' => $actor?->id ?? 0,
                'meta' => array_merge($meta, ['order_id' => $item->order_id, 'order_item_id' => $item->id, 'restored_from_order_sale' => true, 'actor_name' => $actor?->name ?? $actor?->seller_name ?? 'System']),
            ]);
            app(RestockAlertService::class)->notify($lot->product_id ?? $lot->variation?->product_id ?? 0, $lot->variation_id);
            $needed[$component] -= $take;
        }
        if (collect($needed)->contains(fn ($remaining) => $remaining > 0)) {
            throw ValidationException::withMessages(['order' => ['The order item does not contain enough allocation data to restock this combo.']]);
        }
    }

    public function consumeProduct(Product $product, int $quantity, $actor, string $reason = 'sale', array $meta = []): array
    {
        return $this->consumeLots(
            productId: $product->id,
            variationId: null,
            quantityRequested: $quantity,
            actor: $actor,
            reason: $reason,
            meta: $meta,
            sellingPrice: $this->sellingPrice($product->default_selling_price)
        );
    }

    public function consumeVariation(ProductVariation $variation, int $quantity, $actor, string $reason = 'sale', array $meta = []): array
    {
        return $this->consumeLots(
            productId: null,
            variationId: $variation->id,
            quantityRequested: $quantity,
            actor: $actor,
            reason: $reason,
            meta: $meta,
            sellingPrice: $this->sellingPrice($variation->default_selling_price ?? $variation->product->default_selling_price)
        );
    }

    private function consumeLots(?int $productId, ?int $variationId, int $quantityRequested, $actor, string $reason, array $meta, float $sellingPrice): array
    {
        return DB::transaction(function () use ($productId, $variationId, $quantityRequested, $actor, $reason, $meta, $sellingPrice) {
            $actorType = $actor ? $actor::class : 'unknown';
            $actorId = $actor?->id ?? 0;

            $lots = ProductLot::query()
                ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
                ->when($variationId !== null, fn ($q) => $q->where('variation_id', $variationId))
                ->where('quantity_remaining', '>', 0)
                ->orderByRaw('received_at is null')
                ->orderBy('received_at')
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            $available = (int) $lots->sum('quantity_remaining');
            if ($available < $quantityRequested) {
                throw ValidationException::withMessages([
                    'quantity' => ["Insufficient stock. Requested {$quantityRequested}, available {$available}."],
                ]);
            }

            $remaining = $quantityRequested;
            $allocations = [];
            $stockAlertMovementId = null;
            $totals = [
                'quantity' => 0,
                'cost' => 0.0,
                'revenue' => 0.0,
                'profit' => 0.0,
            ];

            foreach ($lots as $lot) {
                if ($remaining <= 0) {
                    break;
                }

                $take = min($remaining, (int) $lot->quantity_remaining);
                if ($take <= 0) {
                    continue;
                }

                $lot->quantity_remaining = (int) $lot->quantity_remaining - $take;
                $lot->save();

                $movementMeta = array_merge($meta, [
                    'unit_buying_price' => (string) $lot->buying_price,
                    'unit_selling_price' => number_format($sellingPrice, 2, '.', ''),
                    'actor_name' => $actor?->name ?? $actor?->seller_name ?? null,
                ]);

                $movement = ProductLotMovement::create([
                    'product_lot_id' => $lot->id,
                    'quantity_change' => -$take,
                    'reason' => $reason,
                    'actor_type' => $actorType,
                    'actor_id' => $actorId,
                    'meta' => $movementMeta,
                ]);
                $stockAlertMovementId = $movement->id;

                $lineCost = round(((float) $lot->buying_price) * $take, 2);
                $lineRevenue = round($sellingPrice * $take, 2);
                $lineProfit = round($lineRevenue - $lineCost, 2);

                $allocations[] = [
                    'lot_id' => $lot->id,
                    'lot_number' => $lot->lot_number,
                    'quantity' => $take,
                    'unit_buying_price' => (string) $lot->buying_price,
                    'unit_selling_price' => number_format($sellingPrice, 2, '.', ''),
                    'actor_name' => $actor?->name ?? $actor?->seller_name ?? null,
                    'cost' => $lineCost,
                    'revenue' => $lineRevenue,
                    'profit' => $lineProfit,
                    'quantity_remaining_after' => (int) $lot->quantity_remaining,
                ];

                $totals['quantity'] += $take;
                $totals['cost'] = round($totals['cost'] + $lineCost, 2);
                $totals['revenue'] = round($totals['revenue'] + $lineRevenue, 2);
                $totals['profit'] = round($totals['profit'] + $lineProfit, 2);

                $remaining -= $take;
            }

            // Alert against the stock subject as a whole, never one physical
            // lot. A product may have several lots, and a variation has its
            // own stock independently of the product's other variations.
            $availableAfter = $available - $quantityRequested;
            if ($availableAfter <= 5 && $stockAlertMovementId !== null) {
                $this->notifyStockLevel($productId, $variationId, $availableAfter, $stockAlertMovementId);
            }

            return [
                'requested_quantity' => $quantityRequested,
                'allocations' => $allocations,
                'totals' => $totals,
            ];
        });
    }

    private function notifyStockLevel(?int $productId, ?int $variationId, int $available, int $movementId): void
    {
        $variation = $variationId ? ProductVariation::query()->with('product:id,seller_id,name,option_groups')->find($variationId) : null;
        $product = $variation?->product ?? ($productId ? Product::query()->find($productId) : null);
        if (! $product) return;
        if (! app(InventoryStockAlertStateService::class)->claim($product->id, $variationId, $available)) return;

        $name = $product->name;
        $subject = "product:{$product->id}";
        if ($variation) {
            $labels = $this->variationLabels($product, $variation);
            if ($labels !== '') $name .= " ({$labels})";
            $subject = "variation:{$variation->id}";
        }

        // The movement makes each sell-out cycle distinct. Stock cannot reach
        // the same level twice without a restock between sales, so this avoids
        // duplicates for one sale while allowing a later restock and sell-out
        // to create a fresh alert.
        $source = "stock:{$subject}:{$available}:{$movementId}";
        $notifications = app(ConsoleNotificationService::class);
        if ($available === 0) {
            $notifications->outOfStock($product->seller_id, $name, $source);
            return;
        }
        $notifications->lowStock($product->seller_id, $name, $available, $source);
    }

    private function variationLabels(Product $product, ProductVariation $variation): string
    {
        $groups = collect($product->option_groups ?? [])->keyBy(fn (array $group) => (string) ($group['key'] ?? ''));

        return collect($variation->attributes ?? [])->map(function ($value, $key) use ($groups): ?string {
            $group = $groups->get((string) $key);
            $label = collect($group['values'] ?? [])->firstWhere('value', (string) $value)['label'] ?? (string) $value;
            return $label !== '' ? $label : null;
        })->filter()->implode(' / ');
    }

    private function previewLots(?int $productId, ?int $variationId, int $quantityRequested, float $sellingPrice, bool $allowShortfall = false): array
    {
        $lots = ProductLot::query()
            ->when($productId !== null, fn ($q) => $q->where('product_id', $productId))
            ->when($variationId !== null, fn ($q) => $q->where('variation_id', $variationId))
            ->where('quantity_remaining', '>', 0)
            ->orderByRaw('received_at is null')->orderBy('received_at')->orderBy('id')->get();

        $available = (int) $lots->sum('quantity_remaining');
        if ($allowShortfall && $available < $quantityRequested) return ['quantity' => $quantityRequested, 'available_quantity' => $available, 'cost' => 0.0, 'subtotal' => round($sellingPrice * $quantityRequested, 2)];
        if ($available < $quantityRequested) {
            throw ValidationException::withMessages(['quantity' => ["Insufficient stock. Requested {$quantityRequested}, available {$available}."]]);
        }

        $remaining = $quantityRequested;
        $cost = 0.0;
        $revenue = 0.0;
        foreach ($lots as $lot) {
            $take = min($remaining, (int) $lot->quantity_remaining);
            $cost = round($cost + ((float) $lot->buying_price * $take), 2);
            $revenue = round($revenue + ($sellingPrice * $take), 2);
            $remaining -= $take;
            if ($remaining === 0) break;
        }

        return ['quantity' => $quantityRequested, 'available_quantity' => $available, 'cost' => $cost, 'subtotal' => $revenue];
    }

    private function sellingPrice($value): float
    {
        if ($value === null) throw ValidationException::withMessages(['price' => ['Set a selling price on the product or variation before checkout.']]);
        return (float) $value;
    }
}
