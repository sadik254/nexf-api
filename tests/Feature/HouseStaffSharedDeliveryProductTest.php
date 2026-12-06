<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\DeliveryGroup;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HouseStaffSharedDeliveryProductTest extends TestCase
{
    use RefreshDatabase;

    public function test_house_staff_can_manage_only_nexf_shared_group_products(): void
    {
        $staff = Admin::create(['name' => 'House staff', 'email' => 'group-house-staff@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $member = $this->seller('Group Member', 'group-member');
        $outside = $this->seller('Outside Store', 'outside-store');
        DeliveryGroup::create(['name' => 'NEXF group', 'seller_ids' => [$member->id], 'includes_house' => true, 'ships_from_seller_id' => null]);
        $category = ProductCategory::create(['name' => 'Shared products', 'slug' => 'shared-products']);
        $memberProduct = Product::create(['seller_id' => $member->id, 'category_id' => $category->id, 'name' => 'Member product', 'slug' => 'member-product', 'product_type' => 'simple', 'status' => 'draft']);
        $outsideProduct = Product::create(['seller_id' => $outside->id, 'category_id' => $category->id, 'name' => 'Outside product', 'slug' => 'outside-product', 'product_type' => 'simple', 'status' => 'draft']);
        $token = $staff->createToken('test', ['admin'])->plainTextToken;

        $created = $this->withToken($token)->postJson('/api/admin/products', [
            'seller_id' => $member->id, 'category_id' => $category->id, 'name' => 'Created for member', 'product_type' => 'simple', 'status' => 'draft',
        ])->assertCreated()->assertJsonPath('product.seller_id', $member->id)->json('product');
        $this->withToken($token)->postJson("/api/admin/products/{$memberProduct->id}", ['name' => 'Updated member product'])
            ->assertOk()->assertJsonPath('product.name', 'Updated member product');
        $this->withToken($token)->postJson("/api/admin/products/{$memberProduct->id}/lots", [
            'lot_number' => 'HOUSE-GROUP-LOT', 'buying_price' => 50, 'selling_price' => 100, 'quantity' => 2,
        ])->assertCreated();
        $this->withToken($token)->postJson("/api/admin/products/{$memberProduct->id}", ['seller_id' => null])
            ->assertOk()->assertJsonPath('product.seller_id', null);
        $this->withToken($token)->postJson("/api/admin/products/{$created['id']}", ['seller_id' => $outside->id])
            ->assertForbidden();
        $this->withToken($token)->postJson("/api/admin/products/{$outsideProduct->id}", ['name' => 'Forbidden update'])
            ->assertNotFound();
    }

    private function seller(string $name, string $slug): Seller
    {
        return Seller::create(['seller_name' => $name, 'store_name' => $name, 'store_slug' => $slug, 'email' => "{$slug}@example.test", 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
    }
}
