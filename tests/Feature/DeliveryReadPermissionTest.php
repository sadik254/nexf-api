<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Seller;
use App\Models\SellerStaff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DeliveryReadPermissionTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_takers_can_read_delivery_data_but_staff_cannot_change_it(): void
    {
        $seller = Seller::create(['seller_name' => 'Owner', 'email' => 'delivery-owner@example.test', 'store_name' => 'Delivery Store', 'store_slug' => 'delivery-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $staff = SellerStaff::create(['seller_id' => $seller->id, 'name' => 'Staff', 'email' => 'delivery-staff@example.test', 'password' => 'password123', 'status' => 'active']);
        $sellerStaffToken = $staff->createToken('test', ['seller'])->plainTextToken;
        $moderator = Admin::create(['name' => 'Moderator', 'email' => 'delivery-mod@example.test', 'password' => 'password123', 'role' => 'moderator', 'is_active' => true]);
        $moderatorToken = $moderator->createToken('test', ['admin'])->plainTextToken;

        $this->withToken($sellerStaffToken)->getJson('/api/seller/delivery-group')->assertOk();
        $this->withToken($sellerStaffToken)->getJson('/api/seller/delivery-rates')->assertOk();
        $this->withToken($sellerStaffToken)->postJson('/api/seller/delivery-rates', ['rates' => []])->assertForbidden();
        $this->withToken($moderatorToken)->getJson('/api/admin/delivery-groups')->assertOk();
        $this->withToken($moderatorToken)->getJson('/api/admin/platform-delivery-rates')->assertOk();
    }
}
