<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AnalyticsEvent;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class ReportTimezoneTest extends TestCase
{
    use RefreshDatabase;

    public function test_reports_group_bangladesh_days_and_use_order_placement_time(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'timezone-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'timezone-seller@example.test', 'store_name' => 'Seller', 'store_slug' => 'timezone-seller', 'kyc_type' => 'nid', 'kyc_number' => 'timezone', 'kyc_document_url' => 'https://example.test/kyc', 'product_category' => 'General', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        foreach ([['BEFORE', '2026-12-20 17:59:59'], ['START', '2026-12-20 18:00:00'], ['END', '2026-12-21 17:59:59'], ['AFTER', '2026-12-21 18:00:00']] as [$number, $at]) {
            $order = Order::create(['order_number' => $number, 'status' => 'confirmed', 'payment_status' => 'paid', 'payment_method_code' => 'cod', 'subtotal' => 100, 'total' => 100, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
            DB::table('orders')->where('id', $order->id)->update(['placed_at' => $at, 'created_at' => '2026-01-01 00:00:00']);
            OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'confirmed']);
            AnalyticsEvent::create(['seller_id' => $seller->id, 'visitor_id' => $number, 'session_id' => $number, 'event' => 'page_view', 'created_at' => $at]);
        }
        OrderItem::create(['order_id' => Order::where('order_number', 'START')->value('id'), 'product_name' => 'House item', 'quantity' => 1, 'unit_selling_price' => 40, 'unit_buying_price' => 0, 'line_subtotal' => 40, 'line_cost' => 0, 'line_profit' => 40, 'fulfillment_status' => 'confirmed']);
        $adminToken = $admin->createToken('test', ['admin'])->plainTextToken;
        $sellerToken = $seller->createToken('test', ['seller'])->plainTextToken;
        $range = 'from=2026-12-21&to=2026-12-21';
        foreach ([['/api/admin/dashboard?'.$range, $adminToken], ['/api/admin/dashboard?seller_id='.$seller->id.'&'.$range, $adminToken], ['/api/seller/dashboard?'.$range, $sellerToken]] as [$url, $token]) {
            $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('period.from', '2026-12-21')
                ->assertJsonPath('stats.orders', 2)->assertJsonPath('stats.revenue', 200)
                ->assertJsonPath('metric_trends.orders.0.value', 2)->assertJsonPath('metric_trends.sales.0.value', 200)
                ->assertJsonPath('stats.orders_change', 100);
        }
        foreach ([['/api/admin/analytics?seller_id='.$seller->id.'&'.$range, $adminToken], ['/api/seller/analytics?'.$range, $sellerToken]] as [$url, $token]) {
            $this->withToken($token)->getJson($url)->assertOk()->assertJsonPath('period.from', '2026-12-21')
                ->assertJsonPath('sessions', 2)->assertJsonPath('trends.sessions.0.label', 'Dec 21')->assertJsonPath('trends.sessions.0.value', 2);
        }
        $this->withToken($adminToken)->getJson('/api/admin/dashboard?store=house&'.$range)->assertOk()->assertJsonPath('stats.revenue', 40);
        $monthly = $this->withToken($adminToken)->getJson('/api/admin/dashboard?from=2026-11-01&to=2027-01-31')->assertOk()->json('metric_trends.orders');
        $this->assertEquals(4, collect($monthly)->firstWhere('label', 'Dec 2026')['value']);
        $this->withToken($adminToken)->getJson('/api/admin/orders?'.$range)->assertOk()->assertJsonPath('total', 2);
    }
}
