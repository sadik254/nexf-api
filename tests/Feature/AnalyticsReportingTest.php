<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AnalyticsEvent;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Models\ReturnRequest;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AnalyticsReportingTest extends TestCase
{
    use RefreshDatabase;

    public function test_funnel_counts_checkout_sessions_as_added_to_cart_within_each_scope_and_period(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'funnel-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'funnel-seller@example.test', 'store_name' => 'Store', 'store_slug' => 'funnel-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $other = Seller::create(['seller_name' => 'Other', 'email' => 'funnel-other@example.test', 'store_name' => 'Other', 'store_slug' => 'funnel-other', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        foreach ([
            ['house-both', 'add_to_cart', null, 'house'], ['house-both', 'checkout_started', null, 'house'],
            ['house-checkout', 'checkout_started', null, 'house'], ['house-cart', 'add_to_cart', null, null],
            ['seller-both', 'add_to_cart', $seller->id, null], ['seller-both', 'checkout_started', $seller->id, null],
            ['seller-checkout', 'checkout_started', $seller->id, null], ['other-checkout', 'checkout_started', $other->id, null],
        ] as [$session, $event, $sellerId, $storeType]) {
            AnalyticsEvent::create(['session_id' => $session, 'event' => $event, 'seller_id' => $sellerId, 'store_type' => $storeType, 'created_at' => '2026-12-28 06:00:00']);
        }
        AnalyticsEvent::create(['session_id' => 'out-of-range', 'event' => 'checkout_started', 'seller_id' => $seller->id, 'created_at' => '2026-12-27 06:00:00']);
        $adminToken = $admin->createToken('test', ['admin'])->plainTextToken;
        $period = 'from=2026-12-28&to=2026-12-28';
        foreach ([['', 6, 5], ['&store=house', 3, 2], ['&seller_id='.$seller->id, 2, 2]] as [$scope, $added, $checkout]) {
            $response = $this->withToken($adminToken)->getJson('/api/admin/analytics?'.$period.$scope)->assertOk();
            $response->assertJsonPath('funnel.2.label', 'Added to cart')->assertJsonPath('funnel.2.value', $added)
                ->assertJsonPath('funnel.3.label', 'Checkout')->assertJsonPath('funnel.3.value', $checkout)
                ->assertJsonPath('funnel.4.value', 0)->assertJsonPath('orders', 0)->assertJsonPath('conversion', 0)
                ->assertJsonPath('sessions', $added)->assertJsonPath('trends.sessions.0.value', $added);
        }
        $this->withToken($seller->createToken('test', ['seller'])->plainTextToken)->getJson('/api/seller/analytics?'.$period)
            ->assertOk()->assertJsonPath('funnel.2.value', 2)->assertJsonPath('funnel.3.value', 2);
    }

    public function test_seller_sales_breakdown_includes_its_discount_delivery_and_completed_refund(): void
    {
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'reporting-seller@example.test', 'store_name' => 'Seller Store', 'store_slug' => 'reporting-seller', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'reporting-buyer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'REPORT-1', 'customer_id' => $customer->id, 'status' => 'delivered', 'payment_status' => 'paid', 'subtotal' => 100, 'discount_total' => 15, 'shipping_charge' => 20, 'total' => 105, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $item = OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'product_name' => 'Seller item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 40, 'line_subtotal' => 100, 'line_cost' => 40, 'line_profit' => 60, 'fulfillment_status' => 'delivered']);
        OrderStoreGroup::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'ships_by' => 'seller', 'status' => 'delivered', 'number' => 'REPORT-1-SELR', 'store_name' => $seller->store_name, 'subtotal' => 100, 'shipping_charge' => 20]);
        $coupon = Coupon::create(['seller_id' => $seller->id, 'code' => 'SELLER15', 'discount_kind' => 'order', 'discount_type' => 'fixed', 'discount_value' => 15, 'is_active' => true]);
        CouponRedemption::create(['coupon_id' => $coupon->id, 'order_id' => $order->id, 'coupon_code' => $coupon->code, 'coupon_name' => $coupon->code, 'order_subtotal' => 100, 'discount_amount' => 15]);
        ReturnRequest::create(['reference' => 'RET-REPORT', 'order_id' => $order->id, 'order_item_id' => $item->id, 'customer_id' => $customer->id, 'seller_id' => $seller->id, 'type' => 'refund', 'status' => 'refunded', 'quantity' => 1, 'reason' => 'Changed mind', 'refund_amount' => 30, 'completed_at' => now()]);

        $token = $seller->createToken('test', ['seller'])->plainTextToken;
        $this->withToken($token)->getJson('/api/seller/dashboard')
            ->assertOk()
            ->assertJsonPath('sales_breakdown.gross_sales', 100)
            ->assertJsonPath('sales_breakdown.discounts', 15)
            ->assertJsonPath('sales_breakdown.returns', 30)
            ->assertJsonPath('sales_breakdown.net_sales', 55)
            ->assertJsonPath('sales_breakdown.shipping', 20)
            ->assertJsonPath('sales_breakdown.total_sales', 75)
            ->assertJsonPath('sales_breakdown.profit', 0);
    }

    public function test_analytics_returns_visitors_and_daily_traffic_trends(): void
    {
        $seller = Seller::create(['seller_name' => 'Analytics seller', 'email' => 'trend-seller@example.test', 'store_name' => 'Trend Store', 'store_slug' => 'trend-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $yesterday = now()->subDay()->startOfDay();
        $today = now()->startOfDay();
        AnalyticsEvent::create(['seller_id' => $seller->id, 'visitor_id' => 'a', 'session_id' => 'a-prior', 'event' => 'page_view', 'created_at' => $yesterday->copy()->subDay()->addHour()]);
        AnalyticsEvent::create(['seller_id' => $seller->id, 'visitor_id' => 'a', 'session_id' => 'a-current', 'event' => 'page_view', 'created_at' => $yesterday->addHour()]);
        AnalyticsEvent::create(['seller_id' => $seller->id, 'visitor_id' => 'b', 'session_id' => 'b-one', 'event' => 'page_view', 'created_at' => $today->addHour()]);
        AnalyticsEvent::create(['seller_id' => $seller->id, 'visitor_id' => 'b', 'session_id' => 'b-one', 'event' => 'order_completed', 'created_at' => $today->addHours(2)]);
        AnalyticsEvent::create(['seller_id' => $seller->id, 'visitor_id' => 'b', 'session_id' => 'b-two', 'event' => 'page_view', 'created_at' => $today->addHours(3)]);
        AnalyticsEvent::create(['seller_id' => $seller->id, 'visitor_id' => 'c', 'session_id' => 'c-one', 'event' => 'page_view', 'created_at' => $today->addHours(4)]);

        $admin = Admin::create(['name' => 'Admin', 'email' => 'trend-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $query = '/api/admin/analytics?seller_id='.$seller->id.'&from='.$yesterday->toDateString().'&to='.$today->toDateString();
        $this->withToken($token)->getJson($query)
            ->assertOk()
            ->assertJsonPath('visitors', 3)
            ->assertJsonPath('returning_customers', 1)
            ->assertJsonPath('trends.sessions.0.value', 1)
            ->assertJsonPath('trends.conversion.0.value', 0)
            ->assertJsonPath('trends.returning.0.value', 100)
            ->assertJsonPath('trends.sessions.1.value', 3)
            ->assertJsonPath('trends.conversion.1.value', 33.33)
            ->assertJsonPath('trends.returning.1.value', 50);
    }
}
