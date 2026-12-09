<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Models\Seller;
use App\Models\SellerStaff;
use App\Models\Store;
use App\Services\SteadfastService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class DefaultOrderNoteTest extends TestCase
{
    use RefreshDatabase;

    public function test_store_owner_staff_admin_and_house_store_can_save_the_default_order_note(): void
    {
        $seller = $this->seller();
        $ownerToken = $seller->createToken('test', ['seller:basic'])->plainTextToken;
        $this->withToken($ownerToken)->postJson('/api/seller/store', ['default_order_note' => 'Call before delivery'])
            ->assertOk()->assertJsonPath('seller.default_order_note', 'Call before delivery');
        $this->withToken($ownerToken)->getJson('/api/sellers/me')
            ->assertOk()->assertJsonPath('default_order_note', 'Call before delivery');

        $staff = SellerStaff::create(['seller_id' => $seller->id, 'name' => 'Store staff', 'email' => 'note-staff@example.test', 'password' => 'password123', 'status' => 'active']);
        $staffToken = $staff->createToken('test', ['seller:basic'])->plainTextToken;
        $this->withToken($staffToken)->postJson('/api/seller/store', ['default_order_note' => 'Handle with care'])
            ->assertOk()->assertJsonPath('seller.default_order_note', 'Handle with care');

        $admin = Admin::create(['name' => 'Admin', 'email' => 'note-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $adminToken = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $this->withToken($adminToken)->postJson("/api/admin/sellers/{$seller->id}", [
            'store_name' => $seller->store_name,
            'sku_prefix' => 'NOTE',
            'email' => $seller->email,
            'phone' => $seller->phone,
            'address_line' => 'House 1',
            'address_area' => 'Gulshan',
            'address_district' => 'Dhaka',
            'commission_rate' => 8,
            'default_order_note' => 'Admin courier note',
        ])->assertOk()->assertJsonPath('default_order_note', 'Admin courier note');
        $this->withToken($adminToken)->getJson("/api/admin/sellers/{$seller->id}")
            ->assertOk()->assertJsonPath('default_order_note', 'Admin courier note');
        $this->withToken($adminToken)->postJson('/api/admin/house-store', ['default_order_note' => 'NEXF courier note'])
            ->assertOk()->assertJsonPath('default_order_note', 'NEXF courier note');
        $this->withToken($adminToken)->getJson('/api/admin/house-store')
            ->assertOk()->assertJsonPath('default_order_note', 'NEXF courier note');

        $this->withToken($ownerToken)->postJson('/api/seller/store', ['default_order_note' => ''])
            ->assertOk()->assertJsonPath('seller.default_order_note', null);
    }

    public function test_steadfast_uses_the_shipping_stores_note_and_preserves_it_when_combined_note_is_long(): void
    {
        config(['services.steadfast.api_key' => 'house-key', 'services.steadfast.secret_key' => 'house-secret', 'services.steadfast.base_url' => 'https://steadfast.test/api/v1']);
        $houseNote = str_repeat('H', 200);
        Store::create(['setup_key' => Store::PRIMARY_KEY, 'name' => 'NEXF', 'default_order_note' => $houseNote]);
        $customerNote = str_repeat('C', 400);
        $houseOrder = $this->order('NOTE-HOUSE', $customerNote);
        $houseGroup = $this->group($houseOrder, 'NOTE-HOUSE-NEXF', 'nexf');

        $seller = $this->seller(['default_order_note' => 'Seller instruction']);
        $seller->forceFill(['steadfast_api_key' => 'seller-key', 'steadfast_secret_key' => 'seller-secret', 'steadfast_connected_at' => now()])->save();
        $sellerOrder = $this->order('NOTE-SELLER', 'Customer instruction');
        $sellerGroup = $this->group($sellerOrder, 'NOTE-SELLER-STORE', 'seller', $seller->id);

        Http::fake(['steadfast.test/*' => Http::response(['status' => 200, 'consignment' => ['consignment_id' => 1, 'tracking_code' => 'TRACK-1']])]);
        app(SteadfastService::class)->createConsignment($houseGroup);
        app(SteadfastService::class)->createConsignment($sellerGroup);

        $expectedHouseNote = str_repeat('C', 277).' | '.$houseNote;
        Http::assertSent(fn ($request) => $request['invoice'] === 'NOTE-HOUSE-NEXF' && $request['note'] === $expectedHouseNote && mb_strlen($request['note']) === 480);
        Http::assertSent(fn ($request) => $request['invoice'] === 'NOTE-SELLER-STORE' && $request['note'] === 'Customer instruction | Seller instruction');
        $this->assertSame($customerNote, $houseOrder->fresh()->notes);
    }

    private function seller(array $attributes = []): Seller
    {
        return Seller::create($attributes + [
            'seller_name' => 'Store owner',
            'email' => 'note-store@example.test',
            'phone' => '01712345678',
            'store_name' => 'Note Store',
            'store_slug' => 'note-store',
            'kyc_type' => 'nid',
            'kyc_number' => 'note-kyc',
            'kyc_document_url' => 'https://example.test/nid',
            'product_category' => 'General',
            'status' => 'approved',
            'is_active' => true,
            'password' => 'password123',
        ]);
    }

    private function order(string $number, string $notes): Order
    {
        return Order::create([
            'order_number' => $number,
            'status' => 'packed',
            'payment_status' => 'paid',
            'subtotal' => 100,
            'total' => 100,
            'shipping_name' => 'Buyer',
            'shipping_phone' => '01712345678',
            'shipping_address' => 'Dhaka',
            'notes' => $notes,
        ]);
    }

    private function group(Order $order, string $number, string $shipsBy, ?int $sellerId = null): OrderStoreGroup
    {
        $group = OrderStoreGroup::create(['order_id' => $order->id, 'number' => $number, 'seller_id' => $sellerId, 'ships_by' => $shipsBy, 'store_name' => 'Store', 'subtotal' => 100, 'shipping_charge' => 0]);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'seller_id' => $sellerId, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'fulfillment_status' => 'packed']);

        return $group;
    }
}
