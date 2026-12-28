<?php

namespace App\Services;

use App\Models\CustomerWalletTransaction;

class WalletBalanceService
{
    /** @return array{reward: float, withdrawable: float, total: float} */
    public function buckets(int $customerId, bool $lock = false): array
    {
        $query = CustomerWalletTransaction::where('customer_id', $customerId);
        if ($lock) {
            // A current locking read avoids an old repeatable-read snapshot if
            // this transaction had to wait for the customer's wallet lock.
            $rows = $query->select(['type', 'bucket', 'amount'])->lockForUpdate()->get();
            $rawReward = (float) $rows->filter(fn ($row) => $row->bucket !== 'withdrawable')->sum(fn ($row) => ($row->type === 'credit' ? 1 : -1) * (float) $row->amount);
            $rawWithdrawable = (float) $rows->where('bucket', 'withdrawable')->sum(fn ($row) => ($row->type === 'credit' ? 1 : -1) * (float) $row->amount);
        } else {
            $row = $query->selectRaw("COALESCE(SUM(CASE WHEN bucket = 'withdrawable' THEN CASE WHEN type = 'credit' THEN amount ELSE -amount END ELSE 0 END), 0) withdrawable")
                ->selectRaw("COALESCE(SUM(CASE WHEN bucket <> 'withdrawable' OR bucket IS NULL THEN CASE WHEN type = 'credit' THEN amount ELSE -amount END ELSE 0 END), 0) reward")
                ->first();
            $rawReward = (float) $row->reward;
            $rawWithdrawable = (float) $row->withdrawable;
        }
        $total = round($rawReward + $rawWithdrawable, 2);
        // A debt in either bucket is covered by the other before anything is spendable.
        $reward = max(0, min($rawReward, $total));
        $withdrawable = max(0, min($rawWithdrawable, $total));
        return ['reward' => $reward, 'withdrawable' => $withdrawable, 'total' => $total];
    }

    public function balance(int $customerId, bool $lock = false): float
    {
        return $this->buckets($customerId, $lock)['total'];
    }

    public function withdrawableBalance(int $customerId, bool $lock = false): float { return $this->buckets($customerId, $lock)['withdrawable']; }
}
