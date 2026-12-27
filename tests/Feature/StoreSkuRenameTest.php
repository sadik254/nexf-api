<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariation;
use App\Models\Seller;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class StoreSkuRenameTest extends TestCase
{
    use RefreshDatabase;

    public function test_first_or_unchanged_house_code_does_not_rename_skus(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'first-sku@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Category', 'slug' => 'first-sku']);
        $store = Store::create(['setup_key' => Store::PRIMARY_KEY, 'name' => 'NEXF']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Item', 'slug' => 'first-sku-item', 'product_type' => 'simple', 'status' => 'draft', 'sku' => 'ABCD-ONE']);
        $this->withToken($token)->postJson('/api/admin/house-store', ['sku_prefix' => 'WXYZ'])->assertOk();
        $this->assertSame('ABCD-ONE', $product->fresh()->sku);
        $store->update(['sku_prefix' => 'ABCD']);
        $this->withToken($token)->postJson('/api/admin/house-store', ['sku_prefix' => 'abcd'])->assertOk();
        $this->assertSame('ABCD-ONE', $product->fresh()->sku);
    }

    public function test_house_rename_rolls_back_if_target_product_sku_exists(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'conflict-sku@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Category', 'slug' => 'conflict-sku']);
        $store = Store::create(['setup_key' => Store::PRIMARY_KEY, 'name' => 'NEXF', 'sku_prefix' => 'ABCD']);
        $first = Product::create(['category_id' => $category->id, 'name' => 'First', 'slug' => 'conflict-first', 'product_type' => 'simple', 'status' => 'draft', 'sku' => 'ABCD-ONE']);
        Product::create(['category_id' => $category->id, 'name' => 'Second', 'slug' => 'conflict-second', 'product_type' => 'simple', 'status' => 'draft', 'sku' => 'wxyz-one']);
        $this->withToken($token)->postJson('/api/admin/house-store', ['sku_prefix' => 'WXYZ', 'store_name' => 'Changed'])->assertUnprocessable()->assertJsonPath('errors.sku_prefix.0', 'WXYZ-ONE is already used by another product. Change that SKU first.');
        $this->assertSame('ABCD', $store->fresh()->sku_prefix);
        $this->assertSame('NEXF', $store->fresh()->name);
        $this->assertSame('ABCD-ONE', $first->fresh()->sku);
    }

    public function test_house_rename_is_scoped_and_keeps_order_snapshots(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'house-skus@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Category', 'slug' => 'house-skus']);
        Store::create(['setup_key' => Store::PRIMARY_KEY, 'name' => 'NEXF', 'sku_prefix' => 'ABCD']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'House', 'slug' => 'house-sku', 'product_type' => 'simple', 'status' => 'draft', 'sku' => 'abcd-TEE']);
        $variant = ProductVariation::create(['product_id' => $product->id, 'sku' => 'AbCd-RED', 'attributes' => []]);
        $unassigned = Product::create(['category_id' => $category->id, 'name' => 'Unassigned', 'slug' => 'unassigned-sku', 'product_type' => 'simple', 'status' => 'draft', 'sku' => 'ABCD-OTHER', 'owner_unassigned' => true]);
        $order = Order::create(['order_number' => 'SKU-ORDER', 'status' => 'confirmed', 'subtotal' => 1, 'total' => 1, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $item = OrderItem::create(['order_id' => $order->id, 'product_name' => 'House', 'sku' => 'ABCD-TEE', 'quantity' => 1, 'unit_selling_price' => 1, 'unit_buying_price' => 0, 'line_subtotal' => 1, 'line_cost' => 0, 'line_profit' => 1, 'fulfillment_status' => 'confirmed']);
        $this->withToken($token)->postJson('/api/admin/house-store', ['sku_prefix' => 'wxyz'])->assertOk()->assertJsonPath('sku_prefix', 'WXYZ');
        $this->assertSame('WXYZ-TEE', $product->fresh()->sku);
        $this->assertSame('WXYZ-RED', $variant->fresh()->sku);
        $this->assertSame('ABCD-OTHER', $unassigned->fresh()->sku);
        $this->assertSame('ABCD-TEE', $item->fresh()->sku);
    }

    public function test_seller_rename_rolls_back_on_a_variation_conflict(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'seller-skus@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $seller = Seller::create(['seller_name' => 'Owner', 'email' => 'owner-skus@example.test', 'phone' => '01712345678', 'store_name' => 'Store', 'store_slug' => 'store-skus', 'sku_prefix' => 'ABCD', 'address_line' => 'Line', 'address_area' => 'Area', 'address_district' => 'Dhaka', 'commission_rate' => 8, 'status' => 'approved', 'is_active' => true]);
        $category = ProductCategory::create(['name' => 'Category', 'slug' => 'seller-skus']);
        $product = Product::create(['seller_id' => $seller->id, 'category_id' => $category->id, 'name' => 'Seller', 'slug' => 'seller-sku', 'product_type' => 'simple', 'status' => 'active', 'sku' => 'ABCD-TEE']);
        $variant = ProductVariation::create(['product_id' => $product->id, 'sku' => 'ABCD-RED', 'attributes' => []]);
        $other = Product::create(['category_id' => $category->id, 'name' => 'Other', 'slug' => 'other-sku', 'product_type' => 'simple', 'status' => 'draft', 'sku' => 'WXYZ-RED']);
        $data = ['store_name' => 'Store', 'sku_prefix' => 'WXYZ', 'email' => $seller->email, 'phone' => '01712345678', 'address_line' => 'Line', 'address_area' => 'Area', 'address_district' => 'Dhaka', 'commission_rate' => 8];
        $this->withToken($token)->postJson("/api/admin/sellers/{$seller->id}", $data)->assertUnprocessable()->assertJsonValidationErrors('sku_prefix');
        $this->assertSame('ABCD', $seller->fresh()->sku_prefix);
        $this->assertSame('ABCD-TEE', $product->fresh()->sku);
        $this->assertSame('ABCD-RED', $variant->fresh()->sku);
        $other->update(['sku' => 'OTHER']);
        $this->withToken($token)->postJson("/api/admin/sellers/{$seller->id}", $data)->assertOk()->assertJsonPath('sku_prefix', 'WXYZ');
        $this->assertSame('WXYZ-TEE', $product->fresh()->sku);
        $this->assertSame('WXYZ-RED', $variant->fresh()->sku);
    }
}
