<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Models\ReferralRewardRecovery;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class ReferralRewardRecoveryService
{
    /** Reconcile a previously awarded referral reward when courier outcome changes. */
    public function reconcile(Order $order): void
    {
        DB::transaction(function () use ($order): void {
            $lockedOrder = Order::query()->without('couponRedemptions')->lockForUpdate()->findOrFail($order->id);
            $original = CustomerWalletTransaction::query()->where('order_id', $lockedOrder->id)->where('kind', 'referral_reward')->where('type', 'credit')->lockForUpdate()->first();
            if (! $original) return;
            $customer = Customer::query()->whereKey($original->customer_id)->lockForUpdate()->first();
            if (! $customer) return;
            $failed = $lockedOrder->status === 'cancelled' && $lockedOrder->storeGroups()->where('delivery_result', 'not_received')->exists();
            $recovery = ReferralRewardRecovery::query()->where('order_id', $lockedOrder->id)->lockForUpdate()->first();
            if ($failed) {
                $newRecovery = ! $recovery || (float) $recovery->target_amount <= 0;
                $recovery ??= ReferralRewardRecovery::create(['order_id' => $lockedOrder->id, 'customer_id' => $customer->id]);
                $recovery->update(['target_amount' => $original->amount]);
                if ($newRecovery) $this->recoverOne($customer, $recovery, PHP_INT_MAX);
            } elseif ($recovery && (float) $recovery->target_amount > 0 && in_array($lockedOrder->status, ['delivered', 'completed'], true)) {
                $otherRewards = CustomerWalletTransaction::query()->where('customer_id', $customer->id)->where('kind', 'referral_reward')->where('type', 'credit')
                    ->where('order_id', '!=', $lockedOrder->id)->whereHas('order', fn ($query) => $query->withTrashed()->where('customer_id', $lockedOrder->customer_id))->get();
                foreach ($otherRewards as $other) {
                    $otherRecovery = ReferralRewardRecovery::query()->where('order_id', $other->order_id)->first();
                    if (! $otherRecovery || (float) $otherRecovery->target_amount <= 0 || (float) $otherRecovery->recovered_reward + (float) $otherRecovery->recovered_withdrawable < (float) $other->amount) return;
                }
                $restored = 0;
                foreach (['reward' => 'recovered_reward', 'withdrawable' => 'recovered_withdrawable'] as $bucket => $column) {
                    $paisa = (int) round((float) $recovery->$column * 100);
                    if ($paisa <= 0) continue;
                    $this->entry($customer, $recovery, 'credit', $bucket, $paisa, 'referral_recovery_reversal');
                    $restored += $paisa;
                }
                $recovery->update(['target_amount' => 0, 'recovered_reward' => 0, 'recovered_withdrawable' => 0]);
                if ($restored > 0) $this->recoverAvailable($customer, $restored);
            }
        }, 3);
    }

    /** Caller must hold the customer lock and be in a transaction. Budget is paisa. */
    public function recoverAvailable(Customer $customer, int $budgetPaisa): int
    {
        $starting = $budgetPaisa;
        $recoveries = ReferralRewardRecovery::query()->where('customer_id', $customer->id)->where('target_amount', '>', 0)->orderBy('id')->lockForUpdate()->get();
        foreach ($recoveries as $recovery) {
            $budgetPaisa -= $this->recoverOne($customer, $recovery, $budgetPaisa);
            if ($budgetPaisa <= 0) break;
        }
        return $starting - $budgetPaisa;
    }

    private function recoverOne(Customer $customer, ReferralRewardRecovery $recovery, int $budgetPaisa): int
    {
        $remaining = (int) round(((float) $recovery->target_amount - (float) $recovery->recovered_reward - (float) $recovery->recovered_withdrawable) * 100);
        $limit = min(max(0, $remaining), $budgetPaisa);
        if ($limit <= 0) return 0;
        // A locking read sees rewards committed while this transaction was
        // waiting for the customer lock under MySQL's repeatable-read isolation.
        $balances = app(WalletBalanceService::class)->buckets($customer->id, true);
        $recovered = 0;
        foreach (['reward' => 'recovered_reward', 'withdrawable' => 'recovered_withdrawable'] as $bucket => $column) {
            $paisa = min($limit, max(0, (int) round($balances[$bucket] * 100)));
            if ($paisa <= 0) continue;
            $this->entry($customer, $recovery, 'debit', $bucket, $paisa, 'referral_reward_recovery');
            $recovery->setAttribute($column, round((float) $recovery->$column + $paisa / 100, 2));
            $limit -= $paisa;
            $recovered += $paisa;
        }
        $recovery->save();
        return $recovered;
    }

    private function entry(Customer $customer, ReferralRewardRecovery $recovery, string $type, string $bucket, int $paisa, string $kind): void
    {
        // The recovery record carries the order link. Leaving order_id empty on
        // the wallet row avoids taking an order FK lock after the customer lock
        // when an unrelated future reward is processed.
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'order_id' => null, 'type' => $type,
            'kind' => $kind, 'bucket' => $bucket, 'amount' => $paisa / 100,
            'source_key' => 'referral-recovery:'.$recovery->id.':'.Str::uuid(), 'description' => 'Referral reward adjustment for order #'.$recovery->order_id]);
    }
}
