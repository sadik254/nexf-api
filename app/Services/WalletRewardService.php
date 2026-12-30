<?php
namespace App\Services;

use App\Models\CustomerWalletTransaction;
use App\Models\Customer;
use App\Models\Order;
use App\Models\Review;
use App\Models\SiteSetting;
use Illuminate\Support\Facades\DB;

/** Awards earned wallet credits at irreversible milestones. */
class WalletRewardService
{
    private const DEFAULTS = [
        'cashback_enabled' => true,
        'cashback_percent' => 2.0,
        'cashback_min_order' => 0.0,
        'cashback_max_amount' => 0.0,
        'review_enabled' => true,
        'review_amount' => 20.0,
        'referral_enabled' => true,
        'referral_amount' => 50.0,
    ];

    public function orderDelivered(Order $order): void
    {
        if (!$order->customer_id || !in_array($order->status, ['delivered', 'completed'], true)) return;
        $order->loadMissing('customer.referrer');
        $customer = $order->customer;
        if (!$customer) return;
        $rewards = $this->rewards();
        if (! $this->reconcileCashback($order)) return;

        // The referrer earns once, when their referred shopper completes the
        // shopper's first delivered order. The ledger source key makes retries safe.
        if ($customer->referred_by_customer_id && $customer->referrer) {
            $firstDelivered = Order::query()->where('customer_id', $customer->id)->whereIn('status', ['delivered', 'completed'])->orderBy('id')->value('id');
            if ((int) $firstDelivered === (int) $order->id) {
                app(WalletLedgerService::class)->referralReward($customer->referrer, $order, $rewards['referral_enabled'] ? $rewards['referral_amount'] : 0);
            }
        }
    }

    /** Reconcile an earned reward after a parcel or order refund is corrected. */
    public function reconcileCashback(Order $order): bool
    {
        if (! $order->customer_id) return false;
        return DB::transaction(function () use ($order): bool {
            $locked = Order::query()->without('couponRedemptions')->lockForUpdate()->findOrFail($order->id);
            $customer = Customer::query()->whereKey($locked->customer_id)->lockForUpdate()->first();
            if (! $customer) return false;
            $delivered = in_array($locked->status, ['delivered', 'completed'], true);
            $rewardable = (float) $locked->total;
            if ($delivered) {
                $groups = $locked->storeGroups()->get();
                if ($groups->contains(fn ($group) => $group->delivery_result !== null)) {
                    $allocation = app(OrderSaleAllocationService::class)->allocate($locked);
                    if ($allocation['unknown']) return false;
                    $rewardable = $allocation['total'] / 100;
                } else {
                    $rewardable = max(0, $rewardable - (float) ($locked->refunded_amount ?? 0));
                }
            }
            $entries = CustomerWalletTransaction::query()->where('order_id', $locked->id)->where('customer_id', $customer->id)
                ->whereIn('kind', ['cashback', 'cashback_correction'])->lockForUpdate()->get();
            $original = $entries->firstWhere('kind', 'cashback');
            if (! $delivered && $entries->isEmpty()) return true;
            $policy = $locked->cashback_policy;
            if (! is_array($policy)) {
                $rewards = $this->rewards();
                // Old rewards have no saved rule. Preserve their effective original rate.
                $policy = $original && (float) $locked->total > 0
                    ? ['enabled' => true, 'percent' => min(100, (float) $original->amount / (float) $locked->total * 100), 'min' => 0, 'max' => 0]
                    : ['enabled' => $rewards['cashback_enabled'], 'percent' => $rewards['cashback_percent'], 'min' => $rewards['cashback_min_order'], 'max' => $rewards['cashback_max_amount']];
                $locked->forceFill(['cashback_policy' => $policy])->saveQuietly();
            }
            $wanted = 0.0;
            if ($delivered && ! empty($policy['enabled']) && $rewardable >= (float) $policy['min']) {
                $wanted = round($rewardable * (float) $policy['percent'] / 100, 2);
                if ((float) $policy['max'] > 0) $wanted = min($wanted, (float) $policy['max']);
            }
            $awarded = round((float) $entries->where('type', 'credit')->sum('amount'), 2);
            if (! $original && $wanted > 0) {
                app(WalletLedgerService::class)->cashback($customer, $locked, $wanted);
                $awarded = $wanted;
            } elseif ($wanted > $awarded) {
                $increase = round($wanted - $awarded, 2);
                CustomerWalletTransaction::create(['customer_id' => $customer->id, 'order_id' => $locked->id, 'type' => 'credit', 'kind' => 'cashback_correction', 'bucket' => 'reward', 'amount' => $increase, 'source_key' => 'order:'.$locked->id.':cashback-increase:'.\Illuminate\Support\Str::uuid(), 'description' => "Cashback adjustment for order {$locked->order_number}"]);
                $awarded += $increase;
                $budget = (int) round($increase * 100);
                $budget -= app(ReferralRewardRecoveryService::class)->recoverAvailable($customer, $budget);
                app(CashbackRecoveryService::class)->recoverAvailable($customer, $budget);
            }
            app(CashbackRecoveryService::class)->setTarget($customer, $locked->id, (int) round(max(0, $awarded - $wanted) * 100));
            return true;
        }, 3);
    }

    public function reviewApproved(Review $review): void
    {
        $review->loadMissing('customer', 'orderItem.order');
        $rewards = $this->rewards();
        app(WalletLedgerService::class)->reviewReward($review->customer, $review, $rewards['review_enabled'] ? $rewards['review_amount'] : 0);
    }

    /** The console setting may override the deliberately modest defaults. */
    public function rewards(): array
    {
        $saved = SiteSetting::find('wallet_rewards')?->payload ?? [];
        return [
            // Missing flags deliberately mean enabled, preserving the existing
            // behaviour for installations created before this setting existed.
            'cashback_enabled' => array_key_exists('cashback_enabled', $saved) ? (bool) $saved['cashback_enabled'] : self::DEFAULTS['cashback_enabled'],
            'cashback_percent' => max(0, min(100, (float) ($saved['cashback_percent'] ?? self::DEFAULTS['cashback_percent']))),
            'cashback_min_order' => max(0, (float) ($saved['cashback_min_order'] ?? self::DEFAULTS['cashback_min_order'])),
            'cashback_max_amount' => max(0, (float) ($saved['cashback_max_amount'] ?? self::DEFAULTS['cashback_max_amount'])),
            'review_enabled' => array_key_exists('review_enabled', $saved) ? (bool) $saved['review_enabled'] : self::DEFAULTS['review_enabled'],
            'review_amount' => max(0, (float) ($saved['review_amount'] ?? self::DEFAULTS['review_amount'])),
            'referral_enabled' => array_key_exists('referral_enabled', $saved) ? (bool) $saved['referral_enabled'] : self::DEFAULTS['referral_enabled'],
            'referral_amount' => max(0, (float) ($saved['referral_amount'] ?? self::DEFAULTS['referral_amount'])),
        ];
    }
}
