<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\OrderStoreGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TransactionActorBackfillTest extends TestCase
{
    use RefreshDatabase;

    public function test_backfill_only_uses_matching_current_values_and_timestamps(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'actor-history@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'ACTOR-HISTORY', 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'ACTOR-HISTORY-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 100, 'shipping_charge' => 0, 'collected_amount' => 100]);
        $time = now()->subHour()->startOfSecond();
        \DB::table('order_store_groups')->where('id', $group->id)->update(['updated_at' => $time]);
        AuditLog::create(['actor_type' => 'admin', 'actor_id' => $admin->id, 'action' => 'order.delivery_result_updated', 'path' => "api/admin/orders/{$order->id}/groups/{$group->id}/delivery-result", 'changes' => [['label' => 'Collected amount', 'from' => null, 'to' => '৳100.00']], 'created_at' => $time]);
        $migration = require database_path('migrations/2027_01_01_000001_add_transaction_actors.php');
        $migration->backfill();
        $this->assertSame($admin->id, (int) $group->fresh()->collected_by_id);
        $this->assertSame('admin', $group->fresh()->collected_by_type);
        $group->refresh()->update(['collected_amount' => null]);
        $this->assertNull($group->fresh()->collected_by_id);
        $this->assertNull($group->fresh()->collected_at);
    }

    public function test_backfill_finds_latest_refund_even_after_an_unrelated_order_edit(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'refund-history@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'REFUND-ACTOR-HISTORY', 'status' => 'cancelled', 'subtotal' => 100, 'total' => 100, 'refunded_at' => now()->subDay(), 'refunded_amount' => 50, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        AuditLog::create(['actor_type' => 'admin', 'actor_id' => $admin->id, 'action' => 'order.refunded', 'path' => "api/admin/orders/{$order->id}/refunded", 'changes' => [['label' => 'Refund amount', 'from' => null, 'to' => '50.00']], 'created_at' => now()->subDay()]);
        $migration = require database_path('migrations/2027_01_01_000001_add_transaction_actors.php');
        $migration->backfill();
        $this->assertSame($admin->id, (int) $order->fresh()->refunded_by_admin_id);
    }
}
