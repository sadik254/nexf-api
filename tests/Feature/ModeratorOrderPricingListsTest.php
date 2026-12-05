<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Coupon;
use App\Models\ProductCollection;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModeratorOrderPricingListsTest extends TestCase
{
    use RefreshDatabase;

    public function test_moderator_can_read_only_house_and_sitewide_pricing_lists(): void
    {
        $moderator = Admin::create(['name' => 'Moderator', 'email' => 'pricing-lists-moderator@example.test', 'password' => 'password123', 'role' => 'moderator', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Owner', 'store_name' => 'Other Store', 'store_slug' => 'pricing-other-store', 'email' => 'pricing-lists-seller@example.test', 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
        Coupon::create(['code' => 'SITEWIDE', 'discount_type' => 'fixed', 'discount_value' => 10, 'is_active' => true]);
        Coupon::create(['code' => 'STOREONLY', 'seller_id' => $seller->id, 'discount_type' => 'fixed', 'discount_value' => 10, 'is_active' => true]);
        ProductCollection::create(['name' => 'Sitewide collection', 'slug' => 'sitewide-pricing-collection']);
        ProductCollection::create(['seller_id' => $seller->id, 'name' => 'Store collection', 'slug' => 'store-pricing-collection']);
        $token = $moderator->createToken('test', ['admin'])->plainTextToken;

        $this->withToken($token)->getJson('/api/admin/coupons?per_page=100')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.code', 'SITEWIDE');
        $this->withToken($token)->getJson('/api/admin/collections?per_page=100')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.name', 'Sitewide collection');
        $this->withToken($token)->postJson('/api/admin/coupons', ['code' => 'NOPE'])->assertForbidden();
        $this->withToken($token)->postJson('/api/admin/collections', ['name' => 'Nope'])->assertForbidden();
    }
}
