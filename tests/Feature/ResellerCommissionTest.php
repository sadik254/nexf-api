<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Reseller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ResellerCommissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_cancelled_parcel_does_not_count_toward_reseller_target_without_courier_result(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'cancelled-units-admin@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $reseller = Reseller::create(['name' => 'Partner', 'email' => 'cancelled-units@example.test', 'password' => 'password123', 'is_active' => true, 'commission_rate' => 10, 'monthly_target' => 3]);
        $order = Order::create(['order_number' => 'CANCELLED-UNITS', 'reseller_id' => $reseller->id, 'status' => 'delivered', 'subtotal' => 500, 'total' => 500, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $delivered = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'CANCELLED-UNITS-1', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 200, 'shipping_charge' => 0]);
        $cancelled = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'CANCELLED-UNITS-2', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'cancelled', 'subtotal' => 300, 'shipping_charge' => 0]);
        foreach ([[$delivered, 2, 'delivered'], [$cancelled, 3, 'cancelled']] as [$group, $quantity, $status]) OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => $quantity, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100 * $quantity, 'line_cost' => 0, 'line_profit' => 100 * $quantity, 'fulfillment_status' => $status]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->getJson('/api/admin/commissions')->assertOk()->assertJsonPath('resellers.0.units_this_month', 2)->assertJsonPath('resellers.0.sales_this_month', 200)->assertJsonPath('resellers.0.commission_earned', 0);
    }

    public function test_partial_delivery_commission_uses_confirmed_item_value(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'partial-reseller-admin@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $reseller = Reseller::create(['name' => 'Partner', 'email' => 'partial-reseller@example.test', 'password' => 'password123', 'is_active' => true, 'commission_rate' => 10, 'monthly_target' => 1]);
        $order = Order::create(['order_number' => 'RES-PARTIAL', 'reseller_id' => $reseller->id, 'status' => 'delivered', 'subtotal' => 900, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'RES-PARTIAL-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 900, 'shipping_charge' => 100, 'delivery_result' => 'partial', 'collected_amount' => 600]);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 900, 'unit_buying_price' => 100, 'line_subtotal' => 900, 'line_cost' => 100, 'line_profit' => 800, 'fulfillment_status' => 'delivered']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($token)->getJson('/api/admin/commissions')->assertOk()->assertJsonPath('resellers.0.units_this_month', 0)->assertJsonPath('resellers.0.potential_commission', 50)->assertJsonPath('resellers.0.commission_earned', 0);
        $full = Order::create(['order_number' => 'RES-FULL', 'reseller_id' => $reseller->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        OrderItem::create(['order_id' => $full->id, 'product_name' => 'Full item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'delivered']);
        $this->withToken($token)->getJson('/api/admin/commissions')->assertOk()->assertJsonPath('resellers.0.units_this_month', 1)->assertJsonPath('resellers.0.commission_earned', 60);
    }

    public function test_suspended_resellers_with_orders_in_the_report_month_are_included(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'commission-owner@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $active = Reseller::create(['name' => 'Active', 'email' => 'commission-active@example.test', 'password' => 'password123', 'is_active' => true, 'commission_rate' => 10, 'monthly_target' => 1]);
        $suspended = Reseller::create(['name' => 'Suspended', 'email' => 'commission-suspended@example.test', 'password' => 'password123', 'is_active' => false, 'commission_rate' => 10, 'monthly_target' => 1]);
        $other = Reseller::create(['name' => 'Other', 'email' => 'commission-other@example.test', 'password' => 'password123', 'is_active' => false, 'commission_rate' => 10, 'monthly_target' => 1]);
        $order = Order::create(['order_number' => 'RES-OLD', 'reseller_id' => $suspended->id, 'status' => 'delivered', 'payment_status' => 'paid', 'subtotal' => 500, 'total' => 500, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $order->forceFill(['created_at' => '2026-10-15 12:00:00'])->save();
        OrderItem::create(['order_id' => $order->id, 'product_name' => 'Shirt', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 100, 'line_subtotal' => 500, 'line_cost' => 100, 'line_profit' => 400]);

        $october = $this->withToken($token)->getJson('/api/admin/commissions?month=2026-10')->assertOk()->assertJsonPath('commission_total', 50)->json('resellers');
        $byId = collect($october)->keyBy('id');
        $this->assertTrue($byId->has($active->id));
        $this->assertSame(50.0, (float) $byId[$suspended->id]['commission_earned']);
        $this->assertFalse($byId->has($other->id));
        $november = collect($this->withToken($token)->getJson('/api/admin/commissions?month=2026-11')->assertOk()->assertJsonPath('commission_total', 0)->json('resellers'))->keyBy('id');
        $this->assertTrue($november->has($active->id));
        $this->assertFalse($november->has($suspended->id));
    }

    public function test_commission_is_zero_below_target_and_applies_to_delivered_attributed_sales(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'reseller-admin@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $resellerId = $this->withToken($token)->postJson('/api/admin/resellers', ['name' => 'Partner', 'email' => 'partner@example.test', 'commission_rate' => 10, 'monthly_target' => 3])->assertCreated()->json('id');
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'reseller-buyer@example.test', 'password' => 'password123', 'reseller_id' => $resellerId]);
        $order = Order::create(['order_number' => 'RES-1', 'customer_id' => $customer->id, 'reseller_id' => $resellerId, 'status' => 'delivered', 'payment_status' => 'paid', 'subtotal' => 220, 'total' => 220, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        OrderItem::create(['order_id' => $order->id, 'product_name' => 'Shirt', 'quantity' => 2, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 200, 'line_cost' => 100, 'line_profit' => 100, 'fulfillment_status' => 'delivered']);
        $this->withToken($token)->getJson('/api/admin/commissions')->assertOk()->assertJsonPath('resellers.0.units_this_month', 2)->assertJsonPath('resellers.0.commission_earned', 0);
        OrderItem::create(['order_id' => $order->id, 'product_name' => 'Socks', 'quantity' => 1, 'unit_selling_price' => 20, 'unit_buying_price' => 10, 'line_subtotal' => 20, 'line_cost' => 10, 'line_profit' => 10, 'fulfillment_status' => 'delivered']);
        $this->withToken($token)->getJson('/api/admin/commissions')->assertOk()->assertJsonPath('resellers.0.units_this_month', 3)->assertJsonPath('resellers.0.commission_earned', 22);
    }

    public function test_reseller_can_sign_in_and_only_read_own_live_month_figures(): void
    {
        $reseller = Reseller::create(['name' => 'Partner', 'email' => 'partner-login@example.test', 'password' => 'password123', 'commission_rate' => 12, 'monthly_target' => 5]);
        $other = Reseller::create(['name' => 'Other', 'email' => 'other-login@example.test', 'password' => 'password123', 'commission_rate' => 8, 'monthly_target' => 2]);

        $response = $this->postJson('/api/resellers/login', ['email' => $reseller->email, 'password' => 'password123'])->assertOk()->assertJsonPath('reseller.id', $reseller->id);
        $token = $response->json('token');
        $this->withToken($token)->getJson('/api/resellers/me')->assertOk()->assertJsonPath('id', $reseller->id)->assertJsonPath('commission_rate', '12.00');
        $month = now()->format('Y-m');
        $this->withToken($token)->getJson("/api/resellers/me/commission-period?from={$month}&to={$month}")
            ->assertOk()->assertJsonPath('months.0.month', $month)->assertJsonPath('months_on_target', 0);
        $this->withToken($token)->getJson('/api/admin/resellers')->assertForbidden();
        $this->postJson('/api/resellers/login', ['email' => $reseller->email, 'password' => 'wrong-password'])->assertUnauthorized();

        $other->update(['is_active' => false]);
        $this->postJson('/api/resellers/login', ['email' => $other->email, 'password' => 'password123'])->assertForbidden();
    }
}
