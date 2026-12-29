<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Reseller;

class ResellerSaleAdjustmentService
{
    /** Corrections to the existing monthly item-subtotal and commission aggregates. */
    public function forPeriod(Reseller $reseller, $from, $to): array
    {
        $sales = 0.0;
        $commission = 0.0;
        $units = 0;
        $orders = Order::query()->where('reseller_id', $reseller->id)->whereBetween('created_at', [$from, $to])
            ->whereIn('status', ['delivered', 'completed'])
            ->whereHas('storeGroups', fn ($groups) => $groups->whereNotNull('delivery_result')->orWhere('status', 'cancelled'))
            ->with(['items', 'storeGroups.items', 'refundParcels'])->get();
        foreach ($orders as $order) {
            $original = (float) $order->items->sum('line_subtotal');
            $allocation = app(OrderSaleAllocationService::class)->allocate($order);
            $adjusted = array_sum($allocation['items']) / 100;
            $difference = $adjusted - $original;
            $sales += $difference;
            $commission += $difference * (float) ($order->reseller_commission_rate ?? $reseller->commission_rate) / 100;
            $groups = $order->storeGroups->keyBy('id');
            $units -= (int) $order->items->filter(function ($item) use ($groups) {
                $group = $groups->get($item->store_group_id);
                return ! $group || $group->delivery_result !== null || $group->status !== 'delivered';
            })->sum('quantity');
        }
        return ['sales' => $sales, 'commission' => $commission, 'units' => $units];
    }
}
