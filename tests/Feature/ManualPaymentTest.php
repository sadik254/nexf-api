<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderStoreGroup;
use App\Models\PaymentMethod;
use App\Models\SiteSetting;
use App\Services\ManualPaymentExpiryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ManualPaymentTest extends TestCase
{
    use RefreshDatabase;

    public function test_super_admin_can_save_and_public_can_read_manual_payment_accounts(): void
    {
        $admin = Admin::create([
            'name' => 'Payments Admin',
            'email' => 'payments-admin@example.test',
            'password' => 'password123',
            'role' => 'super_admin',
            'is_active' => true,
        ]);
        $accounts = [
            ['id' => 'bkash', 'enabled' => true, 'number' => '01712345678', 'accountType' => 'Merchant', 'note' => 'Use Send Money'],
            ['id' => 'upay', 'enabled' => true, 'number' => '01912345678', 'accountType' => 'Merchant'],
            ['id' => 'bank', 'enabled' => false, 'number' => '', 'bankName' => 'Example Bank'],
        ];

        $token = $admin->createToken('test', ['admin:payment-methods'])->plainTextToken;
        $this->withToken($token)->postJson('/api/admin/payment-accounts', ['accounts' => $accounts])
            ->assertOk()
            ->assertExactJson($accounts);

        $this->getJson('/api/payment-accounts')->assertOk()->assertExactJson($accounts);

        $this->withToken($token)->postJson('/api/admin/payment-accounts', [
            'accounts' => [['id' => 'nagad', 'enabled' => true, 'number' => '']],
        ])->assertUnprocessable()->assertJsonValidationErrors('accounts.0.number');
    }

    public function test_bangla_qr_uses_a_qr_image_not_an_account_number_and_accepts_free_text_sender(): void
    {
        $admin = Admin::create(['name' => 'Payments Admin', 'email' => 'bangla-qr-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $accounts = [
            ['id' => 'bangla_qr', 'enabled' => true, 'number' => '', 'qrImage' => '/assets/qr-code/bangla-qr-code.svg', 'accountName' => 'NEXF Lifestyle', 'accountType' => 'Merchant'],
            ['id' => 'bkash', 'enabled' => true, 'number' => '01712345678'],
            ['id' => 'nagad', 'enabled' => false, 'number' => ''],
            ['id' => 'rocket', 'enabled' => false, 'number' => ''],
            ['id' => 'upay', 'enabled' => false, 'number' => ''],
            ['id' => 'bank', 'enabled' => false, 'number' => ''],
        ];
        $token = $admin->createToken('test', ['admin'])->plainTextToken;

        $this->withToken($token)->postJson('/api/admin/payment-accounts', ['accounts' => $accounts])
            ->assertOk()
            ->assertJsonPath('0.id', 'bangla_qr')
            ->assertJsonPath('0.qrImage', '/assets/qr-code/bangla-qr-code.svg')
            ->assertJsonPath('0.number', '');
        $this->getJson('/api/payment-accounts')->assertOk()->assertJsonPath('0.qrImage', '/assets/qr-code/bangla-qr-code.svg');

        $this->withToken($token)->postJson('/api/admin/payment-accounts', ['accounts' => [
            ['id' => 'bangla_qr', 'enabled' => true, 'number' => ''],
        ]])->assertUnprocessable()->assertJsonValidationErrors('accounts.0.qrImage');

        $method = PaymentMethod::create(['name' => 'Bangla QR', 'code' => 'bangla_qr', 'is_active' => true]);
        $order = $this->order($method, 'bangla_qr');
        $this->postJson("/api/orders/{$order->id}/payment", [
            'phone' => '01712345678', 'sender' => 'Dutch-Bangla Bank',
        ])->assertOk()->assertJsonPath('payment_sender', 'Dutch-Bangla Bank');
        $this->assertFalse(app(ManualPaymentExpiryService::class)->isExpired($order->fresh()));

        $unsubmitted = $this->order($method, 'bangla-qr-expiry');
        $unsubmitted->update(['payment_method_code' => 'bangla_qr', 'placed_at' => now()->subMinutes(31)]);
        $this->assertTrue(app(ManualPaymentExpiryService::class)->isExpired($unsubmitted->fresh()));
    }

    public function test_shopper_can_submit_and_read_manual_payment_using_delivery_phone_only(): void
    {
        $method = PaymentMethod::where('code', 'bkash')->firstOrFail();
        $order = Order::create([
            'order_number' => 'MANUAL-PAY-1',
            'payment_method_id' => $method->id,
            'payment_method_code' => 'bkash',
            'payment_method_name' => 'bKash',
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'subtotal' => 100,
            'total' => 100,
            'shipping_charge' => 0,
            'shipping_name' => 'Buyer',
            'shipping_phone' => '+8801712345678',
            'shipping_address' => 'Dhaka',
        ]);

        $this->postJson("/api/orders/{$order->id}/payment", [
            'phone' => '01712345678',
            'sender' => '01712345678',
            'reference' => 'ab12-cd34',
        ])->assertOk()
            ->assertJsonPath('id', $order->id)
            ->assertJsonPath('payment_reference', 'AB12-CD34')
            ->assertJsonPath('payment_sender', '01712345678')
            ->assertJsonPath('payment_status', 'unpaid');

        $this->getJson("/api/orders/{$order->id}/payment?phone=01712345678")
            ->assertOk()
            ->assertJsonPath('payment_reference', 'AB12-CD34');
        $this->getJson("/api/orders/{$order->id}/payment?phone=01700000000")->assertNotFound();
    }

    public function test_bank_transfer_requires_a_bank_name_but_not_a_reference(): void
    {
        $bank = PaymentMethod::where('code', 'bank')->firstOrFail();
        $bankOrder = $this->order($bank, 'bank');

        $this->postJson("/api/orders/{$bankOrder->id}/payment", ['phone' => '01712345678'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sender');

        $this->postJson("/api/orders/{$bankOrder->id}/payment", [
            'phone' => '01712345678',
            'sender' => 'Example Bank PLC',
            'amount' => 35,
        ])->assertOk()
            ->assertJsonPath('payment_sender', 'Example Bank PLC')
            ->assertJsonPath('payment_reference', null);

        $this->assertDatabaseHas('orders', ['id' => $bankOrder->id, 'payment_amount' => 35]);
    }

    public function test_pending_cod_order_can_switch_to_an_enabled_manual_method(): void
    {
        $cod = PaymentMethod::create(['name' => 'Cash on Delivery', 'code' => 'cod', 'is_active' => true]);
        $order = $this->order($cod, 'cod');
        SiteSetting::create(['key' => 'payment_accounts', 'payload' => [
            ['id' => 'nagad', 'enabled' => true, 'number' => '01812345678'],
        ]]);

        $this->postJson("/api/orders/{$order->id}/payment", [
            'phone' => '01712345678',
            'method' => 'nagad',
            'sender' => '01712345678',
            'reference' => 'ab12-cd34',
            'amount' => 40,
        ])->assertOk()
            ->assertJsonPath('payment_method_code', 'nagad')
            ->assertJsonPath('payment_amount', '40.00');
    }

    public function test_confirmed_cod_order_can_be_paid_until_a_parcel_is_packed(): void
    {
        $cod = PaymentMethod::create(['name' => 'Cash on Delivery', 'code' => 'cod', 'is_active' => true]);
        $order = $this->order($cod, 'cod');
        $order->update(['status' => 'confirmed', 'order_number' => 'MANUAL-cod-confirmed']);
        SiteSetting::create(['key' => 'payment_accounts', 'payload' => [
            ['id' => 'bkash', 'enabled' => true, 'number' => '01712345678'],
        ]]);

        $this->postJson("/api/orders/{$order->id}/payment", [
            'phone' => '01712345678', 'method' => 'bkash', 'sender' => '01712345678', 'reference' => 'confirmed-1',
        ])->assertOk()->assertJsonPath('payment_method_code', 'bkash');

        $packed = $this->order($cod, 'cod');
        $packed->update(['status' => 'confirmed', 'order_number' => 'MANUAL-cod-packed']);
        OrderStoreGroup::create(['order_id' => $packed->id, 'number' => 'MANUAL-cod-packed-NEXF', 'ships_by' => 'nexf', 'status' => 'packed', 'store_name' => 'NEXF', 'subtotal' => 0, 'shipping_charge' => 0]);
        $this->postJson("/api/orders/{$packed->id}/payment", [
            'phone' => '01712345678', 'method' => 'bkash', 'sender' => '01712345678', 'reference' => 'packed-1',
        ])->assertUnprocessable()->assertJsonPath('message', 'This order is already packed.');
    }

    public function test_admin_can_record_and_delete_a_manual_payment(): void
    {
        $method = PaymentMethod::where('code', 'bkash')->firstOrFail();
        $order = $this->order($method, 'bkash');
        $admin = Admin::create([
            'name' => 'Orders Admin', 'email' => 'orders-admin@example.test',
            'password' => 'password123', 'role' => 'admin', 'is_active' => true,
        ]);
        $token = $admin->createToken('test', ['admin:orders'])->plainTextToken;

        $this->withToken($token)->postJson("/api/admin/orders/{$order->id}", [
            'paid_amount' => 25,
            'payment_sender' => 'Counter payment',
            'payment_reference' => 'Manual entry',
        ])->assertOk()->assertJsonPath('order.payment_received_by.id', $admin->id);
        $this->assertDatabaseHas('orders', [
            'id' => $order->id, 'paid_amount' => 25,
            'payment_sender' => 'Counter payment', 'payment_reference' => 'Manual entry',
        ]);
        $this->assertNotNull($order->fresh()->payment_received_at);

        $this->withToken($token)->postJson("/api/admin/orders/{$order->id}/payment/delete")
            ->assertOk()
            ->assertJsonPath('message', 'Payment deleted.')->assertJsonPath('order.payment_received_by', null);
        $this->assertDatabaseHas('orders', ['id' => $order->id, 'paid_amount' => 0]);
        $this->assertNull($order->fresh()->payment_received_at);
    }


    public function test_expired_unpaid_manual_order_is_cancelled_before_a_late_payment_can_be_submitted(): void
    {
        $method = PaymentMethod::where('code', 'bkash')->firstOrFail();
        $order = $this->order($method, 'bkash');
        $order->update(['placed_at' => now()->subMinutes(31)]);

        $this->postJson("/api/orders/{$order->id}/payment", [
            'phone' => '01712345678', 'sender' => '01712345678', 'reference' => 'ab12-cd34',
        ])->assertUnprocessable()->assertJsonValidationErrors('payment');
        $this->assertSame('cancelled', $order->fresh()->status);
    }

    public function test_expiry_service_leaves_a_manual_order_with_submitted_details_open(): void
    {
        $method = PaymentMethod::where('code', 'bkash')->firstOrFail();
        $order = $this->order($method, 'bkash');
        $order->update(['placed_at' => now()->subMinutes(31), 'payment_sender' => '01712345678']);

        $this->assertFalse(app(ManualPaymentExpiryService::class)->cancelIfExpired($order));
        $this->assertSame('pending', $order->fresh()->status);
    }

    public function test_confirmed_manual_payment_cannot_be_overwritten_by_shopper(): void
    {
        $method = PaymentMethod::where('code', 'bkash')->firstOrFail();
        $order = $this->order($method, 'bkash');
        $order->update(['payment_sender' => '01712345678', 'payment_reference' => 'ORIGINAL', 'paid_amount' => 100]);

        $this->postJson("/api/orders/{$order->id}/payment", [
            'phone' => '01712345678', 'sender' => '01812345678', 'reference' => 'REPLACED',
        ])->assertUnprocessable()->assertJsonPath('message', 'This payment is already confirmed.');

        $this->assertSame('ORIGINAL', $order->fresh()->payment_reference);
    }

    public function test_admin_can_reject_submitted_manual_payment(): void
    {
        $method = PaymentMethod::where('code', 'bkash')->firstOrFail();
        $order = $this->order($method, 'bkash');
        $order->update(['payment_sender' => '01712345678', 'payment_reference' => 'SUBMITTED']);
        $admin = Admin::create(['name' => 'Payment Admin', 'email' => 'payment-reject@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);

        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)
            ->postJson("/api/admin/orders/{$order->id}/payment/reject")
            ->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->assertNotNull($order->fresh()->payment_rejected_at);
        $this->assertSame('admin', $order->fresh()->cancelled_by);
    }

    public function test_a_payment_submitted_before_cancellation_can_still_be_rejected(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'reject-cancelled@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $method = PaymentMethod::where('code', 'bkash')->firstOrFail();
        $order = $this->order($method, 'bkash');
        $order->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => 'customer', 'payment_sender' => '01700000000', 'payment_submitted_at' => now()]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/payment/reject")
            ->assertOk()->assertJsonPath('order.status', 'cancelled');
        $this->assertNotNull($order->fresh()->payment_rejected_at);
        $this->assertSame('customer', $order->fresh()->cancelled_by);
    }

    public function test_admin_can_record_payment_after_cancellation_without_reopening_order(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'paid-cancelled@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $order = $this->order(PaymentMethod::where('code', 'bkash')->firstOrFail(), 'bkash');
        $order->update(['status' => 'cancelled', 'cancelled_at' => now(), 'cancelled_by' => 'customer', 'payment_sender' => '01712345678']);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}", ['paid_amount' => 100, 'payment_sender' => '01712345678', 'payment_reference' => 'TX-1'])
            ->assertOk()->assertJsonPath('order.status', 'cancelled')->assertJsonPath('order.payment_sender', '01712345678');
        $this->assertEquals(100, $order->fresh()->paid_amount);
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'action' => 'payment.confirmed', 'subject_id' => $order->id]);
        $log = \App\Models\AuditLog::where('actor_id', $admin->id)->where('action', 'payment.confirmed')->where('subject_id', $order->id)->firstOrFail();
        $this->assertTrue(collect($log->changes)->contains(fn ($change) => strtolower($change['label'] ?? '') === 'payment sender' && ($change['to'] ?? null) === '01712345678'));
    }

    private function order(PaymentMethod $method, string $code): Order
    {
        return Order::create([
            'order_number' => "MANUAL-{$code}",
            'payment_method_id' => $method->id,
            'payment_method_code' => $code,
            'payment_method_name' => $method->name,
            'status' => 'pending',
            'payment_status' => 'unpaid',
            'subtotal' => 100,
            'total' => 100,
            'shipping_charge' => 0,
            'shipping_name' => 'Buyer',
            'shipping_phone' => '01712345678',
            'shipping_address' => 'Dhaka',
        ]);
    }
}
