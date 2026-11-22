<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\MarketingGroup;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\ShippingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MarketingAttributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_checkout_freezes_a_house_group_purchase_from_saved_order_amounts(): void
    {
        $customer = Customer::create(['name' => 'Pixel buyer', 'email' => 'pixel@example.test', 'password' => 'password123']);
        $category = ProductCategory::create(['name' => 'Pixels', 'slug' => 'pixels']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Pixel product', 'slug' => 'pixel-product', 'product_type' => 'simple', 'status' => 'active', 'default_selling_price' => 100]);
        ProductLot::create(['product_id' => $product->id, 'lot_number' => 'PIXEL-1', 'buying_price' => 40, 'selling_price' => 100, 'quantity' => 2, 'quantity_remaining' => 2]);
        $payment = PaymentMethod::create(['name' => 'Cash on Delivery', 'code' => 'cod', 'is_active' => true]);
        $shipping = ShippingMethod::create(['name' => 'Outside Dhaka', 'code' => 'outside_dhaka', 'charge' => 20, 'currency' => 'BDT', 'is_active' => true]);
        $group = MarketingGroup::create(['name' => 'NEXF', 'pixel_id' => '1234567890', 'includes_house' => true, 'is_active' => true]);
        $token = $customer->createToken('test', ['customer:basic'])->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/customers/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method_id' => $payment->id, 'shipping_method_id' => $shipping->id,
            'shipping_name' => 'Pixel buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka',
            'marketing' => ['consent' => true, 'event_ids' => [(string) $group->id => 'purchase-test-1']],
        ])->assertCreated();

        $response->assertJsonPath('marketing_attributions.0.group_id', $group->id)
            ->assertJsonPath('marketing_attributions.0.event_id', 'purchase-test-1')
            ->assertJsonPath('marketing_attributions.0.value', 120)
            ->assertJsonPath('marketing_attributions.0.contents.0.id', (string) $product->id);
        $this->assertDatabaseHas('order_marketing_attributions', ['marketing_group_id' => $group->id, 'event_id' => 'purchase-test-1', 'value' => 120, 'status' => 'browser_only']);
    }
}
