<?php

namespace App\Services;

use App\Models\Order;

/** Allocates parcel-level outcomes in paisa without assuming which items were kept. */
class OrderSaleAllocationService
{
    /** @return array{items: array<int, int>, shipping: array<int, int>, total: int, unknown: bool, pending_groups: list<int>} */
    public function allocate(Order $order): array
    {
        $order->loadMissing('storeGroups.items');
        $groups = $order->storeGroups;
        $gross = [];
        $unknown = false;
        $pendingGroups = [];
        foreach ($groups as $group) {
            $group->setRelation('order', $order);
            $value = app(ParcelSaleValueService::class)->grossPaisa($group);
            $unknown = $unknown || $value === null;
            if ($value === null) $pendingGroups[] = (int) $group->id;
            $gross[$group->id] = $value ?? 0;
        }
        // A refund is attributed only to parcels explicitly chosen by staff.
        if ($order->exists) $order->loadMissing('refundParcels');
        $refundShares = $order->relationLoaded('refundParcels')
            ? $order->refundParcels->mapWithKeys(fn ($part) => [(int) $part->store_group_id => max(0, (int) round((float) $part->amount * 100))])->all() : [];
        if ($refundShares === []) {
            $affected = $groups->filter(fn ($group) => in_array($group->delivery_result, ['partial', 'not_received'], true) || $group->status === 'cancelled');
            if ($affected->count() === 1) $refundShares[(int) $affected->first()->id] = max(0, (int) round((float) $order->refunded_amount * 100));
        }
        $items = [];
        $shipping = [];
        $total = 0;
        foreach ($groups as $group) {
            $available = max(0, $gross[$group->id] - ($refundShares[$group->id] ?? 0));
            $total += $available;
            $shipping[$group->id] = min($available, max(0, (int) round((float) $group->shipping_charge * 100)));
            foreach ($group->items as $item) $items[$item->id] = 0;
            $weights = $group->items->filter(fn ($item) => ! in_array($item->fulfillment_status, ['cancelled', 'returned'], true))
                ->mapWithKeys(fn ($item) => [$item->id => max(0, (int) round((float) $item->line_subtotal * 100))])->all();
            if ($group->delivery_result === null && ! isset($refundShares[$group->id]) && ! in_array($group->status, ['cancelled', 'returned'], true)) {
                foreach ($weights as $id => $amount) $items[$id] = $amount;
                continue;
            }
            foreach (app(PartialDeliveryAccountingService::class)->allocate($available - $shipping[$group->id], $weights) as $id => $amount) $items[$id] = $amount;
        }
        return ['items' => $items, 'shipping' => $shipping, 'total' => $total, 'unknown' => $unknown, 'pending_groups' => $pendingGroups];
    }
}
