<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Store;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderListPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_order_list_does_not_query_house_store_for_every_order_when_it_is_missing(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'perf@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        Store::query()->delete();
        for ($i = 0; $i < 100; $i++) {
            $order = Order::create(['order_number' => 'PERF-'.$i, 'status' => 'confirmed', 'payment_status' => 'unpaid', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
            OrderItem::create(['order_id' => $order->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'confirmed']);
        }
        $queries = [];
        DB::listen(function ($event) use (&$queries): void { $queries[] = $event->sql; });
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->getJson('/api/admin/orders?per_page=100')->assertOk()->assertJsonCount(100, 'data');
        $storeQueries = collect($queries)->filter(fn ($sql) => str_contains(strtolower($sql), 'from "stores"'))->count();
        $this->assertLessThanOrEqual(1, $storeQueries, "House store was queried {$storeQueries} times.");
        $this->assertLessThanOrEqual(25, count($queries), 'Unexpected query count: '.count($queries));
        $this->artisan('orders:profile-list', ['--admin' => $admin->id, '--per-page' => 100])
            ->expectsOutputToContain('Orders returned: 100')
            ->expectsOutputToContain('Database queries:')
            ->expectsOutputToContain('Controller and JSON encoding:')
            ->assertSuccessful();
    }
}
