<?php

namespace App\Services;

use App\Models\OrderStoreGroup;

class ParcelSaleValueService
{
    /**
     * Money attributable to this parcel in paisa. A partial without a manually
     * confirmed amount has no reliable sale value yet.
     */
    public function grossPaisa(OrderStoreGroup $group): ?int
    {
        if ($group->delivery_result === 'not_received' || in_array($group->status, ['cancelled', 'returned'], true)) return 0;
        if ($group->delivery_result === 'partial') {
            if ($group->collected_amount === null) return null;
            $gross = $this->paisa($group->prepaid_amount) + $this->paisa($group->collected_amount);
            $debt = $this->paisa($group->previous_balance);
            $order = $debt > 0 ? $group->order : null;
            $debtPrepaid = $order ? min($debt, max(0, $this->paisa($order->paid_amount) + $this->paisa($order->wallet_amount) - $this->paisa($order->total))) : 0;
            return max(0, $gross - max(0, $debt - $debtPrepaid));
        }
        return max(0, $this->paisa($group->subtotal) + $this->paisa($group->shipping_charge) - $this->paisa($group->discount_share));
    }

    private function paisa(mixed $amount): int
    {
        return (int) round((float) ($amount ?? 0) * 100);
    }
}
