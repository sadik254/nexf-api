<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class OrderCancellingAdminTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_cancellation_is_visible_to_admins_but_not_customer_or_store_and_is_cleared_on_reopen(): void
    {
        Mail::fake();
        [$admin, $customer, $seller, $order] = $this->fixtures();
        $adminToken = $admin->createToken('admin', ['admin'])->plainTextToken;
        $this->withToken($adminToken)->postJson("/api/admin/orders/{$order->id}/cancel")
            ->assertOk()->assertJsonPath('order.cancelled_by_admin.id', $admin->id)->assertJsonPath('order.cancelled_by_admin.role', 'super_admin');
        $this->assertSame($admin->id, (int) $order->fresh()->cancelled_by_admin_id);
        $this->withToken($adminToken)->getJson('/api/admin/orders')->assertOk()->assertJsonPath('data.0.cancelled_by_admin.name', $admin->name);
        $this->withToken($adminToken)->getJson("/api/admin/orders/{$order->id}")->assertOk()->assertJsonPath('cancelled_by_admin.id', $admin->id);
        $this->withToken($customer->createToken('customer', ['customer:basic'])->plainTextToken)->getJson("/api/customers/orders/{$order->id}")
            ->assertOk()->assertJsonMissingPath('cancelled_by_admin')->assertJsonMissingPath('cancelled_by_admin_id');
        $this->getJson('/api/customers/orders')->assertOk()->assertJsonMissingPath('data.0.cancelled_by_admin')->assertJsonMissingPath('data.0.cancelled_by_admin_id');
        $this->withToken($seller->createToken('seller', ['seller'])->plainTextToken)->getJson("/api/seller/orders/{$order->id}")
            ->assertOk()->assertJsonMissingPath('cancelled_by_admin')->assertJsonMissingPath('cancelled_by_admin_id');
        $this->getJson('/api/seller/orders')->assertOk()->assertJsonMissingPath('data.0.cancelled_by_admin')->assertJsonMissingPath('data.0.cancelled_by_admin_id');
        $this->withToken($adminToken)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])
            ->assertOk()->assertJsonPath('order.cancelled_by_admin', null);
        $this->assertNull($order->fresh()->cancelled_by_admin_id);
    }

    public function test_payment_rejection_records_the_admin_and_other_cancellation_types_clear_it(): void
    {
        Mail::fake();
        [$admin, , , $order] = $this->fixtures();
        $order->update(['status' => 'pending', 'payment_method_code' => 'bkash', 'payment_reference' => 'TXN']);
        $this->withToken($admin->createToken('admin', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/payment/reject")
            ->assertOk()->assertJsonPath('order.cancelled_by_admin.id', $admin->id);
        $order->fresh()->update(['cancelled_by' => 'courier']);
        $this->assertNull($order->fresh()->cancelled_by_admin_id);
    }

    public function test_historical_backfill_requires_a_unique_matching_admin_and_cancellation_time(): void
    {
        [$admin, , , $order] = $this->fixtures();
        $at = now()->startOfSecond();
        $order->update(['status' => 'cancelled', 'cancelled_by' => 'admin', 'cancelled_at' => $at]);
        AuditLog::create(['actor_type' => 'admin', 'actor_id' => $admin->id, 'action' => 'order.cancelled', 'subject_type' => 'order', 'subject_id' => $order->id, 'created_at' => $at->copy()->addSeconds(2)]);
        $migration = require database_path('migrations/2026_12_31_000001_add_order_cancelling_admin.php');
        $migration->backfill();
        $this->assertSame($admin->id, (int) $order->fresh()->cancelled_by_admin_id);

        $other = Admin::create(['name' => 'Other', 'email' => 'cancel-other@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $order->update(['cancelled_by_admin_id' => null]);
        AuditLog::create(['actor_type' => 'admin', 'actor_id' => $other->id, 'action' => 'order.cancelled', 'subject_type' => 'order', 'subject_id' => $order->id, 'created_at' => $at->copy()->addSeconds(3)]);
        $migration->backfill();
        $this->assertNull($order->fresh()->cancelled_by_admin_id);
    }

    public function test_admin_detail_returns_null_for_a_non_admin_cancellation(): void
    {
        [$admin, , , $order] = $this->fixtures();
        $order->update(['status' => 'cancelled', 'cancelled_by' => 'customer', 'cancelled_at' => now()]);
        $this->withToken($admin->createToken('admin', ['admin'])->plainTextToken)->getJson("/api/admin/orders/{$order->id}")
            ->assertOk()->assertJsonPath('cancelled_by_admin', null);
    }

    public function test_customer_cancellation_does_not_record_or_expose_an_admin(): void
    {
        Mail::fake();
        [$admin, $customer, , $order] = $this->fixtures();
        $order->update(['status' => 'pending']);
        $order->items()->update(['fulfillment_status' => 'pending']);
        $order->storeGroups()->update(['status' => 'pending']);
        $this->withToken($customer->createToken('customer', ['customer:basic'])->plainTextToken)
            ->postJson("/api/customers/orders/{$order->id}/cancel")->assertOk()->assertJsonMissingPath('order.cancelled_by_admin');
        $this->assertNull($order->fresh()->cancelled_by_admin_id);
        $this->withToken($admin->createToken('admin', ['admin'])->plainTextToken)->getJson("/api/admin/orders/{$order->id}")
            ->assertOk()->assertJsonPath('cancelled_by_admin', null);
    }

    private function fixtures(): array
    {
        $admin = Admin::create(['name' => 'Arman', 'email' => 'cancel-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'cancel-buyer@example.test', 'password' => 'password123']);
        $seller = Seller::create(['seller_name' => 'Owner', 'store_name' => 'Store', 'store_slug' => 'cancel-store', 'email' => 'cancel-store@example.test', 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
        $order = Order::create(['order_number' => 'CANCEL-ACTOR', 'customer_id' => $customer->id, 'status' => 'shipped', 'payment_method_code' => 'cod', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = OrderStoreGroup::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'number' => 'CANCEL-ACTOR-GROUP', 'ships_by' => 'nexf', 'status' => 'shipped', 'store_name' => 'Store', 'subtotal' => 100, 'shipping_charge' => 0, 'discount_share' => 0]);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'seller_id' => $seller->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'shipped']);
        return [$admin, $customer, $seller, $order];
    }
}
