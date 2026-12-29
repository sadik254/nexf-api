<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Models\OrderStoreGroup;
use App\Models\ReferralRewardRecovery;
use App\Services\ReferralRewardRecoveryService;
use App\Services\WalletBalanceService;
use App\Services\WalletLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ReferralRewardRecoveryTest extends TestCase
{
    use RefreshDatabase;

    public function test_new_referral_reward_recovers_a_spent_previous_reward(): void
    {
        \App\Models\SiteSetting::create(['key' => 'wallet_rewards', 'payload' => ['cashback_enabled' => false, 'referral_enabled' => true, 'referral_amount' => 50]]);
        $referrer = Customer::create(['name' => 'Referrer', 'email' => 'spent-next-referrer@example.test', 'password' => 'password123']);
        $buyer = Customer::create(['name' => 'Buyer', 'email' => 'spent-next-buyer@example.test', 'password' => 'password123', 'referred_by_customer_id' => $referrer->id]);
        $first = Order::create(['order_number' => 'SPENT-FIRST', 'customer_id' => $buyer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $parcel = OrderStoreGroup::create(['order_id' => $first->id, 'number' => 'SPENT-FIRST-1', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 100, 'shipping_charge' => 0]);
        app(\App\Services\WalletRewardService::class)->orderDelivered($first);
        CustomerWalletTransaction::create(['customer_id' => $referrer->id, 'type' => 'debit', 'kind' => 'spend', 'bucket' => 'reward', 'amount' => 50, 'description' => 'Spent']);
        $first->update(['status' => 'cancelled']); $parcel->update(['status' => 'cancelled', 'delivery_result' => 'not_received']);
        app(ReferralRewardRecoveryService::class)->reconcile($first);
        $next = Order::create(['order_number' => 'SPENT-NEXT', 'customer_id' => $buyer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        app(\App\Services\WalletRewardService::class)->orderDelivered($next);
        $this->assertSame(2, CustomerWalletTransaction::where('customer_id', $referrer->id)->where('kind', 'referral_reward')->count());
        $this->assertEquals(50, ReferralRewardRecovery::where('order_id', $first->id)->value('recovered_reward'));
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($referrer->id));
    }

    public function test_referral_and_cashback_recoveries_share_each_new_reward_once(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'shared-recovery@example.test', 'password' => 'password123']);
        $first = Order::create(['order_number' => 'SHARED-RECOVERY-1', 'customer_id' => $customer->id, 'status' => 'cancelled', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $second = Order::create(['order_number' => 'SHARED-RECOVERY-2', 'customer_id' => $customer->id, 'status' => 'cancelled', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $future = Order::create(['order_number' => 'SHARED-RECOVERY-3', 'customer_id' => $customer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        ReferralRewardRecovery::create(['order_id' => $first->id, 'customer_id' => $customer->id, 'target_amount' => 50]);
        \Illuminate\Support\Facades\DB::table('cashback_recoveries')->insert(['order_id' => $second->id, 'customer_id' => $customer->id, 'target_amount' => 50, 'created_at' => now(), 'updated_at' => now()]);
        app(WalletLedgerService::class)->cashback($customer, $future, 50);
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($customer->id));
        $this->assertEquals(50, ReferralRewardRecovery::where('order_id', $first->id)->value('recovered_reward'));
        $this->assertEquals(0, \Illuminate\Support\Facades\DB::table('cashback_recoveries')->where('order_id', $second->id)->value('recovered_reward'));
    }

    public function test_only_one_referral_reward_when_second_order_is_delivered_first(): void
    {
        \App\Models\SiteSetting::create(['key' => 'wallet_rewards', 'payload' => ['cashback_enabled' => false, 'referral_enabled' => true, 'referral_amount' => 50]]);
        $referrer = Customer::create(['name' => 'Referrer', 'email' => 'outoforder-referrer@example.test', 'password' => 'password123']);
        $buyer = Customer::create(['name' => 'Buyer', 'email' => 'outoforder-buyer@example.test', 'password' => 'password123', 'referred_by_customer_id' => $referrer->id]);
        $first = Order::create(['order_number' => 'REF-FIRST', 'customer_id' => $buyer->id, 'status' => 'shipped', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $second = Order::create(['order_number' => 'REF-SECOND', 'customer_id' => $buyer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $service = app(\App\Services\WalletRewardService::class);
        $service->orderDelivered($second);
        $first->update(['status' => 'delivered']);
        $service->orderDelivered($first);
        $this->assertSame(1, CustomerWalletTransaction::where('customer_id', $referrer->id)->where('kind', 'referral_reward')->count());
        $this->assertEquals(50, app(WalletBalanceService::class)->balance($referrer->id));
    }

    public function test_later_delivered_order_can_earn_referral_after_first_is_not_received(): void
    {
        \App\Models\SiteSetting::create(['key' => 'wallet_rewards', 'payload' => ['cashback_enabled' => false, 'referral_enabled' => true, 'referral_amount' => 50]]);
        $referrer = Customer::create(['name' => 'Referrer', 'email' => 'again-referrer@example.test', 'password' => 'password123']);
        $buyer = Customer::create(['name' => 'Buyer', 'email' => 'again-buyer@example.test', 'password' => 'password123', 'referred_by_customer_id' => $referrer->id]);
        $first = Order::create(['order_number' => 'AGAIN-FIRST', 'customer_id' => $buyer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = OrderStoreGroup::create(['order_id' => $first->id, 'number' => 'AGAIN-FIRST-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 100, 'shipping_charge' => 0]);
        $rewards = app(\App\Services\WalletRewardService::class);
        $rewards->orderDelivered($first);
        $first->update(['status' => 'cancelled']);
        $group->update(['delivery_result' => 'not_received', 'status' => 'cancelled']);
        app(ReferralRewardRecoveryService::class)->reconcile($first);
        $later = Order::create(['order_number' => 'AGAIN-SECOND', 'customer_id' => $buyer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $rewards->orderDelivered($later);
        $rewards->orderDelivered($later);
        $this->assertSame(2, CustomerWalletTransaction::where('customer_id', $referrer->id)->where('kind', 'referral_reward')->count());
        $this->assertEquals(50, app(WalletBalanceService::class)->balance($referrer->id));
        $first->update(['status' => 'delivered']);
        $group->update(['delivery_result' => null, 'status' => 'delivered']);
        app(ReferralRewardRecoveryService::class)->reconcile($first);
        $this->assertEquals(50, app(WalletBalanceService::class)->balance($referrer->id));
    }

    public function test_spent_referral_reward_is_recovered_from_available_balance_and_future_rewards(): void
    {
        $referrer = Customer::create(['name' => 'Referrer', 'email' => 'referrer-recovery@example.test', 'password' => 'password123']);
        $buyer = Customer::create(['name' => 'Buyer', 'email' => 'buyer-recovery@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'RECOVERY-ORDER', 'customer_id' => $buyer->id, 'status' => 'cancelled', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'RECOVERY-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 100, 'shipping_charge' => 0, 'delivery_result' => 'not_received']);
        CustomerWalletTransaction::create(['customer_id' => $referrer->id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'referral_reward', 'bucket' => 'reward', 'amount' => 50, 'source_key' => 'referral-original', 'description' => 'Referral reward']);
        CustomerWalletTransaction::create(['customer_id' => $referrer->id, 'type' => 'debit', 'kind' => 'spend', 'bucket' => 'reward', 'amount' => 30, 'description' => 'Spent']);
        $service = app(ReferralRewardRecoveryService::class);
        $service->reconcile($order);
        $service->reconcile($order);
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($referrer->id));
        $recovery = ReferralRewardRecovery::where('order_id', $order->id)->firstOrFail();
        $this->assertEquals(50, $recovery->target_amount);
        $this->assertEquals(20, $recovery->recovered_reward);

        $later = Order::create(['order_number' => 'LATER-REWARD', 'customer_id' => $referrer->id, 'status' => 'delivered', 'subtotal' => 250, 'total' => 250, 'shipping_name' => 'Referrer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        app(WalletLedgerService::class)->cashback($referrer, $later, 25);
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($referrer->id));
        $this->assertEquals(45, $recovery->fresh()->recovered_reward);
        CustomerWalletTransaction::create(['customer_id' => $referrer->id, 'type' => 'credit', 'kind' => 'refund', 'bucket' => 'withdrawable', 'amount' => 100, 'description' => 'Refund']);
        $this->assertEquals(100, app(WalletBalanceService::class)->balance($referrer->id));
        $service->reconcile($order);
        $this->assertEquals(100, app(WalletBalanceService::class)->balance($referrer->id));
        $this->assertEquals(45, $recovery->fresh()->recovered_reward);

        $order->update(['status' => 'delivered']);
        $group->update(['delivery_result' => null, 'status' => 'delivered']);
        $service->reconcile($order);
        $service->reconcile($order);
        $this->assertEquals(145, app(WalletBalanceService::class)->balance($referrer->id));
        $this->assertEquals(0, $recovery->fresh()->target_amount);
    }

    public function test_recovery_nets_available_buckets_and_never_makes_the_balance_negative(): void
    {
        $referrer = Customer::create(['name' => 'Referrer', 'email' => 'mixed-recovery@example.test', 'password' => 'password123']);
        $buyer = Customer::create(['name' => 'Buyer', 'email' => 'mixed-buyer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'MIXED-RECOVERY', 'customer_id' => $buyer->id, 'status' => 'cancelled', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'MIXED-RECOVERY-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 100, 'shipping_charge' => 0, 'delivery_result' => 'not_received']);
        CustomerWalletTransaction::create(['customer_id' => $referrer->id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'referral_reward', 'bucket' => 'reward', 'amount' => 50, 'description' => 'Referral']);
        CustomerWalletTransaction::create(['customer_id' => $referrer->id, 'type' => 'debit', 'kind' => 'spend', 'bucket' => 'reward', 'amount' => 40, 'description' => 'Spent']);
        CustomerWalletTransaction::create(['customer_id' => $referrer->id, 'type' => 'credit', 'kind' => 'refund', 'bucket' => 'withdrawable', 'amount' => 30, 'description' => 'Refund']);
        app(ReferralRewardRecoveryService::class)->reconcile($order);
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($referrer->id));
        $recovery = ReferralRewardRecovery::where('order_id', $order->id)->firstOrFail();
        $this->assertEquals(10, $recovery->recovered_reward);
        $this->assertEquals(30, $recovery->recovered_withdrawable);
    }

    public function test_courier_not_received_starts_referral_recovery_automatically(): void
    {
        config(['services.steadfast.webhook_token' => 'recovery-token']);
        \App\Models\SiteSetting::create(['key' => 'wallet_rewards', 'payload' => ['cashback_enabled' => false, 'referral_enabled' => true, 'referral_amount' => 50]]);
        $referrer = Customer::create(['name' => 'Referrer', 'email' => 'webhook-referrer@example.test', 'password' => 'password123']);
        $buyer = Customer::create(['name' => 'Buyer', 'email' => 'webhook-buyer@example.test', 'password' => 'password123', 'referred_by_customer_id' => $referrer->id]);
        $order = Order::create(['order_number' => 'REFERRAL-WEBHOOK', 'customer_id' => $buyer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'REFERRAL-WEBHOOK-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 100, 'shipping_charge' => 0, 'courier_invoice' => 'REFERRAL-WEBHOOK-NEXF', 'courier_consignment_id' => 'REF-CONS']);
        \App\Models\OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'delivered']);
        app(\App\Services\WalletRewardService::class)->orderDelivered($order->fresh());
        CustomerWalletTransaction::create(['customer_id' => $referrer->id, 'type' => 'debit', 'kind' => 'spend', 'bucket' => 'reward', 'amount' => 30, 'description' => 'Spent']);
        $this->withHeader('Authorization', 'Bearer recovery-token')->postJson('/api/webhooks/steadfast', ['notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => 'REF-CONS', 'status' => 'cancelled'])->assertOk();
        $this->assertSame('cancelled', $order->fresh()->status);
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($referrer->id));
        $this->assertEquals(20, ReferralRewardRecovery::where('order_id', $order->id)->value('recovered_reward'));
    }
}
