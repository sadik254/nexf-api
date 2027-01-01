<?php

namespace Tests\Feature;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SteadfastReconciliationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.steadfast.api_key' => 'house-key', 'services.steadfast.secret_key' => 'house-secret', 'services.steadfast.base_url' => 'https://steadfast.test/api/v1', 'services.steadfast.reconcile_delay_ms' => 0]);
        Mail::fake();
    }

    public function test_daily_automatic_apply_is_disabled_until_explicitly_enabled(): void
    {
        config(['services.steadfast.reconcile_enabled' => false]);
        $this->artisan('schedule:list')->assertSuccessful();
        $event = collect(app(\Illuminate\Console\Scheduling\Schedule::class)->events())
            ->first(fn ($event) => str_contains((string) $event->command, 'courier:reconcile-shipped'));
        $this->assertNotNull($event);
        $this->assertFalse($event->filtersPass(app()));
        config(['services.steadfast.reconcile_enabled' => true]);
        $this->assertTrue($event->filtersPass(app()));
    }

    public function test_preview_lists_results_without_changing_orders_or_creating_webhooks(): void
    {
        [$order, $group, $item] = $this->parcel('PREVIEW', '101');
        Http::fake(['steadfast.test/api/v1/status_by_cid/101' => Http::response(['status' => 200, 'delivery_status' => 'cancelled'])]);
        $this->artisan('courier:reconcile-shipped')->expectsOutputToContain('Steadfast cancelled; preview only')->assertSuccessful();
        $this->assertSame('shipped', $order->fresh()->status);
        $this->assertSame('shipped', $group->fresh()->status);
        $this->assertSame('shipped', $item->fresh()->fulfillment_status);
        $this->assertDatabaseCount('courier_webhook_events', 0);
    }

    public function test_final_statuses_use_webhook_rules_and_other_statuses_stay_shipped(): void
    {
        [$cancelled, $cancelledGroup] = $this->parcel('CANCELLED', '201');
        [$delivered, $deliveredGroup] = $this->parcel('DELIVERED', '202');
        [$partial, $partialGroup] = $this->parcel('PARTIAL', '203');
        [$pending, $pendingGroup] = $this->parcel('PENDING', '204');
        Http::fake([
            'steadfast.test/api/v1/status_by_cid/201' => Http::response(['status' => 200, 'delivery_status' => 'cancelled']),
            'steadfast.test/api/v1/status_by_cid/202' => Http::response(['status' => 200, 'delivery_status' => 'delivered']),
            'steadfast.test/api/v1/status_by_cid/203' => Http::response(['status' => 200, 'delivery_status' => 'partial_delivered']),
            'steadfast.test/api/v1/status_by_cid/204' => Http::response(['status' => 200, 'delivery_status' => 'partial_delivered_approval_pending']),
        ]);
        $this->artisan('courier:reconcile-shipped', ['--apply' => true])->assertSuccessful();
        $this->assertSame('not_received', $cancelledGroup->fresh()->delivery_result);
        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertSame('delivered', $delivered->fresh()->status);
        $this->assertNull($deliveredGroup->fresh()->delivery_result);
        $this->assertSame('partial', $partialGroup->fresh()->delivery_result);
        $this->assertNull($partialGroup->fresh()->collected_amount);
        $this->assertNull($partialGroup->fresh()->kept_items);
        $this->assertSame('delivered', $partial->fresh()->status);
        $this->assertSame('shipped', $pending->fresh()->status);
        $this->assertSame('in_review', $pendingGroup->fresh()->courier_status);
        $this->assertDatabaseCount('product_lot_movements', 0);
        $this->assertDatabaseCount('courier_webhook_events', 0);
    }

    public function test_store_parcel_uses_its_own_credentials(): void
    {
        $seller = Seller::create(['seller_name' => 'Seller', 'store_name' => 'Store', 'store_slug' => 'reconcile-store', 'email' => 'reconcile-store@example.test', 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
        $seller->forceFill(['steadfast_api_key' => 'store-key', 'steadfast_secret_key' => 'store-secret', 'steadfast_connected_at' => now()])->save();
        $this->assertTrue(\App\Services\SteadfastService::storeConnected($seller->fresh()));
        [, $group] = $this->parcel('STORE', '301', $seller);
        Http::fake(['steadfast.test/*' => Http::response(['status' => 200, 'delivery_status' => 'delivered'])]);
        $this->artisan('courier:reconcile-shipped', ['--apply' => true])->assertSuccessful();
        Http::assertSent(fn (Request $request) => $request->hasHeader('Api-Key', 'store-key') && $request->hasHeader('Secret-Key', 'store-secret') && str_ends_with($request->url(), '/status_by_cid/301'));
        $this->assertSame('delivered', $group->fresh()->status);
    }

    public function test_refunds_and_human_cancellations_are_not_overwritten(): void
    {
        [$refunded, $refundGroup] = $this->parcel('REFUNDED', '401');
        $refunded->update(['refunded_at' => now(), 'refunded_amount' => 10]);
        $refunded->refundParcels()->create(['store_group_id' => $refundGroup->id, 'amount' => 10]);
        [, $humanGroup] = $this->parcel('HUMAN', '402');
        $humanGroup->update(['cancelled_by' => 'admin']);
        Http::fake(['steadfast.test/*' => Http::response(['status' => 200, 'delivery_status' => 'cancelled'])]);
        $this->artisan('courier:reconcile-shipped', ['--apply' => true])->assertSuccessful();
        $this->assertSame('shipped', $refundGroup->fresh()->status);
        $this->assertNull($refundGroup->fresh()->delivery_result);
        $this->assertSame('shipped', $humanGroup->fresh()->status);
        $this->assertSame('in_review', $humanGroup->fresh()->courier_status);
    }

    public function test_changed_parcel_is_not_overwritten_by_a_delayed_poll(): void
    {
        [, $group, $item] = $this->parcel('RACE', '501');
        Http::fake(function () use ($group, $item) {
            $group->update(['status' => 'delivered', 'courier_status' => 'delivered']);
            $item->update(['fulfillment_status' => 'delivered']);
            return Http::response(['status' => 200, 'delivery_status' => 'cancelled']);
        });
        $this->artisan('courier:reconcile-shipped', ['--apply' => true])->expectsOutputToContain('Steadfast cancelled; changed')->assertSuccessful();
        $this->assertSame('delivered', $group->fresh()->status);
        $this->assertNull($group->fresh()->delivery_result);
    }

    public function test_refund_recorded_while_poll_is_in_flight_prevents_application(): void
    {
        [$order, $group] = $this->parcel('REFUND-RACE', '502');
        Http::fake(function () use ($order, $group) {
            $order->update(['refunded_at' => now(), 'refunded_amount' => 10]);
            $order->refundParcels()->create(['store_group_id' => $group->id, 'amount' => 10]);
            return Http::response(['status' => 200, 'delivery_status' => 'cancelled']);
        });
        $this->artisan('courier:reconcile-shipped', ['--apply' => true])->expectsOutputToContain('Steadfast cancelled; changed')->assertSuccessful();
        $this->assertSame('shipped', $group->fresh()->status);
        $this->assertNull($group->fresh()->delivery_result);
    }

    public function test_newer_courier_event_is_not_replaced_by_an_older_check(): void
    {
        [, $group] = $this->parcel('NEWER-EVENT', '503');
        $group->update(['courier_event_at' => now()->addMinute()]);
        Http::fake(['steadfast.test/*' => Http::response(['status' => 200, 'delivery_status' => 'cancelled'])]);
        $this->artisan('courier:reconcile-shipped', ['--apply' => true])->expectsOutputToContain('Steadfast cancelled; stale')->assertSuccessful();
        $this->assertSame('shipped', $group->fresh()->status);
        $this->assertNull($group->fresh()->delivery_result);
    }

    public function test_request_failure_does_not_stop_other_parcels(): void
    {
        [, $failed] = $this->parcel('FAIL', '601');
        [, $ok] = $this->parcel('AFTER-FAIL', '602');
        Http::fake([
            'steadfast.test/api/v1/status_by_cid/601' => Http::response([], 503),
            'steadfast.test/api/v1/status_by_cid/602' => Http::response(['status' => 200, 'delivery_status' => 'delivered']),
        ]);
        $this->artisan('courier:reconcile-shipped', ['--apply' => true])->assertFailed();
        $this->assertSame('shipped', $failed->fresh()->status);
        $this->assertSame('delivered', $ok->fresh()->status);
    }

    public function test_non_final_and_unknown_statuses_never_change_local_parcels(): void
    {
        $statuses = ['in_review', 'pending', 'hold', 'delivered_approval_pending', 'cancelled_approval_pending', 'unknown', 'unexpected_new_status'];
        $groups = [];
        foreach ($statuses as $index => $status) $groups[] = $this->parcel("NONFINAL-{$index}", (string) (700 + $index))[1];
        Http::fake(function (Request $request) use ($statuses) {
            $index = (int) basename($request->url()) - 700;
            return Http::response(['status' => 200, 'delivery_status' => $statuses[$index]]);
        });
        $this->artisan('courier:reconcile-shipped', ['--apply' => true])->assertSuccessful();
        foreach ($groups as $group) {
            $this->assertSame('shipped', $group->fresh()->status);
            $this->assertSame('in_review', $group->fresh()->courier_status);
            $this->assertNull($group->fresh()->delivery_result);
        }
    }

    public function test_legacy_parcel_requires_matching_steadfast_line_when_provider_is_missing(): void
    {
        [, $legacy, $legacyItem] = $this->parcel('LEGACY', '801');
        $legacy->update(['courier_provider' => null]);
        $legacyItem->update(['courier_provider' => 'steadfast', 'courier_consignment_id' => '801']);
        [, $unknown] = $this->parcel('UNKNOWN-PROVIDER', '802');
        $unknown->update(['courier_provider' => null]);
        Http::fake(['steadfast.test/*' => Http::response(['status' => 200, 'delivery_status' => 'pending'])]);
        $this->artisan('courier:reconcile-shipped')->expectsOutputToContain('POLL-LEGACY-PARCEL: local shipped; Steadfast pending')
            ->expectsOutputToContain('POLL-UNKNOWN-PROVIDER-PARCEL: local shipped; courier provider unknown; skipped')->assertSuccessful();
        Http::assertSentCount(1);
    }

    private function parcel(string $suffix, string $cid, ?Seller $seller = null): array
    {
        $order = Order::create(['order_number' => "POLL-{$suffix}", 'status' => 'shipped', 'payment_method_code' => 'cod', 'subtotal' => 500, 'total' => 500, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = OrderStoreGroup::create(['order_id' => $order->id, 'seller_id' => $seller?->id, 'number' => "POLL-{$suffix}-PARCEL", 'store_name' => 'Store', 'ships_by' => $seller ? 'seller' : 'nexf', 'status' => 'shipped', 'subtotal' => 500, 'shipping_charge' => 0, 'cod_amount' => 500, 'courier_provider' => 'steadfast', 'courier_consignment_id' => $cid, 'courier_invoice' => "POLL-{$suffix}-PARCEL", 'courier_status' => 'in_review']);
        $item = OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'seller_id' => $seller?->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'shipped']);
        return [$order, $group, $item];
    }
}
