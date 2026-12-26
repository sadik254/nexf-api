<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderListDateFilterTest extends TestCase
{
    use RefreshDatabase;

    public function test_console_order_lists_filter_placement_dates_in_dhaka_and_scope_status_counts(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'dates-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'dates-seller@example.test', 'store_name' => 'Seller', 'store_slug' => 'dates-seller', 'kyc_type' => 'nid', 'kyc_number' => 'dates', 'kyc_document_url' => 'https://example.test/kyc', 'product_category' => 'General', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $other = Seller::create(['seller_name' => 'Other', 'email' => 'dates-other@example.test', 'store_name' => 'Other', 'store_slug' => 'dates-other', 'kyc_type' => 'nid', 'kyc_number' => 'other', 'kyc_document_url' => 'https://example.test/kyc', 'product_category' => 'General', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        foreach ([
            ['BEFORE', '2026-10-09 17:59:59', 'pending', $seller->id],
            ['START', '2026-10-09 18:00:00', 'pending', $seller->id],
            ['END', '2026-10-10 17:59:59', 'confirmed', $seller->id],
            ['AFTER', '2026-10-10 18:00:00', 'pending', $seller->id],
            ['OTHER', '2026-10-10 06:00:00', 'confirmed', $other->id],
            ['LEGACY', null, 'pending', $seller->id],
        ] as [$number, $placed, $status, $sellerId]) {
            $order = Order::create(['order_number' => $number, 'status' => $status, 'payment_status' => 'paid', 'payment_method_code' => 'cod', 'subtotal' => 100, 'total' => 100, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
            DB::table('orders')->where('id', $order->id)->update(['placed_at' => $placed, 'created_at' => $number === 'LEGACY' ? '2026-10-10 12:00:00' : '2026-01-01 00:00:00']);
            OrderItem::create(['order_id' => $order->id, 'seller_id' => $sellerId, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => $status]);
        }
        $adminToken = $admin->createToken('test', ['admin'])->plainTextToken;
        $sellerToken = $seller->createToken('test', ['seller'])->plainTextToken;
        $range = '?from=2026-10-10&to=2026-10-10';
        foreach ([['/api/admin/orders', $adminToken, 4, 2], ["/api/admin/sellers/{$seller->id}/orders", $adminToken, 3, 1], ['/api/seller/orders', $sellerToken, 3, 1]] as [$url, $token, $total, $confirmed]) {
            $response = $this->withToken($token)->getJson($url.$range)->assertOk()->assertJsonPath('total', $total)
                ->assertJsonPath('status_counts.pending', 2)->assertJsonPath('status_counts.confirmed', $confirmed);
            $numbers = collect($response->json('data'))->pluck('order_number')->all();
            foreach (['START', 'END', 'LEGACY'] as $number) $this->assertContains($number, $numbers);
            $this->assertNotContains('BEFORE', $numbers);
            $this->assertNotContains('AFTER', $numbers);
            $this->withToken($token)->getJson($url.$range.'&status=confirmed')->assertOk()
                ->assertJsonPath('total', $confirmed)->assertJsonPath('status_counts.pending', 2);
            $this->withToken($token)->getJson($url.'?from=2026-10-11&to=2026-10-10')->assertUnprocessable()->assertJsonValidationErrors('to');
            $this->withToken($token)->getJson($url.'?from=not-a-date')->assertUnprocessable()->assertJsonValidationErrors('from');
        }
        $this->withToken($adminToken)->getJson('/api/admin/orders')->assertOk()->assertJsonPath('total', 6);
        $this->withToken($adminToken)->getJson('/api/admin/orders?from=2026-10-10')->assertOk()->assertJsonPath('total', 5);
        $this->withToken($adminToken)->getJson('/api/admin/orders?to=2026-10-10')->assertOk()->assertJsonPath('total', 5);
    }
}
