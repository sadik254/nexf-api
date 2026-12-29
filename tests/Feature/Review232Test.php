<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Services\WalletBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Review232Test extends TestCase
{
    use RefreshDatabase;

    public function test_cancelling_remaining_parcel_does_not_cancel_a_partially_delivered_order(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'r16-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'R16-ORDER', 'status' => 'confirmed', 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $kept = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'R16-KEPT', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 500, 'shipping_charge' => 0, 'delivery_result' => 'partial', 'collected_amount' => 300]);
        $other = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'R16-OTHER', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'confirmed', 'subtotal' => 500, 'shipping_charge' => 0]);
        foreach ([[$kept, 'delivered'], [$other, 'confirmed']] as [$group, $status]) OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => $status]);
        $this->mock(\App\Services\OrderNotificationService::class)->shouldNotReceive('cancelled');
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/cancel")->assertOk()->assertJsonPath('order.status', 'delivered');
        $this->assertNull($order->fresh()->cancelled_at);
        $this->assertNull($order->fresh()->cancelled_by);
    }

    public function test_already_cancelled_refunded_parcel_does_not_block_cancelling_the_rest(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'r17-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'R17-ORDER', 'status' => 'confirmed', 'refunded_at' => now(), 'refunded_amount' => 500, 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $done = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'R17-DONE', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'cancelled', 'cancelled_by' => 'seller', 'subtotal' => 500, 'shipping_charge' => 0]);
        $other = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'R17-OTHER', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'confirmed', 'subtotal' => 500, 'shipping_charge' => 0]);
        foreach ([[$done, 'cancelled'], [$other, 'confirmed']] as [$group, $status]) OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => $status]);
        $order->refundParcels()->create(['store_group_id' => $done->id, 'amount' => 500]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/cancel")->assertOk();
        $this->assertSame('seller', $done->fresh()->cancelled_by);
        $this->assertSame('cancelled', $other->fresh()->status);
    }

    public function test_cancelling_remainder_does_not_credit_a_previously_refunded_parcel_twice(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'r17-wallet-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'r17-wallet@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'R17-WALLET', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'confirmed', 'payment_status' => 'paid', 'payment_method_code' => 'bkash', 'paid_amount' => 1000, 'refunded_at' => now(), 'refunded_amount' => 500, 'refunded_to' => 'balance', 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $done = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'R17-WALLET-DONE', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'cancelled', 'cancelled_by' => 'seller', 'subtotal' => 500, 'prepaid_amount' => 500, 'shipping_charge' => 0]);
        $other = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'R17-WALLET-OTHER', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'confirmed', 'subtotal' => 500, 'prepaid_amount' => 500, 'shipping_charge' => 0]);
        foreach ([[$done, 'cancelled'], [$other, 'confirmed']] as [$group, $status]) OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => $status]);
        $order->refundParcels()->create(['store_group_id' => $done->id, 'amount' => 500]);
        \App\Models\CustomerWalletTransaction::create(['customer_id' => $customer->id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'order_refund', 'bucket' => 'withdrawable', 'amount' => 500, 'description' => 'Refund']);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/cancel")->assertOk();
        $this->assertEquals(1000, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_cancelling_remaining_parcel_only_returns_its_prepayment(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'review232@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $buyer = Customer::create(['name' => 'Buyer', 'email' => 'review232-buyer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'REVIEW232', 'customer_id' => $buyer->id, 'refund_ownership_verified' => true, 'status' => 'confirmed', 'payment_method_code' => 'bkash', 'paid_amount' => 1130, 'subtotal' => 1000, 'shipping_charge' => 130, 'total' => 1130, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $first = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'REVIEW232-1', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 130, 'prepaid_amount' => 630, 'delivery_result' => 'not_received', 'cancelled_by' => 'courier']);
        $second = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'REVIEW232-2', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'confirmed', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        foreach ([[$first, 'cancelled'], [$second, 'confirmed']] as [$group, $status]) OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => $status]);
        app(\App\Http\Controllers\OrderController::class)->cancelOrder($order, $admin);
        $this->assertSame('not_received', $first->fresh()->delivery_result);
        $this->assertSame('courier', $first->fresh()->cancelled_by);
        $this->assertEquals(500, app(WalletBalanceService::class)->balance($buyer->id));
    }

    public function test_store_cancelling_remaining_parcel_preserves_prior_courier_result(): void
    {
        $seller = \App\Models\Seller::create(['seller_name' => 'Seller', 'store_name' => 'Store', 'store_slug' => 'review232-store', 'email' => 'review232-seller@example.test', 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
        $buyer = Customer::create(['name' => 'Buyer', 'email' => 'review232-storebuyer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'REVIEW232-STORE', 'customer_id' => $buyer->id, 'refund_ownership_verified' => true, 'status' => 'confirmed', 'payment_status' => 'paid', 'payment_method_code' => 'bkash', 'paid_amount' => 1130, 'subtotal' => 1000, 'shipping_charge' => 130, 'total' => 1130, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $first = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'REVIEW232-STORE-1', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 130, 'prepaid_amount' => 630, 'delivery_result' => 'not_received', 'cancelled_by' => 'courier']);
        $second = OrderStoreGroup::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'number' => 'REVIEW232-STORE-2', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'confirmed', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        foreach ([[$first, 'cancelled'], [$second, 'confirmed']] as [$group, $status]) OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'seller_id' => $group->seller_id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => $status]);
        $this->withToken($seller->createToken('test', ['seller'])->plainTextToken)->postJson("/api/seller/orders/{$order->id}/groups/{$second->id}/cancel")->assertOk();
        $this->assertSame('not_received', $first->fresh()->delivery_result);
        $this->assertSame('courier', $first->fresh()->cancelled_by);
        $this->assertEquals(500, app(WalletBalanceService::class)->balance($buyer->id));
    }

    public function test_unknown_partial_is_excluded_from_store_and_customer_sales_figures(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'review232-sales-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $seller = \App\Models\Seller::create(['seller_name' => 'Seller', 'store_name' => 'Store', 'store_slug' => 'review232-sales', 'email' => 'review232-sales@example.test', 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
        $buyer = Customer::create(['name' => 'Buyer', 'email' => 'review232-sales-buyer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'REVIEW232-SALES', 'customer_id' => $buyer->id, 'status' => 'delivered', 'subtotal' => 500, 'total' => 500, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = OrderStoreGroup::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'number' => 'REVIEW232-SALES-1', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'delivered', 'subtotal' => 500, 'shipping_charge' => 0, 'delivery_result' => 'partial']);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'seller_id' => $seller->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'delivered']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $today = now()->format('Y-m-d');
        $this->withToken($token)->getJson("/api/admin/sellers?from={$today}&to={$today}")->assertOk()->assertJsonPath('data.0.revenue', 0)->assertJsonPath('data.0.revenue_daily.0.amount', 0);
        $this->withToken($token)->getJson('/api/admin/customers?search=review232-sales-buyer@example.test')->assertOk()->assertJsonPath('data.0.total_spent', 0);
        $group->update(['collected_amount' => 300]);
        $this->withToken($token)->getJson("/api/admin/sellers?from={$today}&to={$today}")->assertOk()->assertJsonPath('data.0.revenue', 300)->assertJsonPath('data.0.revenue_daily.0.amount', 300);
        $this->withToken($token)->getJson('/api/admin/customers?search=review232-sales-buyer@example.test')->assertOk()->assertJsonPath('data.0.total_spent', 300);
    }

    public function test_store_can_fulfil_its_parcel_when_another_parcel_was_refunded(): void
    {
        $seller = \App\Models\Seller::create(['seller_name' => 'Seller', 'store_name' => 'Store', 'store_slug' => 'review232-fulfil', 'email' => 'review232-fulfil@example.test', 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
        $order = Order::create(['order_number' => 'REVIEW232-FULFIL', 'status' => 'confirmed', 'refunded_at' => now(), 'refunded_amount' => 100, 'subtotal' => 1000, 'total' => 1000, 'manual_ship' => true, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $refunded = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'REVIEW232-FULFIL-1', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'delivery_result' => 'not_received']);
        $sellerGroup = OrderStoreGroup::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'number' => 'REVIEW232-FULFIL-2', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'confirmed', 'subtotal' => 500, 'shipping_charge' => 0]);
        foreach ([[$refunded, 'cancelled'], [$sellerGroup, 'confirmed']] as [$group, $status]) OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'seller_id' => $group->seller_id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => $status]);
        $order->refundParcels()->create(['store_group_id' => $refunded->id, 'amount' => 100]);
        $this->withToken($seller->createToken('test', ['seller'])->plainTextToken)->postJson("/api/seller/orders/{$order->id}/groups/{$sellerGroup->id}/fulfillment", ['status' => 'packed'])->assertOk();
        $this->assertSame('packed', $sellerGroup->fresh()->status);
    }

    public function test_admin_status_override_skips_cancelled_refunded_parcel(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'review232-override@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'REVIEW232-OVERRIDE', 'status' => 'confirmed', 'refunded_at' => now(), 'refunded_amount' => 100, 'subtotal' => 1000, 'total' => 1000, 'manual_ship' => true, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $refunded = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'REVIEW232-OVERRIDE-1', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'delivery_result' => 'not_received']);
        $other = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'REVIEW232-OVERRIDE-2', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'confirmed', 'subtotal' => 500, 'shipping_charge' => 0]);
        foreach ([[$refunded, 'cancelled'], [$other, 'confirmed']] as [$group, $status]) OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => $status]);
        $order->refundParcels()->create(['store_group_id' => $refunded->id, 'amount' => 100]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'shipped'])->assertOk();
        $this->assertSame('not_received', $refunded->fresh()->delivery_result);
        $this->assertSame('shipped', $other->fresh()->status);
    }
}
