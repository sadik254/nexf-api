<?php

namespace App\Services;

use App\Models\Order;
use Illuminate\Support\Collection;

/** Attaches report values without changing the historical order snapshots. */
class OrderSalePresentationService
{
    /** @param Collection<int, Order> $orders */
    public function attach(Collection $orders): void
    {
        if ($orders->isEmpty()) return;

        // Resolve against all parcel lines, even for a seller-scoped view. Only
        // the already-authorized lines receive the computed values below.
        $full = Order::query()->whereIn('id', $orders->pluck('id')->all())
            ->whereHas('storeGroups', fn ($groups) => $groups->whereNotNull('delivery_result'))
            ->with(['storeGroups.items', 'refundParcels'])->get()->keyBy('id');
        foreach ($orders as $order) {
            $source = $full->get($order->id);
            if (! $source || ! $order->relationLoaded('storeGroups')) continue;
            $allocation = app(OrderSaleAllocationService::class)->allocate($source);
            $order->setAttribute('sale_calculation_pending', $allocation['unknown']);
            if ($order->relationLoaded('items')) foreach ($order->items as $item) {
                $amount = $allocation['items'][$item->id] ?? null;
                $item->setAttribute('realized_sale_amount', in_array((int) $item->store_group_id, $allocation['pending_groups'], true) || $amount === null ? null : $amount / 100);
            }
            foreach ($order->storeGroups as $group) {
                $shipping = $allocation['shipping'][$group->id] ?? null;
                $group->setAttribute('realized_shipping_amount', in_array((int) $group->id, $allocation['pending_groups'], true) || $shipping === null ? null : $shipping / 100);
            }
        }
    }
}
