<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Order;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModeratorOrderDetailScopeTest extends TestCase
{
    use RefreshDatabase;

    public function test_moderator_cannot_open_an_order_created_by_another_login(): void
    {
        $viewer = Admin::create(['name' => 'Viewer', 'email' => 'viewer-mod@example.test', 'password' => 'password123', 'role' => 'moderator']);
        $creator = Admin::create(['name' => 'Creator', 'email' => 'creator-mod@example.test', 'password' => 'password123', 'role' => 'moderator']);
        $order = Order::create([
            'order_number' => 'MOD-PRIVATE-1', 'created_by_admin_id' => $creator->id,
            'status' => 'pending', 'payment_status' => 'unpaid', 'subtotal' => 10, 'total' => 10,
            'shipping_name' => 'Private buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka',
        ]);

        $token = $viewer->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($token)->getJson("/api/admin/orders/{$order->id}")->assertNotFound();
    }
}
