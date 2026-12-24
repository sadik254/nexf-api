<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ConsoleNotification;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\ProductVariation;
use App\Services\InventoryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class InventoryStockAlertTest extends TestCase
{
    use RefreshDatabase;

    public function test_stock_alerts_use_total_product_stock_and_a_later_sell_out_is_new(): void
    {
        $admin = Admin::create(['name' => 'Inventory admin', 'email' => 'inventory-alert@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $category = ProductCategory::create(['name' => 'Stock alerts', 'slug' => 'stock-alerts']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Canvas bag', 'slug' => 'canvas-bag', 'product_type' => 'simple', 'status' => 'active', 'default_selling_price' => 100]);
        ProductLot::create(['product_id' => $product->id, 'lot_number' => 'OLDER', 'buying_price' => 40, 'selling_price' => 100, 'quantity' => 3, 'quantity_remaining' => 3, 'received_at' => now()->subDay()]);
        ProductLot::create(['product_id' => $product->id, 'lot_number' => 'NEWER', 'buying_price' => 40, 'selling_price' => 100, 'quantity' => 5, 'quantity_remaining' => 5, 'received_at' => now()]);

        $inventory = app(InventoryService::class);
        $inventory->consumeProduct($product, 3, null);

        $this->assertDatabaseHas('console_notifications', [
            'recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'restock_low',
            'title' => 'Low stock: Canvas bag', 'body' => '5 left in stock.',
        ]);
        $this->assertDatabaseMissing('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'out_of_stock']);

        $inventory->consumeProduct($product, 5, null);
        $this->assertDatabaseHas('console_notifications', [
            'recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'out_of_stock',
            'title' => 'Out of stock: Canvas bag', 'body' => 'No stock left.',
        ]);
        $this->assertSame(1, ConsoleNotification::where('recipient_type', 'admin')->where('recipient_id', $admin->id)->where('type', 'out_of_stock')->count());

        ProductLot::create(['product_id' => $product->id, 'lot_number' => 'RESTOCK', 'buying_price' => 45, 'selling_price' => 100, 'quantity' => 2, 'quantity_remaining' => 2, 'received_at' => now()->addMinute()]);
        $inventory->consumeProduct($product, 2, null);
        $this->assertSame(1, ConsoleNotification::where('recipient_type', 'admin')->where('recipient_id', $admin->id)->where('type', 'out_of_stock')->count());

        ProductLot::create(['product_id' => $product->id, 'lot_number' => 'FULL-RESTOCK', 'buying_price' => 45, 'selling_price' => 100, 'quantity' => 6, 'quantity_remaining' => 6]);
        $inventory->consumeProduct($product, 6, null);
        $this->assertSame(2, ConsoleNotification::where('recipient_type', 'admin')->where('recipient_id', $admin->id)->where('type', 'out_of_stock')->count());
    }

    public function test_only_one_low_alert_is_sent_until_stock_is_restored_above_five(): void
    {
        $admin = Admin::create(['name' => 'Inventory admin', 'email' => 'inventory-cycle@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $category = ProductCategory::create(['name' => 'Cycle alerts', 'slug' => 'cycle-alerts']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Hat', 'slug' => 'cycle-hat', 'product_type' => 'simple', 'status' => 'active', 'default_selling_price' => 100]);
        $lot = ProductLot::create(['product_id' => $product->id, 'lot_number' => 'HAT', 'buying_price' => 40, 'selling_price' => 100, 'quantity' => 5, 'quantity_remaining' => 5]);
        $inventory = app(InventoryService::class);
        $inventory->consumeProduct($product, 1, null);
        $inventory->consumeProduct($product, 1, null);
        $inventory->consumeProduct($product, 3, null);
        $alerts = fn ($type) => ConsoleNotification::where('recipient_type', 'admin')->where('recipient_id', $admin->id)->where('type', $type)->count();
        $this->assertSame(1, $alerts('restock_low'));
        $this->assertSame(1, $alerts('out_of_stock'));
        $lot->fresh()->increment('quantity_remaining', 3);
        $inventory->consumeProduct($product, 3, null);
        $this->assertSame(1, $alerts('out_of_stock'));
        $lot->fresh()->increment('quantity_remaining', 6);
        $inventory->consumeProduct($product, 1, null);
        $inventory->consumeProduct($product, 5, null);
        $this->assertSame(2, $alerts('restock_low'));
        $this->assertSame(2, $alerts('out_of_stock'));
    }

    public function test_out_of_stock_variation_names_the_selected_options(): void
    {
        $admin = Admin::create(['name' => 'Variation admin', 'email' => 'variation-alert@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $category = ProductCategory::create(['name' => 'Variation alerts', 'slug' => 'variation-alerts']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Panjabi', 'slug' => 'alert-panjabi', 'product_type' => 'variable', 'status' => 'active', 'default_selling_price' => 100,
            'option_groups' => [
                ['key' => 'color', 'label' => 'Colour', 'values' => [['value' => 'blue', 'label' => 'Blue']]],
                ['key' => 'size', 'label' => 'Size', 'values' => [['value' => 'xl', 'label' => 'XL']]],
            ],
        ]);
        $variation = ProductVariation::create(['product_id' => $product->id, 'attributes' => ['color' => 'blue', 'size' => 'xl'], 'default_selling_price' => 100, 'is_active' => true]);
        $lot = ProductLot::create(['variation_id' => $variation->id, 'lot_number' => 'BLUE-XL', 'buying_price' => 40, 'selling_price' => 100, 'quantity' => 1, 'quantity_remaining' => 1]);

        app(InventoryService::class)->consumeVariation($variation, 1, null);

        $this->assertDatabaseHas('console_notifications', [
            'recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'out_of_stock',
            'title' => 'Out of stock: Panjabi (Blue / XL)', 'body' => 'No stock left.',
        ]);
        $lot->fresh()->update(['quantity_remaining' => 6]);
        app(InventoryService::class)->consumeVariation($variation, 6, null);
        $this->assertSame(2, ConsoleNotification::where('recipient_type', 'admin')->where('recipient_id', $admin->id)->where('type', 'out_of_stock')->count());
    }
}
