<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Seller;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderCustomerHistoryTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_with_unreceived_and_shipped_parcels_is_pending(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'pending-mixed@example.test', 'phone' => '01700000000', 'password' => 'password123']);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'pending-mixed-admin@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $order = $this->order('PENDING-MIXED', $customer->id, '01700000000', 'shipped');
        \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'PENDING-MIXED-FAILED', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 100, 'shipping_charge' => 0, 'delivery_result' => 'not_received']);
        $this->withToken($admin->createToken('admin', ['admin'])->plainTextToken)->getJson("/api/admin/orders/{$order->id}")->assertOk()->assertJsonPath('customer_history.pending', 1)->assertJsonPath('customer_history.failed', 0);
    }

    public function test_order_with_delivered_and_not_received_parcels_is_not_a_failed_order(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'mixed-history@example.test', 'phone' => '01700000000', 'password' => 'password123']);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'mixed-history-admin@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $order = $this->order('MIXED-HISTORY', $customer->id, '01700000000', 'delivered');
        \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'MIXED-FAILED', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 100, 'shipping_charge' => 0, 'delivery_result' => 'not_received']);
        $token = $admin->createToken('admin', ['admin'])->plainTextToken;
        $this->withToken($token)->getJson("/api/admin/orders/{$order->id}")->assertOk()->assertJsonPath('customer_history.received', 1)->assertJsonPath('customer_history.failed', 0);
        $this->withToken($token)->getJson('/api/admin/customers?search=mixed-history@example.test')->assertOk()->assertJsonPath('data.0.received_orders_count', 1)->assertJsonPath('data.0.failed_orders_count', 0);
    }

    public function test_order_details_return_platform_wide_customer_history_without_exchange_orders(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'history@example.test', 'phone' => '01700000000', 'password' => 'password123']);
        $seller = Seller::create(['seller_name' => 'Store', 'store_name' => 'Store', 'store_slug' => 'history-store', 'email' => 'store-history@example.test', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'history-admin@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $subject = $this->order('HISTORY-1', $customer->id, '01700000000', 'pending');
        OrderItem::create(['order_id' => $subject->id, 'seller_id' => $seller->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'fulfillment_status' => 'pending']);
        $this->order('HISTORY-2', $customer->id, '01800000000', 'delivered');
        $this->order('HISTORY-3', null, '+8801700000000', 'cancelled');
        $failed = $this->order('HISTORY-4', null, '01700000000', 'cancelled');
        \App\Models\OrderStoreGroup::create(['order_id' => $failed->id, 'number' => 'HISTORY-4-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 100, 'shipping_charge' => 0, 'delivery_result' => 'not_received']);
        $this->order('HISTORY-X', $customer->id, '01700000000', 'delivered', 'EXCHANGE-1');

        $expected = ['orders' => 4, 'received' => 1, 'failed' => 1, 'pending' => 1];
        $adminToken = $admin->createToken('admin', ['admin'])->plainTextToken;
        $this->withToken($adminToken)->getJson("/api/admin/orders/{$subject->id}")->assertOk()->assertJsonPath('customer_history', $expected);
        $sellerToken = $seller->createToken('seller', ['seller'])->plainTextToken;
        $this->withToken($sellerToken)->getJson("/api/seller/orders/{$subject->id}")->assertOk()->assertJsonPath('customer_history', $expected);
    }

    public function test_order_items_return_their_own_store_identity_not_the_parcel_label(): void
    {
        Store::create(['setup_key' => Store::PRIMARY_KEY, 'name' => 'NEXF Lifestyle']);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'line-store@example.test', 'phone' => '01700000001', 'password' => 'password123']);
        $seller = Seller::create(['seller_name' => 'Store', 'store_name' => 'Aarish', 'store_slug' => 'aarish', 'email' => 'aarish@example.test', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $order = $this->order('LINE-STORES-1', $customer->id, '01700000001', 'pending');
        OrderItem::create(['order_id' => $order->id, 'product_name' => 'House item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'fulfillment_status' => 'pending']);
        OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'product_name' => 'Seller item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'fulfillment_status' => 'pending']);

        $token = $customer->createToken('customer', ['customer:basic'])->plainTextToken;
        $this->withToken($token)->getJson("/api/customers/orders/{$order->id}")
            ->assertOk()
            ->assertJsonFragment(['product_name' => 'House item', 'store_name' => 'NEXF Lifestyle', 'store_slug' => 'admin'])
            ->assertJsonFragment(['product_name' => 'Seller item', 'store_name' => 'Aarish', 'store_slug' => 'aarish']);
    }

    private function order(string $number, ?int $customerId, string $phone, string $status, ?string $exchangeFor = null): Order
    {
        return Order::create(['order_number' => $number, 'customer_id' => $customerId, 'exchange_for' => $exchangeFor, 'status' => $status, 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => $phone, 'shipping_address' => 'Dhaka']);
    }
}
