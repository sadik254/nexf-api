<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Models\OrderStoreGroup;
use App\Models\ReturnRequest;
use App\Models\Review;
use Illuminate\Support\Facades\DB;

class WalletLedgerService
{
    public function cancellationCredit(Order $order): ?CustomerWalletTransaction
    {
        if (! $order->customer_id) {
            return null;
        }
        $manualOnly = $order->refund_requires_manual !== false;
        $reward = (float) ($order->wallet_reward_amount ?? 0);
        $withdrawable = (float) ($order->wallet_withdrawable_amount ?? 0);
        if ($reward <= 0 && $withdrawable <= 0) {
            $reward = (float) ($order->wallet_amount ?? 0);
            if ($reward <= 0 && $order->payment_method_code === 'wallet') {
                $reward = (float) ($order->paid_amount ?: $order->total);
            }
        }
        if (! $manualOnly && in_array($order->payment_method_code, Order::MANUAL_PAYMENT_CODES, true) && $order->payment_received_at) {
            $withdrawable += max(0, (float) $order->paid_amount);
        }
        // Parcels a store cancelled earlier already gave their share back.
        $reward = round($reward - $this->parcelCreditsIn($order, 'reward'), 2);
        $withdrawable = round($withdrawable - $this->parcelCreditsIn($order, 'withdrawable'), 2);
        $first = $this->cancellationBucketCredit($order, $reward, "Cancellation credit for order {$order->order_number}", "order:{$order->id}:cancellation:reward", 'reward');
        $second = $this->cancellationBucketCredit($order, $withdrawable, "Cancellation credit for order {$order->order_number}", "order:{$order->id}:cancellation:withdrawable", 'withdrawable');

        return $first ?? $second;
    }

    /** Reverse credits for the parcels staff reopen, retaining other parcel credits. */
    public function reverseCancellationCredit(Order $order, array $reopenedGroupIds = []): void
    {
        if (! $order->customer_id) {
            return;
        }

        DB::transaction(function () use ($order, $reopenedGroupIds): void {
            Customer::query()->whereKey($order->customer_id)->lockForUpdate()->firstOrFail();
            $credits = CustomerWalletTransaction::query()
                ->where('customer_id', $order->customer_id)
                ->where('order_id', $order->id)
                ->where('kind', 'cancellation_credit')
                ->where(function ($query) use ($order, $reopenedGroupIds) {
                    $query->where('source_key', 'like', "order:{$order->id}:cancellation:%");
                    $query->orWhere('source_key', 'like', "order:{$order->id}:parcel:%:cancellation:extra:%");
                    foreach ($reopenedGroupIds as $id) $query->orWhere('source_key', 'like', "order:{$order->id}:parcel:{$id}:%");
                })
                ->lockForUpdate()
                ->get();
            $reversedKeys = CustomerWalletTransaction::query()->whereIn('source_key', $credits->map(fn ($credit) => "{$credit->source_key}:reversal"))->lockForUpdate()->pluck('source_key')->all();
            $outstanding = $credits->reject(fn ($credit) => in_array("{$credit->source_key}:reversal", $reversedKeys, true));
            // Older whole-order credits can cover parcels that this status change
            // leaves cancelled. Transfer those shares to parcel-specific entries
            // while reversing the original credit, so they remain credited.
            $parcelCredits = $this->creditedParcels($order);
            $retained = $order->storeGroups()->whereNotIn('id', $reopenedGroupIds)->whereIn('status', ['cancelled', 'return_pending', 'returned'])->get()
                ->mapWithKeys(fn ($group) => [$group->id => max(0, round((float) $group->prepaid_amount - (float) ($parcelCredits[$group->id] ?? 0), 2))])->all();
            $wholeCredits = $outstanding->filter(fn ($credit) => str_starts_with($credit->source_key, "order:{$order->id}:cancellation:"))
                ->sortBy(fn ($credit) => $credit->bucket === 'withdrawable' ? 0 : 1);
            $keep = min((float) $wholeCredits->sum('amount'), array_sum($retained));
            $balance = app(WalletBalanceService::class)->balance($order->customer_id, true);
            $allowedDebt = 0.0;
            if ($outstanding->isNotEmpty() && (float) $order->previous_balance > 0) {
                $prior = CustomerWalletTransaction::query()->where('customer_id', $order->customer_id)->where('id', '<', $outstanding->min('id'))
                    ->lockForUpdate()->get(['type', 'amount'])->sum(fn ($entry) => ($entry->type === 'credit' ? 1 : -1) * (float) $entry->amount);
                $prepaidDebt = max(0, (float) $order->paid_amount + (float) $order->wallet_amount - (float) $order->total);
                $allowedDebt = min((float) $order->previous_balance, $prepaidDebt, max(0, -$prior));
            }
            if (round((float) $outstanding->sum('amount') - $keep, 2) > max(0, $balance + $allowedDebt)) {
                throw \Illuminate\Validation\ValidationException::withMessages(['status' => ['The returned balance has already been spent; this order cannot be reopened.']]);
            }
            foreach ($wholeCredits as $credit) {
                $available = (float) $credit->amount;
                foreach ($retained as $groupId => $capacity) {
                    $amount = min($capacity, $available);
                    if ($amount <= 0) continue;
                    CustomerWalletTransaction::firstOrCreate(['source_key' => "order:{$order->id}:parcel:{$groupId}:retained:{$credit->id}"], [
                        'customer_id' => $order->customer_id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'cancellation_credit',
                        'bucket' => $credit->bucket, 'amount' => $amount, 'description' => "Cancellation credit retained for parcel {$groupId}",
                    ]);
                    $retained[$groupId] = round($capacity - $amount, 2);
                    $available = round($available - $amount, 2);
                }
            }
            $outstanding->each(function (CustomerWalletTransaction $credit) use ($order): void {
                CustomerWalletTransaction::firstOrCreate(
                    ['source_key' => "{$credit->source_key}:reversal"],
                    [
                        'customer_id' => $credit->customer_id,
                        'order_id' => $order->id,
                        'type' => 'debit',
                        'kind' => 'cancellation_reversal',
                        'bucket' => $credit->bucket,
                        'amount' => $credit->amount,
                        'description' => "Cancellation credit reversed for order {$order->order_number}",
                    ],
                );
            });
        }, 3);
    }

    /**
     * A store cancelled one parcel: what was prepaid for it goes to the
     * shopper's NEXF Balance. Like a refund, money the shopper paid in
     * (withdrawable Balance, a received bKash / Nagad / Rocket / bank payment)
     * comes back as withdrawable first; the rest is reward credit.
     */
    public function parcelCancellationCredit(Order $order, OrderStoreGroup $group): ?CustomerWalletTransaction
    {
        if (! $order->customer_id) return null;
        return DB::transaction(function () use ($order, $group) {
            Customer::query()->whereKey($order->customer_id)->lockForUpdate()->firstOrFail();
            if (($this->creditedParcels($order)[$group->id] ?? 0) > 0) return null;
            $amount = round((float) $group->prepaid_amount, 2);
            if ($amount <= 0) {
                return null;
            }
            $confirmedPaid = ($order->payment_received_at || $order->payment_status === 'paid') ? (float) $order->paid_amount : 0;
            $alreadyCredited = (float) CustomerWalletTransaction::query()->where('order_id', $order->id)->whereIn('kind', ['cancellation_credit', 'cancellation_reversal'])
                ->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) AS total")->value('total');
            $returned = (float) ReturnRequest::query()->where('order_id', $order->id)->where('status', 'refunded')->sum('refund_amount');
            $amount = min($amount, max(0, round($confirmedPaid + (float) $order->wallet_amount - (float) $order->refunded_amount - $returned - $alreadyCredited, 2)));
            $manualOnly = $order->refund_requires_manual !== false;
            if ($manualOnly) $amount = min($amount, max(0, (float) $order->wallet_amount - $this->parcelCredits($order)));
            if ($amount <= 0) return null;
            $manualPaid = ! $manualOnly && in_array($order->payment_method_code, Order::MANUAL_PAYMENT_CODES, true) && $order->payment_received_at
                ? min((float) ($order->paid_amount ?? 0), max(0, (float) $order->total - (float) ($order->wallet_amount ?? 0)))
                : 0.0;
            $paidIn = (float) ($order->wallet_withdrawable_amount ?? 0) + $manualPaid;
            $withdrawable = round(min($amount, max(0, $paidIn - $this->parcelCreditsIn($order, 'withdrawable'))), 2);
            $description = "Cancellation credit for parcel {$group->number}";
            $first = $this->cancellationBucketCredit($order, round($amount - $withdrawable, 2), $description, "order:{$order->id}:parcel:{$group->id}:cancellation:reward", 'reward');
            $second = $this->cancellationBucketCredit($order, $withdrawable, $description, "order:{$order->id}:parcel:{$group->id}:cancellation:withdrawable", 'withdrawable');

            return $first ?? $second;
        }, 3);
    }

    /** Return prepayment above the order total when the last live parcel is cancelled. */
    public function parcelExcessCancellationCredit(Order $order, OrderStoreGroup $group): void
    {
        if (! $order->customer_id) return;
        DB::transaction(function () use ($order, $group): void {
            Customer::query()->whereKey($order->customer_id)->lockForUpdate()->firstOrFail();
            $parts = $order->refundParcels()->get();
            if ($order->refunded_at && ($parts->isEmpty() || round((float) $parts->sum('amount'), 2) !== round((float) $order->refunded_amount, 2))) return;
            $prepaid = $order->storeGroups()->whereIn('id', $parts->pluck('store_group_id'))->pluck('prepaid_amount', 'id');
            if ($prepaid->count() !== $parts->count()) return;
            $manualPaid = ($order->payment_received_at || $order->payment_status === 'paid') ? (float) $order->paid_amount : 0;
            $paid = round($manualPaid + (float) $order->wallet_amount, 2);
            $refundedExcess = $parts->sum(fn ($part) => max(0, (float) $part->amount - (float) $prepaid[$part->store_group_id]));
            $extra = max(0, round($paid - (float) $order->total - $refundedExcess, 2));
            $credits = (float) CustomerWalletTransaction::query()->where('order_id', $order->id)->whereIn('kind', ['cancellation_credit', 'cancellation_reversal'])
                ->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) AS total")->value('total');
            $returns = (float) ReturnRequest::query()->where('order_id', $order->id)->where('status', 'refunded')->sum('refund_amount');
            $extra = min($extra, max(0, round($paid - (float) $order->refunded_amount - $returns - $credits, 2)));
            if ($order->refund_requires_manual !== false) {
                $extra = min($extra, max(0, round((float) $order->wallet_amount - $credits, 2)));
            }
            $withdrawn = (float) CustomerWalletTransaction::query()->where('order_id', $order->id)->where('bucket', 'withdrawable')
                ->whereIn('kind', ['refund', 'order_refund', 'refund_correction', 'cancellation_credit', 'cancellation_reversal'])
                ->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) AS total")->value('total');
            $withdrawable = min($extra, max(0, (float) $order->wallet_withdrawable_amount + ($order->refund_requires_manual === false ? $manualPaid : 0) - $withdrawn));
            $this->cancellationBucketCredit($order, round($extra - $withdrawable, 2), "Extra cancellation credit for parcel {$group->number}", "order:{$order->id}:parcel:{$group->id}:cancellation:extra:reward", 'reward');
            $this->cancellationBucketCredit($order, round($withdrawable, 2), "Extra cancellation credit for parcel {$group->number}", "order:{$order->id}:parcel:{$group->id}:cancellation:extra:withdrawable", 'withdrawable');
        }, 3);
    }

    /** What cancelled parcels of this order have already credited. */
    public function parcelCredits(Order $order): float
    {
        return (float) array_sum($this->creditedParcels($order));
    }

    /** Parcel id => what its cancellation credited, for this order's store-cancelled parcels. */
    public function creditedParcels(Order $order): array
    {
        $credited = [];
        foreach ($this->parcelCreditRows($order)->get(['source_key', 'amount', 'type']) as $row) {
            $parcel = (int) explode(':', $row->source_key)[3];
            $credited[$parcel] = round(($credited[$parcel] ?? 0) + ($row->type === 'credit' ? 1 : -1) * (float) $row->amount, 2);
        }

        return $credited;
    }

    private function parcelCreditsIn(Order $order, string $bucket): float
    {
        return (float) $this->parcelCreditRows($order)->where('bucket', $bucket)->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) AS total")->value('total');
    }

    private function parcelCreditRows(Order $order)
    {
        return CustomerWalletTransaction::query()->where('order_id', $order->id)->whereIn('kind', ['cancellation_credit', 'cancellation_reversal'])
            ->where('source_key', 'like', "order:{$order->id}:parcel:%");
    }

    private function cancellationBucketCredit(Order $order, float $amount, string $description, string $base, string $bucket): ?CustomerWalletTransaction
    {
        if (! $order->customer_id || $amount <= 0) return null;

        return DB::transaction(function () use ($order, $amount, $description, $base, $bucket) {
            Customer::query()->whereKey($order->customer_id)->lockForUpdate()->firstOrFail();
            $credits = CustomerWalletTransaction::query()->where('customer_id', $order->customer_id)->where('order_id', $order->id)
                ->where('kind', 'cancellation_credit')->where(fn ($q) => $q->where('source_key', $base)->orWhere('source_key', 'like', $base.':cycle:%'))
                ->lockForUpdate()->get();
            foreach ($credits as $credit) {
                if (! CustomerWalletTransaction::query()->where('source_key', $credit->source_key.':reversal')->lockForUpdate()->exists()) return $credit;
            }
            $key = $credits->isEmpty() ? $base : $base.':cycle:'.$credits->count();
            return $this->credit($order->customer, $order, 'cancellation_credit', $amount, $description, $key, $bucket);
        }, 3);
    }

    public function cashback(Customer $customer, Order $order, float $amount): ?CustomerWalletTransaction
    {
        return $this->credit($customer, $order, 'cashback', $amount, "Cashback for order {$order->order_number}", "order:{$order->id}:cashback", 'reward');
    }

    public function reviewReward(Customer $customer, Review $review, float $amount): ?CustomerWalletTransaction
    {
        $order = $review->orderItem?->order;

        return $this->credit($customer, $order, 'review_reward', $amount, 'Reward for an approved review', "review:{$review->id}", 'reward');
    }

    public function referralReward(Customer $customer, Order $order, float $amount): ?CustomerWalletTransaction
    {
        return DB::transaction(function () use ($customer, $order, $amount) {
            Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $rewards = CustomerWalletTransaction::query()->where('customer_id', $customer->id)->where('kind', 'referral_reward')->where('type', 'credit')
                ->whereHas('order', fn ($query) => $query->withTrashed()->where('customer_id', $order->customer_id))->lockForUpdate()->get();
            foreach ($rewards as $reward) {
                if ((int) $reward->order_id === (int) $order->id) return $reward;
                $recovery = \App\Models\ReferralRewardRecovery::query()->where('order_id', $reward->order_id)->lockForUpdate()->first();
                if (! $recovery || (float) $recovery->target_amount < (float) $reward->amount) return null;
            }
            return $this->credit($customer, $order, 'referral_reward', $amount, "Referral reward for order {$order->order_number}", "customer:{$order->customer_id}:referral:order:{$order->id}", 'reward');
        }, 3);
    }

    public function refundCredit(ReturnRequest $return, float $amount): void
    {
        if ($amount <= 0 || ! $return->customer_id) {
            return;
        }
        $order = $return->order;
        $manualPaid = 0.0;
        if ($order && in_array($order->payment_method_code, Order::MANUAL_PAYMENT_CODES, true) && $order->payment_received_at) {
            $manualPaid = min((float) ($order->paid_amount ?? 0), max(0, (float) $order->total - (float) ($order->wallet_amount ?? 0)));
        }
        $alreadyRefunded = $order ? (float) CustomerWalletTransaction::where('order_id', $order->id)
            ->whereIn('kind', ['refund', 'order_refund', 'refund_correction', 'cancellation_credit', 'cancellation_reversal'])
            ->where('bucket', 'withdrawable')->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) AS amount")
            ->value('amount') : 0.0;
        $paidWithdrawable = $manualPaid + (float) ($order?->wallet_withdrawable_amount ?? 0);
        $withdrawable = min($amount, max(0, $paidWithdrawable - $alreadyRefunded));
        $reward = round($amount - $withdrawable, 2);
        $this->credit($return->customer, $order, 'refund', $reward, "Refund for return {$return->reference}", "return:{$return->id}:refund:reward", 'reward', $return->id);
        $this->credit($return->customer, $order, 'refund', $withdrawable, "Refund for return {$return->reference}", "return:{$return->id}:refund:withdrawable", 'withdrawable', $return->id);
    }

    private function credit(?Customer $customer, ?Order $order, string $kind, float $amount, string $description, string $sourceKey, string $bucket, ?int $returnRequestId = null): ?CustomerWalletTransaction
    {
        if (! $customer || $amount <= 0) {
            return null;
        }
        return DB::transaction(function () use ($customer, $order, $kind, $amount, $description, $sourceKey, $bucket, $returnRequestId) {
            $reward = in_array($kind, ['cashback', 'review_reward', 'referral_reward'], true);
            Customer::query()->whereKey($customer->id)->lockForUpdate()->firstOrFail();
            $transaction = CustomerWalletTransaction::firstOrCreate(
                ['customer_id' => $customer->id, 'kind' => $kind, 'source_key' => $sourceKey],
                ['order_id' => $order?->id, 'return_request_id' => $returnRequestId, 'type' => 'credit', 'bucket' => $bucket, 'amount' => $amount, 'description' => $description],
            );
            // A retry returns the existing row, so it cannot repeat the bell or recovery.
            if ($transaction->wasRecentlyCreated) {
                if ($reward) {
                    $budget = (int) round($amount * 100);
                    $budget -= app(ReferralRewardRecoveryService::class)->recoverAvailable($customer, $budget);
                    app(CashbackRecoveryService::class)->recoverAvailable($customer, $budget);
                }
                app(CustomerNotificationService::class)->walletCredit($transaction);
            }
            return $transaction;
        }, 3);
    }
}
