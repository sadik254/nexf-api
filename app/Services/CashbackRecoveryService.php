<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** The caller holds the customer's wallet lock inside a transaction. */
class CashbackRecoveryService
{
    public function setTarget(Customer $customer, int $orderId, int $targetPaisa): void
    {
        DB::table('cashback_recoveries')->insertOrIgnore(['order_id' => $orderId, 'customer_id' => $customer->id, 'target_amount' => 0, 'recovered_reward' => 0, 'recovered_withdrawable' => 0, 'created_at' => now(), 'updated_at' => now()]);
        $row = DB::table('cashback_recoveries')->where('order_id', $orderId)->lockForUpdate()->first();
        $recovered = (int) round(((float) $row->recovered_reward + (float) $row->recovered_withdrawable) * 100);
        $restore = max(0, $recovered - $targetPaisa);
        $updates = ['target_amount' => $targetPaisa / 100, 'updated_at' => now()];
        foreach (['reward' => 'recovered_reward', 'withdrawable' => 'recovered_withdrawable'] as $bucket => $column) {
            $amount = min($restore, (int) round((float) $row->$column * 100));
            if ($amount <= 0) continue;
            $this->entry($customer, $orderId, 'credit', $bucket, $amount);
            $updates[$column] = (float) $row->$column - $amount / 100;
            $restore -= $amount;
        }
        DB::table('cashback_recoveries')->where('id', $row->id)->update($updates);
        if ($targetPaisa > (int) round((float) $row->target_amount * 100)) $this->recoverAvailable($customer, PHP_INT_MAX, $orderId);
    }

    public function recoverAvailable(Customer $customer, int $budget, ?int $orderId = null): void
    {
        $rows = DB::table('cashback_recoveries')->where('customer_id', $customer->id)->where('target_amount', '>', 0)
            ->when($orderId !== null, fn ($query) => $query->where('order_id', $orderId))->orderBy('id')->lockForUpdate()->get();
        foreach ($rows as $row) {
            $remaining = max(0, (int) round(((float) $row->target_amount - (float) $row->recovered_reward - (float) $row->recovered_withdrawable) * 100));
            $balances = app(WalletBalanceService::class)->buckets($customer->id, true);
            $updates = ['updated_at' => now()];
            foreach (['reward' => 'recovered_reward', 'withdrawable' => 'recovered_withdrawable'] as $bucket => $column) {
                $amount = min($remaining, $budget, max(0, (int) round($balances[$bucket] * 100)));
                if ($amount <= 0) continue;
                $this->entry($customer, (int) $row->order_id, 'debit', $bucket, $amount);
                $updates[$column] = (float) $row->$column + $amount / 100;
                $remaining -= $amount;
                $budget -= $amount;
            }
            DB::table('cashback_recoveries')->where('id', $row->id)->update($updates);
            if ($budget <= 0) break;
        }
    }

    private function entry(Customer $customer, int $orderId, string $type, string $bucket, int $amount): void
    {
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'order_id' => null, 'type' => $type, 'kind' => 'cashback_correction', 'bucket' => $bucket, 'amount' => $amount / 100, 'source_key' => 'cashback-recovery:'.$orderId.':'.Str::uuid(), 'description' => 'Cashback adjustment for order #'.$orderId]);
    }
}
