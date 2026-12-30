<?php

namespace App\Services;

use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use Illuminate\Support\Str;

/** Called inside a transaction after locking both the order and customer. */
class OrderRefundLedger
{
    /** Set the cumulative credit for this order, adjusting only the difference. */
    public function set(Order $order, int $rewardPaisa, int $withdrawablePaisa): void
    {
        $current = CustomerWalletTransaction::query()->where('order_id', $order->id)->where('customer_id', $order->customer_id)
            ->whereIn('kind', ['order_refund', 'refund_correction'])->get();
        foreach (['reward' => $rewardPaisa, 'withdrawable' => $withdrawablePaisa] as $bucket => $target) {
            $bucketRows = $current->where('bucket', $bucket);
            $net = (int) round(((float) $bucketRows->where('type', 'credit')->sum('amount') - (float) $bucketRows->where('type', 'debit')->sum('amount')) * 100);
            $difference = $target - $net;
            if ($difference === 0) continue;
            CustomerWalletTransaction::create([
                'customer_id' => $order->customer_id,
                'order_id' => $order->id,
                'type' => $difference > 0 ? 'credit' : 'debit',
                'kind' => $order->refunded_at === null ? 'order_refund' : 'refund_correction',
                'bucket' => $bucket,
                'amount' => abs($difference) / 100,
                'source_key' => 'order:'.$order->id.':refund:'.Str::uuid(),
                'description' => "Refund adjustment for order {$order->order_number}",
            ]);
        }
    }
}
