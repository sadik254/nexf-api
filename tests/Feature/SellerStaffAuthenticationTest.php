<?php

namespace Tests\Feature;

use App\Models\Seller;
use App\Models\SellerStaff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SellerStaffAuthenticationTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_staff_can_log_in_and_load_their_session_without_a_recursive_seller_relation(): void
    {
        $seller = Seller::create(['seller_name' => 'Owner', 'store_name' => 'Staff Store', 'store_slug' => 'staff-store', 'email' => 'staff-auth-owner@example.test', 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
        $staff = SellerStaff::create(['seller_id' => $seller->id, 'name' => 'Store Worker', 'email' => 'staff-auth-worker@example.test', 'phone' => '01712345678', 'password' => 'password123', 'status' => 'active']);

        $login = $this->postJson('/api/sellers/login', ['email' => $staff->email, 'password' => 'password123'])
            ->assertOk()
            ->assertJsonPath('seller.id', $seller->id)
            ->assertJsonPath('seller.staff.id', $staff->id)
            ->assertJsonPath('seller.staff.name', 'Store Worker')
            ->json();
        $this->assertArrayNotHasKey('seller', $login['seller']['staff']);

        $me = $this->withToken($login['token'])->getJson('/api/sellers/me')
            ->assertOk()
            ->assertJsonPath('id', $seller->id)
            ->assertJsonPath('staff.id', $staff->id)
            ->assertJsonPath('staff.email', $staff->email)
            ->json();
        $this->assertArrayNotHasKey('seller', $me['staff']);
    }
}
