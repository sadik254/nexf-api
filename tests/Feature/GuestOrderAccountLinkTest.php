<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\ShippingMethod;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class GuestOrderAccountLinkTest extends TestCase
{
    use RefreshDatabase;

    public function test_console_guest_orders_link_a_unique_verified_customer_by_phone(): void
    {
        [$product, $payment, $shipping] = $this->checkoutFixtures();
        $customer = $this->verifiedCustomer();
        $admin = Admin::create(['name' => 'Order admin', 'email' => 'order-link-admin@example.test', 'password' => 'password123', 'role' => 'admin']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/admin/orders', $this->payload($product, $payment, $shipping, ['shipping_email' => 'someone-else@example.test']))
            ->assertCreated()
            ->assertJsonPath('order.customer_id', $customer->id)
            ->assertJsonPath('order.is_guest', false);

        $this->assertDatabaseHas('orders', ['id' => $response->json('order.id'), 'customer_id' => $customer->id, 'is_guest' => false]);
    }

    public function test_public_guest_checkout_requires_matching_phone_and_email(): void
    {
        config(['services.turnstile.secret_key' => 'test-secret']);
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
        [$product, $payment, $shipping] = $this->checkoutFixtures();
        $customer = $this->verifiedCustomer();

        $this->postJson('/api/guest/orders', $this->payload($product, $payment, $shipping, ['shipping_email' => 'other@example.test']))
            ->assertCreated()->assertJsonPath('order.customer_id', null)->assertJsonPath('order.is_guest', true);

        $this->postJson('/api/guest/orders', $this->payload($product, $payment, $shipping, ['shipping_email' => 'BUYER@EXAMPLE.TEST']))
            ->assertCreated()->assertJsonPath('order.customer_id', $customer->id)->assertJsonPath('order.is_guest', false);
    }

    public function test_guest_checkout_cannot_spend_a_matching_customers_wallet(): void
    {
        config(['services.turnstile.secret_key' => 'test-secret']);
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
        [$product, $payment, $shipping] = $this->checkoutFixtures();
        $customer = $this->verifiedCustomer();
        \App\Models\CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'credit', 'kind' => 'refund', 'bucket' => 'withdrawable', 'amount' => 500, 'description' => 'Balance']);
        $this->postJson('/api/guest/orders', $this->payload($product, $payment, $shipping, ['shipping_email' => 'buyer@example.test', 'use_wallet' => true]))
            ->assertUnprocessable()->assertJsonValidationErrors('payment_method_id');
        $this->assertEquals(500, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
    }

    public function test_guest_checkout_does_not_collect_a_matching_customers_previous_balance(): void
    {
        config(['services.turnstile.secret_key' => 'test-secret']);
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
        [$product, $payment, $shipping] = $this->checkoutFixtures();
        $customer = $this->verifiedCustomer();
        \App\Models\CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'refund_correction', 'bucket' => 'reward', 'amount' => 100, 'description' => 'Correction']);
        $this->postJson('/api/guest/orders', $this->payload($product, $payment, $shipping, ['shipping_email' => 'buyer@example.test']))
            ->assertCreated()->assertJsonPath('order.customer_id', $customer->id)->assertJsonPath('order.previous_balance', '0.00')->assertJsonPath('order.payable', 160);
        $this->assertEquals(-100, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
    }

    public function test_console_line_replacement_links_an_order_that_remains_guest(): void
    {
        [$product, $payment, $shipping] = $this->checkoutFixtures();
        $admin = Admin::create(['name' => 'Order admin', 'email' => 'replace-link-admin@example.test', 'password' => 'password123', 'role' => 'admin']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $payload = $this->payload($product, $payment, $shipping);
        $orderId = $this->withToken($token)->postJson('/api/admin/orders', $payload)
            ->assertCreated()->assertJsonPath('order.is_guest', true)->json('order.id');
        $customer = $this->verifiedCustomer();

        $this->withToken($token)->postJson("/api/admin/orders/{$orderId}", $payload)
            ->assertOk()->assertJsonPath('order.customer_id', $customer->id)->assertJsonPath('order.is_guest', false);
    }

    private function verifiedCustomer(): Customer
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'buyer@example.test', 'phone' => '+8801712345678', 'password' => 'password123']);
        $customer->forceFill(['email_verified_at' => now()])->save();
        return $customer;
    }

    private function checkoutFixtures(): array
    {
        $category = ProductCategory::create(['name' => 'Category', 'slug' => 'guest-link-category']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Guest Link Item', 'slug' => 'guest-link-item', 'product_type' => 'simple', 'status' => 'active', 'default_selling_price' => 100]);
        ProductLot::create(['product_id' => $product->id, 'lot_number' => 'GUEST-LINK', 'buying_price' => 50, 'selling_price' => 100, 'quantity' => 5, 'quantity_remaining' => 5]);
        $payment = PaymentMethod::create(['name' => 'Cash on Delivery', 'code' => 'cod', 'is_active' => true]);
        $shipping = ShippingMethod::create(['name' => 'Inside Dhaka', 'code' => 'inside_dhaka', 'charge' => 60, 'currency' => 'BDT', 'is_active' => true]);
        return [$product, $payment, $shipping];
    }

    private function payload(Product $product, PaymentMethod $payment, ShippingMethod $shipping, array $extra = []): array
    {
        return array_merge([
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method_id' => $payment->id,
            'shipping_method_id' => $shipping->id,
            'shipping_name' => 'Buyer',
            'shipping_phone' => '01712345678',
            'shipping_address' => '12 Road, Dhaka',
            'turnstile_token' => 'verified',
        ], $extra);
    }
}
