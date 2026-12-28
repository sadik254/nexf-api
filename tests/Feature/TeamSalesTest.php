<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeamSalesTest extends TestCase
{
    use RefreshDatabase;

    public function test_partial_parcel_uses_confirmed_collection_and_omits_unknown_amounts(): void
    {
        $owner = Admin::create(['name' => 'Owner', 'email' => 'team-partial@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $this->order($owner, 'TEAM-PARTIAL', 'delivered', 1000, now());
        $order = Order::where('order_number', 'TEAM-PARTIAL')->firstOrFail();
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'TEAM-PARTIAL-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 1000, 'shipping_charge' => 0, 'prepaid_amount' => 100, 'delivery_result' => 'partial']);
        $today = now('Asia/Dhaka')->toDateString();
        $token = $owner->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($token)->getJson("/api/admin/team-sales?from={$today}&to={$today}")->assertOk()->assertJsonPath('people.0.sales', 0);
        $group->update(['collected_amount' => 400]);
        $order->update(['refunded_amount' => 50]);
        $this->withToken($token)->getJson("/api/admin/team-sales?from={$today}&to={$today}")->assertOk()->assertJsonPath('people.0.sales', 450);
    }

    public function test_team_sales_groups_console_created_orders_and_excludes_cancelled_sales(): void
    {
        $owner = Admin::create(['name' => 'Owner', 'email' => 'team-owner@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $moderator = Admin::create(['name' => 'Rafi', 'email' => 'team-moderator@example.test', 'password' => 'password123', 'role' => 'moderator', 'is_active' => true]);
        $this->order($moderator, 'NEXF-TEAM-1', 'delivered', 100, now());
        $this->order($moderator, 'NEXF-TEAM-2', 'completed', 200, now());
        $this->order($moderator, 'NEXF-TEAM-3', 'cancelled', 300, now());
        $this->order(null, 'NEXF-TEAM-4', 'delivered', 400, now());
        $this->order($moderator, 'NEXF-TEAM-OLD', 'delivered', 500, now()->subDays(2));

        $token = $owner->createToken('test', ['admin'])->plainTextToken;
        $today = now('Asia/Dhaka')->toDateString();
        $this->withToken($token)->getJson("/api/admin/team-sales?from={$today}&to={$today}")->assertOk()
            ->assertJsonPath('people.0.id', $moderator->id)
            ->assertJsonPath('people.0.name', 'Rafi')
            ->assertJsonPath('people.0.role', 'moderator')
            ->assertJsonPath('people.0.orders', 3)
            ->assertJsonPath('people.0.sales', 300)
            ->assertJsonPath('people.0.delivered', 2)
            ->assertJsonPath('people.0.cancelled', 1);
    }

    public function test_team_sales_requires_team_management_permission(): void
    {
        $moderator = Admin::create(['name' => 'Moderator', 'email' => 'team-forbidden@example.test', 'password' => 'password123', 'role' => 'moderator', 'is_active' => true]);
        $today = now('Asia/Dhaka')->toDateString();
        $this->withToken($moderator->createToken('test', ['admin'])->plainTextToken)->getJson("/api/admin/team-sales?from={$today}&to={$today}")->assertForbidden();
    }

    private function order(?Admin $creator, string $number, string $status, float $total, $createdAt): void
    {
        $order = Order::create([
            'order_number' => $number, 'created_by_admin_id' => $creator?->id, 'status' => $status, 'payment_status' => 'unpaid',
            'subtotal' => $total, 'total' => $total, 'shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka',
        ]);
        $order->forceFill(['created_at' => $createdAt, 'updated_at' => $createdAt])->saveQuietly();
    }
}
