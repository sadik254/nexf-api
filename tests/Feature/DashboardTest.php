<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    use RefreshDatabase;

    public function test_net_sales_keeps_the_discount_on_the_fully_delivered_parcel(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'discount-net@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'DISCOUNT-NET', 'status' => 'delivered', 'subtotal' => 2000, 'discount_total' => 200, 'total' => 1800, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $full = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'DISCOUNT-NET-1', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 1000, 'shipping_charge' => 0, 'discount_share' => 100]);
        $failed = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'DISCOUNT-NET-2', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'cancelled', 'subtotal' => 1000, 'shipping_charge' => 0, 'discount_share' => 100, 'delivery_result' => 'not_received']);
        foreach ([[$full, 'delivered'], [$failed, 'cancelled']] as [$group, $status]) OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 1000, 'unit_buying_price' => 0, 'line_subtotal' => 1000, 'line_cost' => 0, 'line_profit' => 1000, 'fulfillment_status' => $status]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->getJson('/api/admin/dashboard')->assertOk()->assertJsonPath('sales_breakdown.net_sales', 900);
    }

    public function test_partial_sale_uses_confirmed_proportional_values_across_dashboard_scopes(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'dash-partial@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'dash-partial-seller@example.test', 'store_name' => 'Store', 'store_slug' => 'dash-partial', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $category = ProductCategory::create(['name' => 'Partial category', 'slug' => 'partial-category']);
        $house = Product::create(['category_id' => $category->id, 'name' => 'House item', 'slug' => 'partial-house', 'product_type' => 'simple', 'status' => 'active']);
        $product = Product::create(['seller_id' => $seller->id, 'category_id' => $category->id, 'name' => 'Seller item', 'slug' => 'partial-seller', 'product_type' => 'simple', 'status' => 'active']);
        $order = Order::create(['order_number' => 'DASH-PARTIAL', 'status' => 'delivered', 'payment_status' => 'paid', 'subtotal' => 900, 'total' => 1000, 'shipping_charge' => 100, 'refunded_amount' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka', 'shipping_district' => 'Dhaka']);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'DASH-PARTIAL-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 900, 'shipping_charge' => 100, 'delivery_result' => 'partial', 'collected_amount' => 700]);
        foreach ([[$house, null, 300], [$product, $seller->id, 600]] as [$p, $sellerId, $amount]) OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'seller_id' => $sellerId, 'product_id' => $p->id, 'product_name' => $p->name, 'quantity' => 1, 'unit_selling_price' => $amount, 'unit_buying_price' => $amount / 2, 'line_subtotal' => $amount, 'line_cost' => $amount / 2, 'line_profit' => $amount / 2, 'fulfillment_status' => 'delivered']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $result = $this->withToken($token)->getJson('/api/admin/dashboard')->assertOk();
        $result->assertJsonPath('stats.revenue', 600)->assertJsonPath('sales_breakdown.total_sales', 600)->assertJsonPath('sales_breakdown.profit', 250)->assertJsonPath('sales_by_division.0.revenue', 600)->assertJsonPath('top_categories.0.revenue', 500);
        $this->withToken($token)->getJson('/api/admin/dashboard?store=house')->assertOk()->assertJsonPath('stats.revenue', 166.67);
        $this->withToken($token)->getJson('/api/admin/dashboard?seller_id='.$seller->id)->assertOk()->assertJsonPath('stats.revenue', 333.33)->assertJsonPath('sales_by_division.0.revenue', 333.33);
        $this->withToken($token)->getJson('/api/admin/orders')->assertOk()->assertJsonPath('data.0.sale_calculation_pending', false)
            ->assertJsonPath('data.0.items.0.realized_sale_amount', 166.67)->assertJsonPath('data.0.items.1.realized_sale_amount', 333.33)
            ->assertJsonPath('data.0.store_groups.0.realized_shipping_amount', 100);
        $group->update(['collected_amount' => null]);
        $this->withToken($token)->getJson('/api/admin/orders')->assertOk()->assertJsonPath('data.0.sale_calculation_pending', true)
            ->assertJsonPath('data.0.items.0.realized_sale_amount', null);
    }

    public function test_sales_by_division_uses_delivery_district_and_respects_store_scope(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'division-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $seller = Seller::create([
            'seller_name' => 'Seller', 'email' => 'division-seller@example.test', 'store_name' => 'Seller Store', 'store_slug' => 'division-seller-store',
            'kyc_type' => 'nid', 'kyc_number' => 'division', 'kyc_document_url' => 'https://example.test/kyc', 'product_category' => 'General',
            'status' => 'approved', 'is_active' => true, 'password' => 'password123',
        ]);
        $houseOrder = Order::create(['order_number' => 'DIV-HOUSE', 'status' => 'confirmed', 'payment_status' => 'paid', 'subtotal' => 100, 'total' => 170, 'shipping_charge' => 70, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka', 'shipping_district' => 'Dhaka']);
        OrderItem::create(['order_id' => $houseOrder->id, 'product_name' => 'House item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 30, 'line_subtotal' => 100, 'line_cost' => 30, 'line_profit' => 70, 'fulfillment_status' => 'confirmed']);
        $sellerOrder = Order::create(['order_number' => 'DIV-SELLER', 'status' => 'confirmed', 'payment_status' => 'paid', 'subtotal' => 50, 'total' => 120, 'shipping_charge' => 70, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Chittagong', 'shipping_district' => 'Chittagong']);
        OrderItem::create(['order_id' => $sellerOrder->id, 'seller_id' => $seller->id, 'product_name' => 'Seller item', 'quantity' => 1, 'unit_selling_price' => 50, 'unit_buying_price' => 10, 'line_subtotal' => 50, 'line_cost' => 10, 'line_profit' => 40, 'fulfillment_status' => 'confirmed']);
        $otherOrder = Order::create(['order_number' => 'DIV-OTHER', 'status' => 'confirmed', 'payment_status' => 'paid', 'subtotal' => 30, 'total' => 30, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Unknown', 'shipping_district' => 'Unknown district']);
        OrderItem::create(['order_id' => $otherOrder->id, 'product_name' => 'Other item', 'quantity' => 1, 'unit_selling_price' => 30, 'unit_buying_price' => 10, 'line_subtotal' => 30, 'line_cost' => 10, 'line_profit' => 20, 'fulfillment_status' => 'confirmed']);
        Order::create(['order_number' => 'DIV-CANCELLED', 'status' => 'cancelled', 'payment_status' => 'unpaid', 'subtotal' => 999, 'total' => 999, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka', 'shipping_district' => 'Dhaka']);

        $adminToken = $admin->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($adminToken)->getJson('/api/admin/dashboard')
            ->assertOk()->assertJsonPath('sales_by_division.0.division', 'Dhaka')
            ->assertJsonPath('sales_by_division.0.revenue', 170)
            ->assertJsonPath('sales_by_division.1.division', 'Chattogram')
            ->assertJsonPath('sales_by_division.1.orders', 1)
            ->assertJsonPath('sales_by_division.2.division', 'Other');
        $this->withToken($adminToken)->getJson('/api/admin/dashboard?store=house')
            ->assertOk()->assertJsonPath('sales_by_division.0.division', 'Dhaka')
            ->assertJsonPath('sales_by_division.0.revenue', 100)
            ->assertJsonCount(2, 'sales_by_division');
        $sellerToken = $seller->createToken('test', ['seller'])->plainTextToken;
        $sellerResponse = $this->withToken($sellerToken)->getJson('/api/seller/dashboard')->assertOk();
        $this->assertSame([['division' => 'Chattogram', 'orders' => 1, 'revenue' => 50]], $sellerResponse->json('sales_by_division'));
        $this->assertSame([['district' => 'Chattogram', 'division' => 'Chattogram', 'orders' => 1, 'revenue' => 50]], $sellerResponse->json('sales_by_district'));
        foreach (['/api/admin/dashboard', '/api/admin/dashboard?store=house', '/api/admin/dashboard?seller_id='.$seller->id] as $url) {
            $response = $this->withToken($adminToken)->getJson($url)->assertOk();
            $this->assertEquals(collect($response->json('sales_by_division'))->sum('revenue'), collect($response->json('sales_by_district'))->sum('revenue'));
            $this->assertEquals(collect($response->json('sales_by_division'))->sum('orders'), collect($response->json('sales_by_district'))->sum('orders'));
        }
        $this->withToken($adminToken)->getJson('/api/admin/dashboard?from=2000-01-01&to=2000-01-31')
            ->assertOk()->assertJsonPath('sales_by_district', []);
    }

    public function test_sales_by_district_combines_old_spellings_and_unknowns(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'districts@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $names = ['Barisal', 'BARISHAL', 'Bogra', 'Chittagong', 'Comilla', 'Coxs Bazar', 'Jessore', 'Jhalokati', 'Jhalokathi', null, 'Unknown'];
        foreach ($names as $i => $district) {
            Order::create(['order_number' => 'DIST-'.$i, 'status' => 'confirmed', 'payment_status' => 'paid', 'subtotal' => 10, 'total' => 10, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Address', 'shipping_district' => $district]);
        }
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $response = $this->withToken($token)->getJson('/api/admin/dashboard')->assertOk();
        $districts = collect($response->json('sales_by_district'))->keyBy('district');
        $this->assertEquals(['district' => 'Barishal', 'division' => 'Barishal', 'orders' => 2, 'revenue' => 20], $districts['Barishal']);
        $this->assertEquals(['district' => 'Jhalokathi', 'division' => 'Barishal', 'orders' => 2, 'revenue' => 20], $districts['Jhalokathi']);
        $this->assertEquals(['district' => 'Other', 'division' => 'Other', 'orders' => 2, 'revenue' => 20], $districts['Other']);
        foreach (['Bogura', 'Chattogram', 'Cumilla', "Cox's Bazar", 'Jashore'] as $name) $this->assertTrue($districts->has($name));
        $this->assertEquals(4, collect($response->json('sales_by_division'))->firstWhere('division', 'Barishal')['orders']);
    }

    public function test_admin_and_seller_dashboards_return_correct_scoped_aggregates(): void
    {
        $category = ProductCategory::create(['name' => 'Clothing', 'slug' => 'clothing']);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'buyer-dashboard@example.test', 'password' => 'password123']);
        $seller = Seller::create([
            'seller_name' => 'Seller', 'email' => 'seller-dashboard@example.test', 'store_name' => 'Seller Store',
            'store_slug' => 'seller-store', 'kyc_type' => 'nid', 'kyc_number' => '123',
            'kyc_document_url' => 'https://example.test/kyc', 'product_category' => 'Clothing',
            'status' => 'approved', 'is_active' => true, 'password' => 'password123',
        ]);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'admin-dashboard@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $house = Product::create(['category_id' => $category->id, 'name' => 'House Product', 'slug' => 'house-product', 'product_type' => 'simple', 'status' => 'active']);
        $sellerProduct = Product::create(['seller_id' => $seller->id, 'category_id' => $category->id, 'name' => 'Seller Product', 'slug' => 'seller-product', 'product_type' => 'simple', 'status' => 'active']);
        ProductLot::create(['product_id' => $house->id, 'lot_number' => 'HOUSE-LOT', 'buying_price' => 10, 'selling_price' => 20, 'quantity' => 12, 'quantity_remaining' => 12]);
        $order = Order::create([
            'order_number' => 'DASH-1', 'customer_id' => $customer->id, 'status' => 'confirmed',
            'payment_status' => 'paid', 'subtotal' => 300, 'total' => 380, 'shipping_charge' => 80,
            'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka',
        ]);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $house->id, 'product_name' => $house->name, 'product_slug' => $house->slug, 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'fulfillment_status' => 'confirmed']);
        OrderItem::create(['order_id' => $order->id, 'product_id' => $sellerProduct->id, 'seller_id' => $seller->id, 'product_name' => $sellerProduct->name, 'product_slug' => $sellerProduct->slug, 'quantity' => 2, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 200, 'line_cost' => 100, 'line_profit' => 100, 'fulfillment_status' => 'confirmed']);

        $from = now()->startOfMonth()->toDateString();
        $to = now()->endOfMonth()->toDateString();
        $adminToken = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $adminDashboard = $this->withToken($adminToken)->getJson("/api/admin/dashboard?from={$from}&to={$to}")
            ->assertOk()->assertJsonPath('stats.revenue', 380)->assertJsonPath('stats.orders', 1)
            ->assertJsonPath('stats.units_sold', 3)->assertJsonPath('top_products.0.name', 'Seller Product')
            ->assertJsonPath('sales_breakdown.gross_sales', 300)->assertJsonPath('sales_breakdown.shipping', 80)
            ->assertJsonPath('top_categories.0.name', 'Clothing')
            ->assertJsonPath('top_sellers.0.seller_id', $seller->id)
            ->assertJsonPath('top_sellers.0.share', 66.7)
            ->assertJsonPath('top_sellers.1.seller_id', null)
            ->assertJsonPath('top_sellers.1.share', 33.3)
            ->assertJsonFragment(['product_id' => $house->id, 'available_quantity' => 12]);
        $this->assertCount(8, $adminDashboard->json('sales_trend'));

        $adminSeries = $this->withToken($adminToken)->getJson("/api/admin/dashboard?from={$from}&to={$to}")
            ->assertOk()->json('metric_trends');
        $this->assertEquals(380, collect($adminSeries['sales'])->sum('value'));
        $this->assertEquals(150, collect($adminSeries['profit'])->sum('value'));
        $this->assertEquals(1, collect($adminSeries['orders'])->sum('value'));
        $this->assertEquals(3, collect($adminSeries['units'])->sum('value'));

        $this->withToken($adminToken)->getJson("/api/admin/dashboard?from={$from}&to={$to}&seller_id={$seller->id}")
            ->assertOk()->assertJsonPath('stats.revenue', 200)->assertJsonPath('stats.orders', 1)
            ->assertJsonPath('stats.units_sold', 2)->assertJsonPath('stats.products', 1)
            ->assertJsonPath('top_products.0.name', 'Seller Product')->assertJsonCount(0, 'top_sellers');

        $sellerToken = $seller->createToken('test', ['seller:basic'])->plainTextToken;
        $this->withToken($sellerToken)->getJson("/api/seller/dashboard?from={$from}&to={$to}")
            ->assertOk()->assertJsonPath('stats.revenue', 200)->assertJsonPath('stats.orders', 1)
            ->assertJsonPath('stats.units_sold', 2)->assertJsonPath('top_products.0.name', 'Seller Product')
            ->assertJsonPath('sales_breakdown.gross_sales', 200)->assertJsonPath('sales_breakdown.profit', 100)
            ->assertJsonCount(0, 'top_sellers');
        $sellerSeries = $this->withToken($sellerToken)->getJson("/api/seller/dashboard?from={$from}&to={$to}")
            ->assertOk()->json('metric_trends');
        $this->assertEquals(200, collect($sellerSeries['sales'])->sum('value'));
        $this->assertEquals(100, collect($sellerSeries['profit'])->sum('value'));
        $this->assertEquals(2, collect($sellerSeries['units'])->sum('value'));
    }
}
