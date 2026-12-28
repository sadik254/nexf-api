<?php
namespace Tests\Feature;

use App\Http\Controllers\OrderController;
use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Review;
use App\Models\SiteSetting;
use App\Services\WalletRewardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletRewardTest extends TestCase
{
    use RefreshDatabase;

    public function test_refund_for_not_received_parcel_does_not_reduce_another_parcels_cashback(): void
    {
        SiteSetting::create(['key' => 'wallet_rewards', 'payload' => ['cashback_enabled' => true, 'cashback_percent' => 10, 'referral_enabled' => false]]);
        $customer = $this->customer('allocated-cashback@example.test');
        $order = $this->order($customer, 'ALLOCATED-CASHBACK', 'delivered');
        $order->update(['subtotal' => 1000, 'total' => 1000, 'refunded_amount' => 100]);
        $failed = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'ALLOCATED-FAILED', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'delivery_result' => 'not_received']);
        $partial = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'ALLOCATED-PARTIAL', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 500, 'shipping_charge' => 0, 'delivery_result' => 'partial', 'collected_amount' => 300]);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $partial->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'delivered']);
        $order->refundParcels()->create(['store_group_id' => $failed->id, 'amount' => 100]);
        app(WalletRewardService::class)->orderDelivered($order->fresh());
        $this->assertEquals(30, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
    }

    public function test_spent_cashback_is_adjusted_when_partial_collection_changes(): void
    {
        SiteSetting::create(['key' => 'wallet_rewards', 'payload' => ['cashback_enabled' => true, 'cashback_percent' => 10, 'referral_enabled' => false]]);
        $customer = $this->customer('partial-reward@example.test');
        $order = $this->order($customer, 'PARTIAL-REWARD', 'delivered');
        $order->update(['subtotal' => 1000, 'total' => 1000]);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'PARTIAL-REWARD-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 1000, 'shipping_charge' => 0, 'delivery_result' => 'partial', 'collected_amount' => 700]);
        $rewards = app(WalletRewardService::class);
        $rewards->orderDelivered($order->fresh());
        $this->assertEquals(70, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'spend', 'bucket' => 'reward', 'amount' => 70, 'description' => 'Spent']);
        SiteSetting::find('wallet_rewards')->update(['payload' => ['cashback_enabled' => true, 'cashback_percent' => 1]]);
        $group->update(['collected_amount' => 400]);
        $rewards->orderDelivered($order->fresh());
        $rewards->orderDelivered($order->fresh());
        $this->assertEquals(0, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
        $this->assertEquals(30, \Illuminate\Support\Facades\DB::table('cashback_recoveries')->where('order_id', $order->id)->value('target_amount'));
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'credit', 'kind' => 'refund', 'bucket' => 'withdrawable', 'amount' => 10, 'description' => 'Refund']);
        $rewards->orderDelivered($order->fresh());
        $this->assertEquals(10, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
        $future = $this->order($customer, 'FUTURE-REWARD', 'delivered');
        app(\App\Services\WalletLedgerService::class)->cashback($customer, $future, 20);
        $this->assertEquals(10, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
        $group->update(['collected_amount' => 700]);
        $rewards->orderDelivered($order->fresh());
        $this->assertEquals(30, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
    }

    public function test_delivery_awards_cashback_and_first_referral_reward_once(): void
    {
        $referrer = $this->customer('referrer@example.test');
        $customer = $this->customer('referred@example.test', $referrer->id);
        $order = $this->order($customer, 'REWARD-1', 'delivered');
        app(WalletRewardService::class)->orderDelivered($order);
        app(WalletRewardService::class)->orderDelivered($order);

        $this->assertDatabaseHas('customer_wallet_transactions', ['customer_id'=>$customer->id, 'kind'=>'cashback', 'amount'=>2]);
        $this->assertDatabaseHas('customer_wallet_transactions', ['customer_id'=>$referrer->id, 'kind'=>'referral_reward', 'amount'=>50]);
        $this->assertSame(2, CustomerWalletTransaction::count());
    }

    public function test_approved_review_awards_once(): void
    {
        $customer = $this->customer('reviewer@example.test');
        $order = $this->order($customer, 'REWARD-2', 'delivered');
        $category = ProductCategory::create(['name'=>'Category','slug'=>'reward-category']);
        $product = Product::create(['category_id'=>$category->id,'name'=>'Product','slug'=>'reward-product','product_type'=>'simple','status'=>'active','default_selling_price'=>100]);
        $item = OrderItem::create(['order_id'=>$order->id,'product_id'=>$product->id,'product_name'=>'Product','quantity'=>1,'unit_selling_price'=>100,'unit_buying_price'=>50,'line_subtotal'=>100,'line_cost'=>50,'line_profit'=>50,'fulfillment_status'=>'delivered']);
        $review = Review::create(['product_id'=>$product->id,'customer_id'=>$customer->id,'order_item_id'=>$item->id,'rating'=>5,'status'=>'approved']);
        app(WalletRewardService::class)->reviewApproved($review);
        app(WalletRewardService::class)->reviewApproved($review);
        $this->assertDatabaseHas('customer_wallet_transactions', ['customer_id'=>$customer->id, 'kind'=>'review_reward', 'amount'=>20]);
        $this->assertSame(1, CustomerWalletTransaction::count());
    }

    public function test_disabled_rewards_do_not_create_new_credits(): void
    {
        SiteSetting::create(['key' => 'wallet_rewards', 'payload' => [
            'cashback_enabled' => false, 'cashback_percent' => 25,
            'review_enabled' => false, 'review_amount' => 100,
            'referral_enabled' => false, 'referral_amount' => 100,
        ]]);
        $referrer = $this->customer('disabled-referrer@example.test');
        $customer = $this->customer('disabled@example.test', $referrer->id);
        app(WalletRewardService::class)->orderDelivered($this->order($customer, 'REWARD-DISABLED', 'delivered'));

        $this->assertSame(0, CustomerWalletTransaction::count());
    }

    public function test_cashback_respects_the_minimum_order_and_per_order_cap(): void
    {
        SiteSetting::create(['key' => 'wallet_rewards', 'payload' => [
            'cashback_enabled' => true, 'cashback_percent' => 10,
            'cashback_min_order' => 50, 'cashback_max_amount' => 12,
        ]]);
        $customer = $this->customer('cashback-limits@example.test');
        $belowMinimum = $this->order($customer, 'REWARD-MIN', 'delivered');
        $belowMinimum->update(['total' => 49]);
        $capped = $this->order($customer, 'REWARD-CAP', 'delivered');
        $capped->update(['total' => 200]);

        app(WalletRewardService::class)->orderDelivered($belowMinimum->fresh());
        app(WalletRewardService::class)->orderDelivered($capped->fresh());

        $this->assertDatabaseMissing('customer_wallet_transactions', ['order_id' => $belowMinimum->id, 'kind' => 'cashback']);
        $this->assertDatabaseHas('customer_wallet_transactions', ['order_id' => $capped->id, 'kind' => 'cashback', 'amount' => 12]);
    }

    private function customer(string $email, ?int $referrerId=null): Customer { return Customer::create(['name'=>'Customer','email'=>$email,'password'=>'password123','email_verified_at'=>now(),'referred_by_customer_id'=>$referrerId]); }
    private function order(Customer $customer,string $number,string $status): Order { return Order::create(['order_number'=>$number,'customer_id'=>$customer->id,'status'=>$status,'payment_status'=>'paid','subtotal'=>100,'total'=>100,'shipping_charge'=>0,'shipping_name'=>'Customer','shipping_phone'=>'01712345678','shipping_address'=>'Dhaka']); }
}
