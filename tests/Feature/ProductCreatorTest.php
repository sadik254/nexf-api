<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\ProductCategory;
use App\Models\Seller;
use App\Models\SellerStaff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductCreatorTest extends TestCase
{
    use RefreshDatabase;

    public function test_product_responses_record_and_scope_the_creator(): void
    {
        $admin = Admin::create(['name' => 'NEXF Admin', 'email' => 'product-creator-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Store Owner', 'store_name' => 'Creator Store', 'store_slug' => 'creator-store', 'email' => 'product-creator-seller@example.test', 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
        $staff = SellerStaff::create(['seller_id' => $seller->id, 'name' => 'Store Staff', 'email' => 'product-creator-staff@example.test', 'password' => 'password123', 'status' => 'active']);
        $category = ProductCategory::create(['name' => 'Creator category', 'slug' => 'creator-category']);
        $adminToken = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $sellerToken = $seller->createToken('test', ['seller:basic'])->plainTextToken;
        $staffToken = $staff->createToken('test', ['seller:basic'])->plainTextToken;

        $adminProduct = $this->withToken($adminToken)->postJson('/api/admin/products', $this->payload($category, 'Admin product', ['seller_id' => $seller->id]))
            ->assertCreated()->assertJsonPath('product.created_by.name', 'NEXF Admin')->assertJsonPath('product.created_by.role', 'super_admin')->json('product');

        $ownerProduct = $this->withToken($sellerToken)->postJson('/api/seller/products', $this->payload($category, 'Owner product'))
            ->assertCreated()->assertJsonPath('product.created_by.name', 'Store Owner')->assertJsonPath('product.created_by.role', 'seller')->json('product');

        $staffProduct = $this->withToken($staffToken)->postJson('/api/seller/products', $this->payload($category, 'Staff product'))
            ->assertCreated()->assertJsonPath('product.created_by.name', 'Store Staff')->assertJsonPath('product.created_by.role', 'seller_staff')->json('product');

        $sellerRows = $this->withToken($sellerToken)->getJson('/api/seller/products?per_page=10')->assertOk()->json('data');
        $adminCreatedRow = collect($sellerRows)->firstWhere('id', $adminProduct['id']);
        $ownerCreatedRow = collect($sellerRows)->firstWhere('id', $ownerProduct['id']);
        $staffCreatedRow = collect($sellerRows)->firstWhere('id', $staffProduct['id']);

        $this->assertSame(['id' => null, 'name' => 'NEXF', 'role' => 'admin'], $adminCreatedRow['created_by']);
        $this->assertSame('Store Owner', $ownerCreatedRow['created_by']['name']);
        $this->assertSame('Store Staff', $staffCreatedRow['created_by']['name']);
    }

    private function payload(ProductCategory $category, string $name, array $extra = []): array
    {
        return $extra + ['category_id' => $category->id, 'name' => $name, 'product_type' => 'simple', 'status' => 'draft'];
    }
}
