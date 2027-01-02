<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Seller;
use App\Models\SupportTicket;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HouseStoreDashboardAndReturnTest extends TestCase
{
    use RefreshDatabase;

    public function test_house_analytics_excludes_other_stores_and_apportions_discounts(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'house-scope@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'house-scope-seller@example.test', 'store_name' => 'Store', 'store_slug' => 'house-scope-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $houseCategory = \App\Models\ProductCategory::create(['name' => 'House category', 'slug' => 'house-scope-category']);
        $sellerCategory = \App\Models\ProductCategory::create(['name' => 'Seller category', 'slug' => 'seller-scope-category']);
        $house = \App\Models\Product::create(['name' => 'House product', 'slug' => 'house-scope-product', 'category_id' => $houseCategory->id, 'product_type' => 'simple', 'status' => 'active']);
        $product = \App\Models\Product::create(['seller_id' => $seller->id, 'name' => 'Seller product', 'slug' => 'seller-scope-product', 'category_id' => $sellerCategory->id, 'product_type' => 'simple', 'status' => 'active']);
        $order = $this->order('HOUSE-SCOPE');
        foreach ([[$house, null, 100], [$product, $seller->id, 300]] as [$productRow, $sellerId, $amount]) OrderItem::create(['order_id' => $order->id, 'seller_id' => $sellerId, 'product_id' => $productRow->id, 'product_name' => $productRow->name, 'quantity' => 1, 'unit_selling_price' => $amount, 'unit_buying_price' => 0, 'line_subtotal' => $amount, 'line_cost' => 0, 'line_profit' => $amount, 'fulfillment_status' => 'delivered']);
        $other = $this->order('SELLER-ONLY');
        $other->update(['discount_total' => 50]);
        OrderItem::create(['order_id' => $other->id, 'seller_id' => $seller->id, 'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 5, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'delivered']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $response = $this->withToken($token)->getJson('/api/admin/dashboard?store=house')->assertOk()
            ->assertJsonPath('stats.orders', 1)->assertJsonPath('stats.average_order_value', 100)
            ->assertJsonPath('sales_breakdown.discounts', 0)->assertJsonPath('sales_breakdown.total_sales', 100)
            ->assertJsonCount(1, 'top_products')->assertJsonPath('top_products.0.name', 'House product')
            ->assertJsonCount(1, 'top_categories')->assertJsonPath('top_categories.0.name', 'House category');
        $this->assertSame(1, collect($response->json('order_pipeline'))->sum('value'));
        $order->update(['discount_total' => 80]);
        $this->withToken($token)->getJson('/api/admin/dashboard?store=house')->assertOk()->assertJsonPath('sales_breakdown.discounts', 20);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'HOUSE-SCOPE-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 400, 'shipping_charge' => 0, 'discount_share' => 40]);
        OrderItem::where('order_id', $order->id)->update(['store_group_id' => $group->id]);
        $this->withToken($token)->getJson('/api/admin/dashboard?store=house')->assertOk()->assertJsonPath('sales_breakdown.discounts', 10)->assertJsonPath('sales_breakdown.total_sales', 90);
        $group->update(['delivery_result' => 'partial', 'collected_amount' => 220]);
        $this->withToken($token)->getJson('/api/admin/dashboard?store=house')->assertOk()
            ->assertJsonPath('stats.revenue', 55)->assertJsonPath('stats.average_order_value', 55)
            ->assertJsonPath('top_products.0.revenue', 55)->assertJsonPath('top_categories.0.revenue', 55)
            ->assertJsonPath('sales_breakdown.discounts', 0)->assertJsonPath('sales_breakdown.total_sales', 55);
    }

    public function test_house_order_change_excludes_seller_only_orders_in_both_periods(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'house-compare@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'house-compare-seller@example.test', 'store_name' => 'Store', 'store_slug' => 'house-compare-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        foreach ([['CURRENT', null, '2026-12-20 06:00:00'], ['CURRENT-SELLER', $seller->id, '2026-12-20 06:00:00'], ['PREVIOUS', null, '2026-12-19 06:00:00'], ['PREVIOUS-SELLER', $seller->id, '2026-12-19 06:00:00'], ['PREVIOUS-SELLER-2', $seller->id, '2026-12-19 06:00:00']] as [$number, $sellerId, $placed]) {
            $order = $this->order('COMPARE-'.$number);
            $order->update(['placed_at' => $placed]);
            OrderItem::create(['order_id' => $order->id, 'seller_id' => $sellerId, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'delivered']);
        }
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->getJson('/api/admin/dashboard?store=house&from=2026-12-20&to=2026-12-20')
            ->assertOk()->assertJsonPath('stats.orders', 1)->assertJsonPath('stats.orders_change', 0);
    }

    public function test_house_dashboard_uses_only_house_order_lines(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'house-dashboard@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'house-dashboard-seller@example.test', 'store_name' => 'Seller store', 'store_slug' => 'house-dashboard-seller', 'kyc_type' => 'nid', 'kyc_number' => '1', 'kyc_document_url' => 'https://example.test/id', 'product_category' => 'General', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $order = $this->order('HOUSE-DASH');
        OrderItem::create(['order_id' => $order->id, 'product_name' => 'House item', 'quantity' => 2, 'unit_selling_price' => 50, 'unit_buying_price' => 20, 'line_subtotal' => 100, 'line_cost' => 40, 'line_profit' => 60, 'fulfillment_status' => 'delivered']);
        OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'product_name' => 'Seller item', 'quantity' => 3, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 300, 'line_cost' => 150, 'line_profit' => 150, 'fulfillment_status' => 'delivered']);

        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->getJson('/api/admin/dashboard?store=house')
            ->assertOk()->assertJsonPath('stats.revenue', 100)->assertJsonPath('stats.units_sold', 2);
    }

    public function test_a_line_gets_one_active_return_and_completion_resolves_its_ticket(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'return-one@example.test', 'password' => 'password123']);
        $admin = Admin::create(['name' => 'Super', 'email' => 'return-one-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $order = $this->order('RETURN-ONE', $customer->id);
        $item = OrderItem::create(['order_id' => $order->id, 'product_name' => 'Item', 'quantity' => 2, 'unit_selling_price' => 50, 'unit_buying_price' => 20, 'line_subtotal' => 100, 'line_cost' => 40, 'line_profit' => 60, 'fulfillment_status' => 'delivered']);
        $ticket = SupportTicket::create(['customer_id' => $customer->id, 'order_id' => $order->id, 'category' => 'Return', 'subject' => 'Return request', 'status' => 'open', 'reference' => 'SUP-RETURN']);
        $token = $customer->createToken('test', ['customer:basic'])->plainTextToken;
        $returnId = $this->withToken($token)->postJson('/api/customers/return-requests', ['order_item_id' => $item->id, 'support_ticket_id' => $ticket->id, 'type' => 'refund', 'quantity' => 1, 'reason' => 'Damaged'])->assertCreated()->json('id');
        $this->withToken($token)->postJson('/api/customers/return-requests', ['order_item_id' => $item->id, 'type' => 'refund', 'quantity' => 1, 'reason' => 'Again'])->assertUnprocessable()->assertJsonValidationErrors('order_item_id');
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/return-requests/{$returnId}", ['status' => 'approved'])->assertOk();
        $this->withToken($admin->createToken('test-2', ['admin'])->plainTextToken)->postJson("/api/admin/return-requests/{$returnId}", ['status' => 'received'])->assertOk();
        $this->withToken($admin->createToken('test-3', ['admin'])->plainTextToken)->postJson("/api/admin/return-requests/{$returnId}", ['status' => 'refunded', 'refund_amount' => 50])->assertOk();
        $this->assertSame('resolved', $ticket->fresh()->status);
    }

    private function order(string $number, ?int $customerId = null): Order
    {
        return Order::create(['order_number' => $number, 'customer_id' => $customerId, 'refund_ownership_verified' => $customerId !== null, 'status' => 'delivered', 'payment_status' => 'paid', 'subtotal' => 100, 'total' => 100, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
    }
}
