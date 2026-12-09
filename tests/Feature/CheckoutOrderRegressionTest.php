<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\FraudGuardBlock;
use App\Models\FraudGuardSetting;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\ShippingMethod;
use App\Services\FraudGuardService;
use Illuminate\Validation\ValidationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class CheckoutOrderRegressionTest extends TestCase
{
    use RefreshDatabase;

    public function test_guest_preview_does_not_require_turnstile_and_uses_district_rate(): void
    {
        config(['services.turnstile.secret_key' => 'configured']);
        [, $product, $payment, $inside, $outside] = $this->fixtures();

        $this->postJson('/api/guest/orders/preview', $this->payload($product, $payment, $outside) + [
            'shipping_name' => 'Guest', 'shipping_phone' => '01712345678',
            'shipping_address' => 'Dhaka', 'shipping_district' => 'Dhaka',
        ])->assertOk()
            ->assertJsonPath('shipping_method.code', 'inside_dhaka')
            ->assertJsonPath('shipping_charge', 80);
    }

    public function test_checkout_delivery_messages_keep_the_api_fields_but_use_delivery_words(): void
    {
        [, $product, $payment, $inside] = $this->fixtures();
        $payload = $this->payload($product, $payment, $inside) + [
            'shipping_name' => 'Guest', 'shipping_address' => 'Dhaka',
        ];
        $this->postJson('/api/guest/orders/preview', $payload)
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['shipping_phone' => 'The delivery phone field is required.']);

        $inside->update(['is_active' => false]);
        $this->postJson('/api/guest/orders/preview', $payload + ['shipping_phone' => '01712345678'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['checkout' => 'Selected payment or delivery method is unavailable.']);
    }

    public function test_guest_preview_uses_suburb_dhaka_for_configured_districts_and_thanas(): void
    {
        config(['services.turnstile.secret_key' => 'configured']);
        [, $product, $payment, , $outside] = $this->fixtures();
        $suburb = ShippingMethod::create(['name' => 'Suburb Dhaka', 'code' => 'suburb_dhaka', 'charge' => 110, 'currency' => 'BDT', 'is_active' => true]);

        $payload = $this->payload($product, $payment, $outside) + [
            'shipping_name' => 'Guest', 'shipping_phone' => '01712345678', 'shipping_address' => 'Address',
        ];
        $this->postJson('/api/guest/orders/preview', $payload + ['shipping_district' => 'Gazipur'])
            ->assertOk()->assertJsonPath('shipping_method.id', $suburb->id);
        $this->postJson('/api/guest/orders/preview', $payload + ['shipping_district' => 'Dhaka', 'shipping_area' => 'Savar'])
            ->assertOk()->assertJsonPath('shipping_method.id', $suburb->id);
    }

    public function test_details_only_order_update_keeps_address_parts(): void
    {
        [$customer, $product, $payment, $inside] = $this->fixtures();
        $order = Order::create([
            'order_number' => 'ADDRESS-PARTS', 'customer_id' => $customer->id,
            'payment_method_id' => $payment->id, 'shipping_method_id' => $inside->id,
            'status' => 'pending', 'payment_status' => 'unpaid', 'subtotal' => 100,
            'shipping_charge' => 80, 'discount_total' => 0, 'total' => 180,
            'shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Address',
        ]);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'address-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:orders'])->plainTextToken;

        $this->withToken($token)->postJson("/api/admin/orders/{$order->id}", [
            'shipping_area' => 'Dhanmondi', 'shipping_district' => 'Dhaka',
        ])->assertOk()
            ->assertJsonPath('order.shipping_area', 'Dhanmondi')
            ->assertJsonPath('order.shipping_district', 'Dhaka');
    }

    public function test_staff_can_create_an_order_for_a_blocked_phone(): void
    {
        [$customer, $product, $payment, $inside] = $this->fixtures();
        FraudGuardSetting::create(['enabled' => true, 'phone_blacklist' => true, 'ip_block' => true, 'device_block' => true, 'fake_number_detection' => false]);
        FraudGuardBlock::create(['kind' => 'phone', 'value' => '01712345678', 'reason' => 'Test block']);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'blocked-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:orders'])->plainTextToken;

        $this->withToken($token)->postJson('/api/admin/orders', $this->payload($product, $payment, $inside) + [
            'shipping_name' => 'Blocked Buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka',
        ])->assertCreated()->assertJsonPath('order.placed_in', 'console');
    }

    public function test_console_created_order_has_one_linked_compact_activity_entry(): void
    {
        [, $product, $payment, $inside] = $this->fixtures();
        $admin = Admin::create(['name' => 'Order taker', 'email' => 'order-taker@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:orders'])->plainTextToken;

        $order = $this->withToken($token)->postJson('/api/admin/orders', $this->payload($product, $payment, $inside) + [
            'shipping_name' => 'Guest buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka',
        ])->assertCreated()->json('order');

        $entry = AuditLog::query()->where('action', 'order.created')->sole();
        $this->assertSame($admin->id, $entry->actor_id);
        $this->assertSame($order['id'], $entry->subject_id);
        $this->assertSame($order['order_number'], $entry->subject_label);
        $this->assertSame("Created {$order['order_number']}", $entry->summary);
        $this->assertSame('Items', $entry->changes[1]['label']);
        $this->assertSame('1 item', $entry->changes[1]['to']);
    }

    public function test_preview_lists_every_automatic_discount_and_persists_each_redemption(): void
    {
        [$customer, $product, $payment, $inside] = $this->fixtures();
        Coupon::create(['code' => 'AUTO-TEN', 'name' => 'Ten off', 'is_automatic' => true, 'is_active' => true, 'discount_type' => 'fixed', 'discount_value' => 10]);
        Coupon::create(['code' => 'AUTO-TWENTY', 'name' => 'Twenty off', 'is_automatic' => true, 'is_active' => true, 'discount_type' => 'fixed', 'discount_value' => 20]);
        $token = $customer->createToken('test', ['customer:basic'])->plainTextToken;
        $payload = $this->payload($product, $payment, $inside);

        $this->withToken($token)->postJson('/api/customers/orders/preview', $payload)
            ->assertOk()
            ->assertJsonCount(2, 'applied_discounts')
            ->assertJsonPath('discount_total', 30);
        $this->withToken($token)->postJson('/api/customers/orders', $payload + ['shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka'])->assertCreated()
            ->assertJsonPath('order.discount_total', '30.00')
            ->assertJsonPath('order.placed_in', 'web');
        $this->assertDatabaseCount('coupon_redemptions', 2);
    }

    public function test_console_order_keeps_its_special_discount_when_free_delivery_applies(): void
    {
        [, $product, $payment, $inside] = $this->fixtures();
        Coupon::create([
            'code' => 'AUTO-FREE-DELIVERY',
            'name' => 'Automatic free delivery',
            'is_automatic' => true,
            'is_active' => true,
            'discount_kind' => 'shipping',
            'discount_type' => 'fixed',
            'discount_value' => 0,
        ]);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'free-delivery-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:orders'])->plainTextToken;
        $payload = $this->payload($product, $payment, $inside) + [
            'shipping_name' => 'Buyer',
            'shipping_phone' => '01712345678',
            'shipping_address' => 'Dhaka',
            'manual_discount_kind' => 'flat',
            'manual_discount_value' => 25,
        ];

        $order = $this->withToken($token)->postJson('/api/admin/orders', $payload)
            ->assertCreated()
            ->assertJsonPath('order.shipping_charge', '0.00')
            ->assertJsonPath('order.discount_total', '25.00')
            ->assertJsonPath('order.total', '75.00')
            ->assertJsonPath('order.applied_discounts.0.shipping', true)
            ->json('order');

        $this->withToken($token)->postJson("/api/admin/orders/{$order['id']}", $payload)
            ->assertOk()
            ->assertJsonPath('order.shipping_charge', '0.00')
            ->assertJsonPath('order.discount_total', '25.00')
            ->assertJsonPath('order.total', '75.00')
            ->assertJsonPath('order.applied_discounts.0.shipping', true);
    }

    public function test_guest_coupon_limit_uses_the_normalized_shipping_phone(): void
    {
        [, $product, $payment, $inside] = $this->fixtures();
        config(['services.turnstile.secret_key' => 'test-secret']);
        Http::fake(['challenges.cloudflare.com/*' => Http::response(['success' => true])]);
        Coupon::create(['code' => 'ONCE-GUEST', 'is_active' => true, 'per_customer_limit' => 1, 'discount_type' => 'fixed', 'discount_value' => 10]);
        $payload = $this->payload($product, $payment, $inside) + ['coupon_code' => 'ONCE-GUEST', 'shipping_name' => 'Guest', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka', 'turnstile_token' => 'verified'];

        $this->postJson('/api/guest/orders', $payload)->assertCreated()->assertJsonPath('order.placed_in', 'web');
        $this->postJson('/api/guest/orders/preview', $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('coupon_code');
    }


    public function test_repeat_order_guard_uses_a_doubling_wait_and_ignores_staff_orders(): void
    {
        $customer = Customer::create(['name' => 'Repeat buyer', 'email' => 'repeat@example.test', 'password' => 'password123']);
        FraudGuardSetting::create(['enabled' => true, 'ip_block' => false, 'device_block' => false, 'phone_blacklist' => false, 'fake_number_detection' => false, 'repeat_order_block' => true, 'repeat_order_minutes' => 5]);
        Order::create(['order_number' => 'REPEAT-1', 'customer_id' => $customer->id, 'status' => 'pending', 'payment_status' => 'unpaid', 'subtotal' => 1, 'total' => 1, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '+8801712345678', 'shipping_address' => 'Dhaka', 'ip_address' => '127.0.0.1']);
        try {
            app(FraudGuardService::class)->assertAllowed($customer, ['shipping_phone' => '01712345678', 'ip_address' => '127.0.0.1'], 1);
            $this->fail('Expected repeat-order protection.');
        } catch (ValidationException $exception) {
            $this->assertSame("You've just placed an order. You can order again in 5 minutes.", $exception->errors()['checkout'][0]);
        }
        Order::query()->update(['status' => 'cancelled']);
        Order::create(['order_number' => 'REPEAT-STAFF', 'customer_id' => $customer->id, 'staff_order' => true, 'status' => 'pending', 'payment_status' => 'unpaid', 'subtotal' => 1, 'total' => 1, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka']);
        app(FraudGuardService::class)->assertAllowed($customer, ['shipping_phone' => '01712345678'], 1);
        $this->assertTrue(true);
    }

    private function fixtures(): array
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'buyer@example.test', 'password' => 'password123', 'email_verified_at' => now()]);
        $category = ProductCategory::create(['name' => 'Category', 'slug' => 'category']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Product', 'slug' => 'product', 'product_type' => 'simple', 'status' => 'active', 'default_selling_price' => 100]);
        ProductLot::create(['product_id' => $product->id, 'lot_number' => 'LOT-1', 'buying_price' => 50, 'selling_price' => 100, 'quantity' => 10, 'quantity_remaining' => 10]);
        $payment = PaymentMethod::create(['name' => 'COD', 'code' => 'cod', 'is_active' => true]);
        $inside = ShippingMethod::create(['name' => 'Inside Dhaka', 'code' => 'inside_dhaka', 'charge' => 80, 'currency' => 'BDT', 'is_active' => true]);
        $outside = ShippingMethod::create(['name' => 'Outside Dhaka', 'code' => 'outside_dhaka', 'charge' => 120, 'currency' => 'BDT', 'is_active' => true]);
        return [$customer, $product, $payment, $inside, $outside];
    }

    private function payload(Product $product, PaymentMethod $payment, ShippingMethod $shipping): array
    {
        return [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method_id' => $payment->id,
            'shipping_method_id' => $shipping->id,
        ];
    }
}
