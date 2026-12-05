<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderPlacementOriginTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_seller_order_reads_include_the_placement_origin(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'origin-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Seller', 'store_name' => 'Origin Store', 'store_slug' => 'origin-store', 'email' => 'origin-seller@example.test', 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
        $console = $this->order('NEXF-CONSOLE-ORIGIN', 'console', $admin->id);
        $web = $this->order('NEXF-WEB-ORIGIN');
        OrderItem::create(['order_id' => $console->id, 'seller_id' => $seller->id, 'product_name' => 'Store item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'fulfillment_status' => 'pending']);

        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->getJson('/api/admin/orders?per_page=10')
            ->assertOk()->assertJsonFragment(['order_number' => 'NEXF-CONSOLE-ORIGIN', 'placed_in' => 'console'])
            ->assertJsonFragment(['order_number' => 'NEXF-WEB-ORIGIN', 'placed_in' => 'web']);
        $this->withToken($seller->createToken('test', ['seller'])->plainTextToken)->getJson('/api/seller/orders?per_page=10')
            ->assertOk()->assertJsonFragment(['order_number' => 'NEXF-CONSOLE-ORIGIN', 'placed_in' => 'console']);
        $this->withToken($admin->createToken('detail', ['admin'])->plainTextToken)->getJson("/api/admin/orders/{$console->id}")
            ->assertOk()->assertJsonPath('placed_in', 'console');
        $this->withToken($seller->createToken('detail', ['seller'])->plainTextToken)->getJson("/api/seller/orders/{$console->id}")
            ->assertOk()->assertJsonPath('placed_in', 'console');
    }

    public function test_legacy_orders_fall_back_to_the_creator_when_the_origin_was_not_stored(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'legacy-origin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $legacyConsole = $this->order('NEXF-LEGACY-CONSOLE', null, $admin->id);
        $legacyWeb = $this->order('NEXF-LEGACY-WEB');

        $this->assertSame('console', $legacyConsole->placed_in);
        $this->assertSame('web', $legacyWeb->placed_in);
    }

    private function order(string $number, ?string $placedIn = null, ?int $creatorId = null): Order
    {
        return Order::create(['order_number' => $number, 'placed_in' => $placedIn, 'created_by_admin_id' => $creatorId, 'status' => 'pending', 'payment_status' => 'unpaid', 'payment_method_code' => 'cod', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka']);
    }
}
