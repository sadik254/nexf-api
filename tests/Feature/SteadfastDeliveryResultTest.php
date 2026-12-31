<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SteadfastDeliveryResultTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_answer_survives_repeat_webhook_and_clears_when_amount_resets(): void
    {
        [$order, $group] = $this->parcel('KEPT-REPEAT');
        $common = ['notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id];
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'partial_delivered', 'updated_at' => '2026-12-19 12:00:00'])->assertOk();
        $this->assertNull($group->fresh()->kept_items);
        $admin = \App\Models\Admin::create(['name' => 'Admin', 'email' => 'kept-repeat@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/groups/{$group->id}/delivery-result", ['collected_amount' => 150, 'kept_items' => false])->assertOk();
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'partial_delivered', 'updated_at' => '2026-12-20 12:00:00'])->assertOk();
        $this->assertFalse($group->fresh()->kept_items);
        $this->assertEquals(150, $group->fresh()->collected_amount);
        $this->assertSame('not_received', $group->fresh()->delivery_result);
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'delivered', 'updated_at' => '2026-12-21 12:00:00'])->assertOk();
        $this->assertNull($group->fresh()->kept_items);
        $this->assertNull($group->fresh()->collected_amount);
    }

    public function test_historical_courier_result_can_precede_admin_stock_return(): void
    {
        [$order, $group, $item] = $this->parcel('LATER-ADMIN-CANCEL');
        $item->update(['fulfillment_status' => 'returned']);
        $order->update(['status' => 'cancelled', 'cancelled_by' => 'admin', 'cancelled_at' => '2026-12-20 12:00:00']);
        \App\Models\CourierWebhookEvent::create(['provider' => 'steadfast', 'notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id, 'event_hash' => str_repeat('f', 64), 'payload' => ['status' => 'cancelled', 'updated_at' => '2026-12-19 12:00:00']]);
        $this->artisan('courier:backfill-results', ['--apply' => true, '--invoice' => $group->courier_invoice])->assertSuccessful();
        $this->assertSame('not_received', $group->fresh()->delivery_result);
        $this->assertDatabaseCount('customer_wallet_transactions', 0);
    }

    public function test_historical_result_does_not_override_an_earlier_staff_cancellation(): void
    {
        [$order, $group, $item] = $this->parcel('EARLIER-ADMIN-CANCEL');
        $item->update(['fulfillment_status' => 'returned']);
        $order->update(['status' => 'cancelled', 'cancelled_by' => 'admin', 'cancelled_at' => '2026-12-18 12:00:00']);
        \App\Models\CourierWebhookEvent::create(['provider' => 'steadfast', 'notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id, 'event_hash' => str_repeat('9', 64), 'payload' => ['status' => 'cancelled', 'updated_at' => '2026-12-19 12:00:00']]);
        $this->artisan('courier:backfill-results', ['--apply' => true, '--invoice' => $group->courier_invoice])
            ->expectsOutputToContain('skipped because the order was cancelled before the courier result')
            ->assertSuccessful();
        $this->assertNull($group->fresh()->delivery_result);
    }

    public function test_historic_backfill_skips_manually_corrected_parcel_unless_selected(): void
    {
        [$order, $group, $item] = $this->parcel('MANUAL-CORRECTION');
        $item->update(['fulfillment_status' => 'delivered', 'delivered_at' => now()]);
        $order->update(['status' => 'delivered']);
        \App\Models\CourierWebhookEvent::create(['provider' => 'steadfast', 'notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id, 'event_hash' => str_repeat('d', 64), 'payload' => ['status' => 'cancelled']]);
        $this->artisan('courier:backfill-results', ['--apply' => true])->assertSuccessful();
        $this->assertSame('delivered', $item->fresh()->fulfillment_status);
        $this->assertNull($group->fresh()->delivery_result);
        $this->artisan('courier:backfill-results', ['--apply' => true, '--invoice' => $group->courier_invoice])->assertSuccessful();
        $this->assertSame('not_received', $group->fresh()->delivery_result);
    }

    public function test_historic_cancelled_parcel_already_returned_can_be_backfilled(): void
    {
        [$order, $group, $item] = $this->parcel('HISTORIC-RETURNED');
        $item->update(['fulfillment_status' => 'returned']);
        \App\Models\CourierWebhookEvent::create(['provider' => 'steadfast', 'notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id, 'event_hash' => str_repeat('e', 64), 'payload' => ['status' => 'cancelled']]);
        $this->artisan('courier:backfill-results', ['--apply' => true])->assertSuccessful();
        $this->assertSame('not_received', $group->fresh()->delivery_result);
        $this->assertSame('returned', $item->fresh()->fulfillment_status);
    }

    public function test_refund_on_another_parcel_does_not_block_webhook(): void
    {
        [$order, $group, $item] = $this->parcel('REFUND-OTHER');
        $refunded = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'REFUND-OTHER-2', 'store_name' => 'Other', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 100, 'shipping_charge' => 0, 'delivery_result' => 'partial', 'collected_amount' => 100]);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $refunded->id, 'product_name' => 'Other', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'delivered']);
        $order->update(['refunded_at' => now(), 'refunded_amount' => 20]);
        $order->refundParcels()->create(['store_group_id' => $refunded->id, 'amount' => 20]);
        $this->event($group, 'delivered', 730)->assertOk();
        $this->assertSame('delivered', $item->fresh()->fulfillment_status);
        $this->assertSame('delivered', $order->fresh()->status);
    }

    public function test_partial_webhook_never_treats_cod_amount_as_collected(): void
    {
        [$order, $group, $item] = $this->parcel('PARTIAL');
        $this->event($group, 'partial_delivered', 730)->assertOk();
        $this->assertSame('partial', $group->fresh()->delivery_result);
        $this->assertNull($group->fresh()->collected_amount);
        $this->assertSame('delivered', $item->fresh()->fulfillment_status);
        $this->assertSame('delivered', $order->fresh()->status);
    }

    public function test_zero_cod_is_recorded_and_repeated_cancellation_keeps_entered_amount(): void
    {
        [, $zero] = $this->parcel('ZERO-COD');
        $zero->update(['cod_amount' => 0]);
        $this->event($zero, 'partial_delivered', 0)->assertOk();
        $this->assertEquals(0, $zero->fresh()->collected_amount);
        $this->assertSame('not_received', $zero->fresh()->delivery_result);

        [, $cancelled] = $this->parcel('REPEAT-CANCEL');
        $this->event($cancelled, 'cancelled', 730)->assertOk();
        $cancelled->update(['collected_amount' => 100]);
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', ['notification_type' => 'delivery_status', 'invoice' => $cancelled->courier_invoice, 'consignment_id' => $cancelled->courier_consignment_id, 'status' => 'cancelled', 'updated_at' => now()->addMinute()->setTimezone('Asia/Dhaka')->format('Y-m-d H:i:s')])->assertOk();
        $this->assertEquals(100, $cancelled->fresh()->collected_amount);
    }

    public function test_prepaid_cancelled_parcel_can_later_become_partial(): void
    {
        [$order, $group, $item] = $this->parcel('CANCEL-PARTIAL');
        $group->update(['cod_amount' => 0, 'prepaid_amount' => 500]);
        $common = ['notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id];
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'cancelled', 'updated_at' => '2026-12-19 12:00:00'])->assertOk();
        $this->assertSame('not_received', $group->fresh()->delivery_result);
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'partial_delivered', 'updated_at' => '2026-12-20 12:00:00'])->assertOk();
        $this->assertSame('partial', $group->fresh()->delivery_result);
        $this->assertEquals(0, $group->fresh()->collected_amount);
        $this->assertSame('delivered', $item->fresh()->fulfillment_status);
        $this->assertSame('delivered', $order->fresh()->status);
    }

    public function test_approval_pending_between_partial_updates_does_not_erase_collection(): void
    {
        [, $group] = $this->parcel('PENDING-BETWEEN');
        $common = ['notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id];
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'partial_delivered', 'updated_at' => '2026-12-19 12:00:00'])->assertOk();
        $group->update(['collected_amount' => 300]);
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'partial_delivered_approval_pending', 'updated_at' => '2026-12-20 12:00:00'])->assertOk();
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'partial_delivered', 'updated_at' => '2026-12-21 12:00:00'])->assertOk();
        $this->assertEquals(300, $group->fresh()->collected_amount);
    }

    public function test_courier_cancellation_does_not_restore_stock_or_credit_the_customer(): void
    {
        [$order, $group, $item] = $this->parcel('CANCEL');
        $this->event($group, 'cancelled', 750)->assertOk();
        $this->assertSame('not_received', $group->fresh()->delivery_result);
        $this->assertSame('courier', $order->fresh()->cancelled_by);
        $this->assertSame('cancelled', $item->fresh()->fulfillment_status);
        $this->assertDatabaseCount('customer_wallet_transactions', 0);
        $admin = \App\Models\Admin::create(['name' => 'Admin', 'email' => 'cancelled-courier@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/groups/{$group->id}/delivery-result", ['collected_amount' => 0])->assertOk();
        $this->assertEquals(0, $group->fresh()->collected_amount);
        $this->assertSame('not_received', $group->fresh()->delivery_result);
    }

    public function test_historic_backfill_is_a_dry_run_by_default_and_does_not_guess_amounts(): void
    {
        [, $group, $item] = $this->parcel('HISTORIC');
        \App\Models\CourierWebhookEvent::create(['provider' => 'steadfast', 'notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id, 'event_hash' => str_repeat('a', 64), 'payload' => ['status' => 'partial_delivered', 'cod_amount' => 730]]);
        $this->artisan('courier:backfill-results')->assertSuccessful();
        $this->assertNull($group->fresh()->delivery_result);
        $this->artisan('courier:backfill-results', ['--apply' => true])->assertSuccessful();
        $this->assertSame('partial', $group->fresh()->delivery_result);
        $this->assertSame('partial_delivered', $group->fresh()->courier_status);
        $this->assertNull($group->fresh()->collected_amount);
        $this->assertSame('delivered', $item->fresh()->fulfillment_status);
        $this->artisan('courier:backfill-results', ['--apply' => true])->assertSuccessful();
    }

    public function test_historical_backfill_and_manual_collection_leave_rewards_unchanged(): void
    {
        \Illuminate\Support\Facades\Mail::fake();
        \Illuminate\Support\Facades\Queue::fake();
        [$order, $group] = $this->parcel('HISTORIC-WALLET');
        $customer = \App\Models\Customer::create(['name' => 'Buyer', 'email' => 'historic-wallet@example.test', 'password' => 'password123']);
        $order->update(['customer_id' => $customer->id]);
        \App\Models\CustomerWalletTransaction::create(['customer_id' => $customer->id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'cashback', 'bucket' => 'reward', 'amount' => 20, 'description' => 'Old cashback']);
        \App\Models\CourierWebhookEvent::create(['provider' => 'steadfast', 'notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id, 'event_hash' => str_repeat('b', 64), 'payload' => ['status' => 'partial_delivered', 'cod_amount' => 730]]);
        $this->artisan('courier:backfill-results', ['--apply' => true])->assertSuccessful();
        $this->assertTrue($group->fresh()->historical_delivery_result);
        $this->assertDatabaseCount('customer_wallet_transactions', 1);
        $this->assertDatabaseCount('customer_in_site_notifications', 0);
        $this->assertDatabaseCount('console_notifications', 0);
        \Illuminate\Support\Facades\Mail::assertNothingOutgoing();
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
        $admin = \App\Models\Admin::create(['name' => 'Admin', 'email' => 'historical-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/groups/{$group->id}/delivery-result", ['collected_amount' => 300, 'kept_items' => true])->assertOk();
        $this->assertDatabaseCount('customer_wallet_transactions', 1);
        $this->assertDatabaseCount('customer_in_site_notifications', 0);
        $this->assertDatabaseCount('console_notifications', 0);
        \Illuminate\Support\Facades\Mail::assertNothingOutgoing();
        \Illuminate\Support\Facades\Queue::assertNothingPushed();
    }

    public function test_historic_delivered_result_updates_status_without_guessing_collection(): void
    {
        [$order, $group, $item] = $this->parcel('HISTORIC-DELIVERED');
        \App\Models\CourierWebhookEvent::create(['provider' => 'steadfast', 'notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id, 'event_hash' => str_repeat('c', 64), 'payload' => ['status' => 'delivered', 'cod_amount' => 730]]);
        $this->artisan('courier:backfill-results', ['--apply' => true])->assertSuccessful();
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertSame('delivered', $item->fresh()->fulfillment_status);
        $this->assertNull($group->fresh()->delivery_result);
        $this->assertNull($group->fresh()->collected_amount);
        $this->artisan('courier:backfill-results', ['--apply' => true])->assertSuccessful();
    }

    public function test_historic_backfill_does_not_use_an_older_final_status_when_latest_is_pending(): void
    {
        [, $group] = $this->parcel('PENDING');
        foreach (['partial_delivered', 'partial_approval_pending'] as $index => $status) {
            \App\Models\CourierWebhookEvent::create(['provider' => 'steadfast', 'notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id, 'event_hash' => str_repeat((string) ($index + 1), 64), 'payload' => ['status' => $status]]);
        }
        $this->artisan('courier:backfill-results', ['--apply' => true])->assertSuccessful();
        $this->assertNull($group->fresh()->delivery_result);
    }

    public function test_historic_backfill_orders_events_by_courier_time_not_insertion_order(): void
    {
        [, $group] = $this->parcel('HISTORIC-ORDER');
        foreach ([['partial_approval_pending', '2026-12-20 12:00:00'], ['partial_delivered', '2026-12-19 12:00:00']] as $index => [$status, $reported]) {
            \App\Models\CourierWebhookEvent::create(['provider' => 'steadfast', 'notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id, 'event_hash' => str_repeat((string) ($index + 3), 64), 'payload' => ['status' => $status, 'updated_at' => $reported]]);
        }
        $this->artisan('courier:backfill-results', ['--apply' => true])->assertSuccessful();
        $this->assertNull($group->fresh()->delivery_result);
    }

    public function test_late_older_webhook_does_not_undo_the_newer_result(): void
    {
        [$order, $group, $item] = $this->parcel('OUT-OF-ORDER');
        $common = ['notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id];
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'partial_delivered', 'updated_at' => '2026-12-20 12:00:00'])->assertOk();
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'cancelled', 'updated_at' => '2026-12-19 12:00:00'])->assertOk();
        $this->assertSame('partial', $group->fresh()->delivery_result);
        $this->assertSame('2026-12-20T06:00:00.000000Z', $group->fresh()->delivery_result_at->toISOString());
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertSame('delivered', $item->fresh()->fulfillment_status);
    }

    public function test_newer_delivered_webhook_can_correct_a_courier_cancelled_parcel(): void
    {
        [$order, $group, $item] = $this->parcel('COURIER-CORRECTION');
        $common = ['notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id];
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'cancelled', 'updated_at' => '2026-12-19 12:00:00'])->assertOk();
        $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', $common + ['status' => 'delivered', 'updated_at' => '2026-12-20 12:00:00'])->assertOk();
        $this->assertSame('delivered', $order->fresh()->status);
        $this->assertNull($group->fresh()->delivery_result);
        $this->assertSame('delivered', $item->fresh()->fulfillment_status);
    }

    private function parcel(string $suffix): array
    {
        config(['services.steadfast.webhook_token' => 'test-token']);
        $order = Order::create(['order_number' => "WEBHOOK-{$suffix}", 'status' => 'shipped', 'subtotal' => 730, 'total' => 730, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = OrderStoreGroup::create(['order_id' => $order->id, 'number' => "WEBHOOK-{$suffix}-NEXF", 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'shipped', 'subtotal' => 730, 'shipping_charge' => 0, 'cod_amount' => 730, 'courier_consignment_id' => "CONS-{$suffix}", 'courier_invoice' => "WEBHOOK-{$suffix}-NEXF"]);
        $item = OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 730, 'unit_buying_price' => 0, 'line_subtotal' => 730, 'line_cost' => 0, 'line_profit' => 730, 'fulfillment_status' => 'shipped']);
        return [$order, $group, $item];
    }

    private function event(OrderStoreGroup $group, string $status, int $cod): \Illuminate\Testing\TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer test-token')->postJson('/api/webhooks/steadfast', ['notification_type' => 'delivery_status', 'invoice' => $group->courier_invoice, 'consignment_id' => $group->courier_consignment_id, 'status' => $status, 'cod_amount' => $cod]);
    }
}
