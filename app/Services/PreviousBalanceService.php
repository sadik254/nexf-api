<?php

namespace App\Services;

use App\Models\Order;
use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class PreviousBalanceService
{
    /** Credit a collected debt only after delivery and payment have been confirmed. */
    public function creditWhenCollected(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $locked = Order::query()->without('couponRedemptions')->lockForUpdate()->findOrFail($order->id);
            if (! $locked->customer_id || $locked->previous_balance <= 0) return;
            $parcel = $locked->storeGroups()->where('previous_balance', '>', 0)->lockForUpdate()->first();
            Customer::query()->whereKey($locked->customer_id)->lockForUpdate()->firstOrFail();
            $entries = CustomerWalletTransaction::query()->where('order_id', $locked->id)->whereIn('kind', ['previous_balance', 'previous_balance_reversal'])->lockForUpdate()->get();
            $existing = $entries->firstWhere('kind', 'previous_balance');
            $confirmed = ! $locked->is_guest && $parcel && in_array($locked->status, ['delivered', 'completed'], true) && $parcel->delivery_result !== 'not_received';
            if ($confirmed && $parcel->delivery_result === 'partial') {
                $prepaid = ($locked->payment_received_at ? (float) $locked->paid_amount : 0.0) + (float) $locked->wallet_amount;
                $prepaidDebt = max(0, $prepaid - (float) $locked->total);
                $confirmed = $parcel->collected_amount !== null && (float) $parcel->collected_amount + $prepaidDebt >= (float) $parcel->previous_balance;
            } elseif ($confirmed && $locked->payment_status !== 'paid') {
                $confirmed = $locked->payment_received_at ? (float) $locked->paid_amount : 0.0;
                $fullPrepayment = $confirmed + (float) $locked->wallet_amount >= (float) $locked->total + (float) $locked->previous_balance;
                $courierCollected = strtolower((string) $parcel->courier_status) === 'delivered'
                    && (float) $parcel->cod_amount >= (float) $parcel->previous_balance;
                $confirmed = $fullPrepayment || $courierCollected;
            }
            if ($existing && (int) $existing->customer_id !== (int) $locked->customer_id) $confirmed = false;
            $net = round((float) $entries->where('type', 'credit')->sum('amount') - (float) $entries->where('type', 'debit')->sum('amount'), 2);
            $difference = round(($confirmed ? (float) $locked->previous_balance : 0.0) - $net, 2);
            if ($difference === 0.0) return;
            CustomerWalletTransaction::query()->create([
                'source_key' => "order:{$locked->id}:previous_balance:".Str::uuid(),
                'customer_id' => $locked->customer_id, 'order_id' => $locked->id,
                'type' => $difference > 0 ? 'credit' : 'debit',
                'kind' => $difference > 0 ? 'previous_balance' : 'previous_balance_reversal',
                'bucket' => 'withdrawable', 'amount' => abs($difference),
                'description' => "Previous balance adjustment on order {$locked->order_number}",
            ]);
        }, 3);
    }

    /** For a persisted reservation, lock the customer before any consistent read in the transaction. */
    public function availableToCollect(int $customerId, bool $lock = false): float
    {
        $debt = max(0, -app(WalletBalanceService::class)->balance($customerId, $lock));
        if ($debt <= 0) return 0.0;

        $reserved = Order::query()->where('customer_id', $customerId)
            ->whereNotIn('status', ['cancelled', 'returned'])
            ->where('previous_balance', '>', 0)
            ->whereDoesntHave('storeGroups', fn (Builder $groups) => $groups->where('previous_balance', '>', 0)
                ->where(fn (Builder $query) => $query->where('delivery_result', 'not_received')->orWhereIn('status', ['cancelled', 'returned'])))
            ->whereDoesntHave('walletTransactions', fn (Builder $transactions) => $transactions->where('kind', 'previous_balance')->where('type', 'credit'))
            ->sum('previous_balance');
        return round(max(0, $debt - (float) $reserved), 2);
    }
}
