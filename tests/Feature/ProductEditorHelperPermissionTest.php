<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Seller;
use App\Models\SellerStaff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProductEditorHelperPermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_house_and_store_product_editors_can_create_catalogue_options_without_taxonomy_management(): void
    {
        $houseStaff = Admin::create(['name' => 'House staff', 'email' => 'helper-house@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $houseToken = $houseStaff->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($houseToken)->postJson('/api/admin/product-brands', ['name' => 'House brand'])->assertCreated();
        $this->withToken($houseToken)->postJson('/api/admin/product-tags', ['name' => 'House tag'])->assertCreated();
        $this->withToken($houseToken)->postJson('/api/admin/product-category-options', ['name' => 'House category'])->assertCreated();

        $seller = Seller::create(['seller_name' => 'Owner', 'store_name' => 'Helper store', 'store_slug' => 'helper-store', 'email' => 'helper-owner@example.test', 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
        $staff = SellerStaff::create(['seller_id' => $seller->id, 'name' => 'Store staff', 'email' => 'helper-staff@example.test', 'password' => 'password123', 'status' => 'active']);
        $staffToken = $staff->createToken('test', ['seller'])->plainTextToken;
        $this->withToken($staffToken)->postJson('/api/seller/product-brands', ['name' => 'Store brand'])->assertCreated();
        $this->withToken($staffToken)->postJson('/api/seller/product-tags', ['name' => 'Store tag'])->assertCreated();
        $this->withToken($staffToken)->postJson('/api/seller/product-category-options', ['name' => 'Store category'])->assertCreated();
    }
}
