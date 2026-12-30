<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Models\ShippingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualDeliveryResultTest extends TestCase
{
    use RefreshDatabase;

    public function test_entering_collection_keeps_existing_courier_cancellation_date(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'old-cancelled@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $at = now()->subDays(10)->startOfSecond();
        $order = Order::create(['order_number' => 'OLD-CANCELLED', 'status' => 'cancelled', 'cancelled_by' => 'courier', 'cancelled_at' => $at, 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'OLD-CANCELLED-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 100, 'shipping_charge' => 0, 'cod_amount' => 100, 'delivery_result' => 'not_received', 'delivery_result_at' => $at, 'courier_status' => 'cancelled', 'cancelled_by' => 'courier', 'cancelled_at' => $at]);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'cancelled']);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/groups/{$group->id}/delivery-result", ['collected_amount' => 0])->assertOk();
        $this->assertSame($at->toISOString(), $order->fresh()->cancelled_at->toISOString());
        $this->assertSame($at->toISOString(), $group->fresh()->cancelled_at->toISOString());
    }

    public function test_store_can_enter_its_parcel_amount_once(): void
    {
        $seller = \App\Models\Seller::create(['seller_name' => 'Seller', 'email' => 'result-seller@example.test', 'store_name' => 'Store', 'store_slug' => 'result-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $other = \App\Models\Seller::create(['seller_name' => 'Other', 'email' => 'result-other@example.test', 'store_name' => 'Other', 'store_slug' => 'result-other', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $order = Order::create(['order_number' => 'SELLER-RESULT', 'status' => 'delivered', 'subtotal' => 500, 'total' => 500, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = OrderStoreGroup::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'ships_by' => 'seller', 'status' => 'delivered', 'number' => 'SELLER-RESULT-STORE', 'store_name' => 'Store', 'subtotal' => 500, 'shipping_charge' => 0, 'cod_amount' => 500, 'courier_status' => 'partial_delivered', 'delivery_result' => 'partial']);
        OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'delivered']);
        $url = "/api/seller/orders/{$order->id}/groups/{$group->id}/delivery-result";
        $this->withToken($other->createToken('test', ['seller'])->plainTextToken)->postJson($url, ['collected_amount' => 300])->assertNotFound();
        $staff = \App\Models\SellerStaff::create(['seller_id' => $seller->id, 'name' => 'Store staff', 'email' => 'result-staff@example.test', 'password' => 'password123', 'status' => 'active']);
        $token = $staff->createToken('test', ['seller:basic'])->plainTextToken;
        $this->withToken($token)->postJson($url, ['collected_amount' => 300])->assertOk()->assertJsonPath('order.id', $order->id);
        $this->withToken($token)->postJson($url, ['collected_amount' => 200])->assertUnprocessable()->assertJsonValidationErrors('collected_amount');
        $this->assertEquals(300, $group->fresh()->collected_amount);
        $this->assertDatabaseHas('audit_logs', ['actor_type' => 'seller_staff', 'actor_id' => $staff->id, 'action' => 'order.delivery_result_updated']);
    }

    public function test_refunded_multi_parcel_order_allows_result_change_when_overall_status_stays_same(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'multi-result@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        ShippingMethod::create(['name' => 'Highest', 'code' => 'multi-highest', 'charge' => 130, 'currency' => 'BDT', 'is_active' => true]);
        $order = Order::create(['order_number' => 'MULTI-RESULT', 'status' => 'shipped', 'refunded_at' => now(), 'refunded_amount' => 100, 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $first = OrderStoreGroup::create(['order_id' => $order->id, 'ships_by' => 'nexf', 'status' => 'delivered', 'number' => 'MULTI-RESULT-1', 'store_name' => 'House', 'subtotal' => 500, 'shipping_charge' => 0, 'cod_amount' => 500, 'courier_status' => 'partial_delivered', 'delivery_result' => 'partial', 'collected_amount' => 400]);
        $second = OrderStoreGroup::create(['order_id' => $order->id, 'ships_by' => 'seller', 'status' => 'shipped', 'number' => 'MULTI-RESULT-2', 'store_name' => 'Store', 'subtotal' => 500, 'shipping_charge' => 0]);
        foreach ([[$first, 'delivered'], [$second, 'shipped']] as [$group, $status]) OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => $status]);
        $url = "/api/admin/orders/{$order->id}/groups/{$first->id}/delivery-result";
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson($url, ['collected_amount' => 130])->assertOk()->assertJsonPath('order.status', 'shipped');
        $this->assertSame('not_received', $first->fresh()->delivery_result);
    }

    public function test_manual_amount_reclassifies_partial_and_does_not_revive_a_staff_cancelled_line(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'delivery-result@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        ShippingMethod::create(['name' => 'Highest', 'code' => 'highest', 'charge' => 130, 'currency' => 'BDT', 'is_active' => true]);
        $order = Order::create(['order_number' => 'PARTIAL-TEST', 'status' => 'shipped', 'payment_status' => 'unpaid', 'subtotal' => 730, 'total' => 730, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = OrderStoreGroup::create(['order_id' => $order->id, 'ships_by' => 'nexf', 'status' => 'shipped', 'number' => 'PARTIAL-TEST-NEXF', 'store_name' => 'House', 'subtotal' => 730, 'shipping_charge' => 0, 'prepaid_amount' => 0, 'cod_amount' => 730, 'courier_status' => 'partial_delivered', 'delivery_result' => 'partial']);
        $item = OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 730, 'unit_buying_price' => 0, 'line_subtotal' => 730, 'line_cost' => 0, 'line_profit' => 730, 'fulfillment_status' => 'shipped', 'delivered_at' => now()->subDays(10)]);
        $deliveryDate = $item->delivered_at->toISOString();
        $cancelled = OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Cancelled earlier', 'quantity' => 1, 'unit_selling_price' => 0, 'unit_buying_price' => 0, 'line_subtotal' => 0, 'line_cost' => 0, 'line_profit' => 0, 'fulfillment_status' => 'cancelled']);
        $url = "/api/admin/orders/{$order->id}/groups/{$group->id}/delivery-result";
        $staff = Admin::create(['name' => 'Staff', 'email' => 'delivery-result-staff@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $this->withToken($staff->createToken('test', ['admin'])->plainTextToken)->postJson($url, ['collected_amount' => 130])->assertForbidden();
        $this->withToken($token)->postJson($url, ['collected_amount' => 731])->assertUnprocessable()->assertJsonValidationErrors('collected_amount');
        $this->withToken($token)->postJson($url, ['collected_amount' => 730])->assertOk();
        $this->assertSame($deliveryDate, $item->fresh()->delivered_at->toISOString());
        $this->withToken($token)->postJson($url, ['collected_amount' => 130])->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->assertSame('not_received', $group->fresh()->delivery_result);
        $this->assertSame('courier', $order->fresh()->cancelled_by);
        $this->withToken($token)->postJson($url, ['collected_amount' => 730])->assertOk()->assertJsonPath('order.status', 'delivered');
        $this->assertSame('partial', $group->fresh()->delivery_result);
        $this->assertSame('delivered', $item->fresh()->fulfillment_status);
        $this->assertSame('cancelled', $cancelled->fresh()->fulfillment_status);
        $order->update(['refunded_at' => now(), 'refunded_amount' => 500]);
        $order->refundParcels()->create(['store_group_id' => $group->id, 'amount' => 500]);
        $this->withToken($token)->postJson($url, ['collected_amount' => 400])->assertOk();
        $this->assertEquals(400, $group->fresh()->collected_amount);
        $this->withToken($token)->postJson($url, ['collected_amount' => 130])->assertUnprocessable()->assertJsonValidationErrors('status');
    }
}
