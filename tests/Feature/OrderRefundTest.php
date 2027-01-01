<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Services\WalletBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderRefundTest extends TestCase
{
    use RefreshDatabase;

    public function test_delivered_order_with_an_intentionally_partial_parcel_refund_can_be_deleted(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'partial-refund-delete@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'PARTIAL-REFUND-DELETE', 'status' => 'delivered', 'payment_status' => 'paid', 'paid_amount' => 1000, 'payment_method_code' => 'bkash', 'subtotal' => 1000, 'total' => 1000, 'refunded_at' => now(), 'refunded_amount' => 800, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'PARTIAL-REFUND-DELETE-GROUP', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 1000, 'shipping_charge' => 0, 'prepaid_amount' => 1000, 'delivery_result' => 'not_received']);
        $order->refundParcels()->create(['store_group_id' => $group->id, 'amount' => 800]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/delete")->assertOk();
    }

    public function test_delivered_order_with_guest_cancelled_prepaid_parcel_cannot_be_deleted(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'guest-cancelled-delete@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'GUEST-CANCELLED-DELETE', 'status' => 'delivered', 'payment_status' => 'paid', 'paid_amount' => 500, 'payment_method_code' => 'bkash', 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'GUEST-CANCELLED-DELETE-GROUP', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/delete")->assertUnprocessable()->assertJsonValidationErrors('order');
    }

    public function test_delivered_order_with_unrefunded_not_received_prepayment_cannot_be_deleted(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'mixed-refund-delete@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'MIXED-REFUND-DELETE', 'status' => 'delivered', 'payment_status' => 'paid', 'paid_amount' => 1000, 'payment_method_code' => 'bkash', 'subtotal' => 2000, 'total' => 2000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'MIXED-DELETE-FAILED', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 1000, 'shipping_charge' => 0, 'prepaid_amount' => 1000, 'delivery_result' => 'not_received']);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/delete")->assertUnprocessable()->assertJsonValidationErrors('order');
        $this->assertNull($order->fresh()->deleted_at);
    }

    public function test_refund_for_another_parcel_does_not_hide_not_received_refund_due(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'parcel-due-delete@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'parcel-due-buyer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'PARCEL-DUE-DELETE', 'customer_id' => $customer->id, 'status' => 'delivered', 'payment_status' => 'paid', 'paid_amount' => 1000, 'payment_method_code' => 'bkash', 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $failed = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'PARCEL-DUE-FAILED', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500, 'delivery_result' => 'not_received']);
        $other = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'PARCEL-DUE-OTHER', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'cancellation_credit', 'bucket' => 'withdrawable', 'amount' => 500, 'source_key' => "order:{$order->id}:parcel:{$other->id}:cancellation:withdrawable", 'description' => 'Other parcel']);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/delete")->assertUnprocessable()->assertJsonValidationErrors('order');
        $this->assertNull($order->fresh()->deleted_at);
    }

    public function test_delivered_or_already_refunded_order_can_be_removed_after_payment_review(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'delete-finished@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        foreach ([['delivered', null], ['cancelled', now()]] as $index => [$status, $refunded]) {
            $order = Order::create(['order_number' => 'FINISHED-DELETE-'.$index, 'status' => $status, 'payment_status' => 'paid', 'payment_method_code' => 'bkash', 'paid_amount' => 500, 'refunded_at' => $refunded, 'refunded_amount' => $refunded ? 370 : null, 'subtotal' => 500, 'total' => 500, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
            $this->withToken($token)->postJson("/api/admin/orders/{$order->id}/delete")->assertOk();
            $this->assertNotNull($order->fresh()->deleted_at);
        }
    }

    public function test_multiple_affected_parcels_require_explicit_refund_allocation(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'parcel-refund@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'MULTI-REFUND', 'status' => 'delivered', 'payment_status' => 'paid', 'payment_method_code' => 'bkash', 'paid_amount' => 600, 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $one = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'MULTI-1', 'store_name' => 'One', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'delivery_result' => 'not_received']);
        $two = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'MULTI-2', 'store_name' => 'Two', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 500, 'shipping_charge' => 0, 'delivery_result' => 'partial', 'collected_amount' => 300]);
        $url = "/api/admin/orders/{$order->id}/refunded";
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $base = ['amount' => 200, 'method' => 'bkash', 'number' => '01711000000'];
        $this->withToken($token)->postJson($url, $base)->assertUnprocessable()->assertJsonValidationErrors('parcels');
        $this->withToken($token)->postJson($url, $base + ['parcels' => [['group_id' => $one->id, 'amount' => 100]]])->assertUnprocessable()->assertJsonValidationErrors('parcels');
        $this->withToken($token)->postJson($url, $base + ['parcels' => [['group_id' => $one->id, 'amount' => 50], ['group_id' => $two->id, 'amount' => 150]]])->assertOk()->assertJsonPath('order.refund_parcels.0.group_id', $one->id)->assertJsonPath('order.refunded_by.id', $admin->id);
        $this->withToken($token)->getJson("/api/admin/orders/{$order->id}")->assertOk()->assertJsonPath('refund_parcels.1.amount', 150);
        $this->withToken($token)->getJson('/api/admin/orders')->assertOk()->assertJsonPath('data.0.refund_parcels.0.group_id', $one->id);
        $this->assertDatabaseCount('order_refund_parcels', 2);
        $this->withToken($token)->postJson($url.'/delete')->assertOk()->assertJsonPath('order.refund_parcels', [])->assertJsonPath('order.refunded_by', null);
        $this->assertDatabaseCount('order_refund_parcels', 0);
    }

    public function test_legacy_order_is_safe_only_when_placed_after_email_verification(): void
    {
        $customer = \App\Models\Customer::create(['name' => 'Buyer', 'email' => 'legacy-owner@example.test', 'password' => 'password123', 'email_verified_at' => now()->subDays(2)]);
        $customer->forceFill(['email_verified_at' => now()->subDays(2)])->save();
        $order = new \App\Models\Order(['customer_id' => $customer->id, 'refund_ownership_verified' => false]);
        $order->created_at = now()->subDay();
        $this->assertFalse($order->refund_requires_manual);
        $order->created_at = now()->subDays(3);
        $this->assertTrue($order->refund_requires_manual);
        $order->claimed_at = now();
        $order->created_at = now()->subDay();
        $this->assertTrue($order->refund_requires_manual);
    }

    public function test_refunding_historical_result_does_not_create_cashback(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'historic-refund@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'historic-refund-buyer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'HISTORIC-REFUND', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'delivered', 'payment_status' => 'paid', 'payment_method_code' => 'bkash', 'paid_amount' => 600, 'subtotal' => 600, 'total' => 600, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'HISTORIC-REFUND-1', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 600, 'shipping_charge' => 0, 'delivery_result' => 'partial', 'collected_amount' => 300, 'historical_delivery_result' => true]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/orders/{$order->id}/refunded", ['amount' => 100])->assertOk();
        $this->assertDatabaseMissing('customer_wallet_transactions', ['order_id' => $order->id, 'kind' => 'cashback']);
    }

    public function test_order_with_unchecked_payment_or_unrefunded_prepayment_cannot_be_deleted(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'delete-refund-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'DELETE-REFUND', 'status' => 'cancelled', 'payment_status' => 'unpaid', 'payment_method_code' => 'bkash', 'payment_submitted_at' => now(), 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $url = "/api/admin/orders/{$order->id}/delete";
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($token)->postJson($url)->assertUnprocessable();
        $order->update(['payment_submitted_at' => null, 'paid_amount' => 100]);
        $this->withToken($token)->postJson($url)->assertUnprocessable();
        $this->assertNull($order->fresh()->deleted_at);
    }

    public function test_admin_order_responses_include_net_cancellation_credit(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'credit-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'credited-buyer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'CREDITED-ORDER', 'customer_id' => $customer->id, 'status' => 'cancelled', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'cancellation_credit', 'bucket' => 'reward', 'amount' => 100, 'description' => 'Credit']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'order_id' => $order->id, 'type' => 'debit', 'kind' => 'cancellation_reversal', 'bucket' => 'reward', 'amount' => 40, 'description' => 'Reversal']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($token)->getJson("/api/admin/orders/{$order->id}")->assertOk()->assertJsonPath('credited_amount', 60);
        $this->withToken($token)->getJson('/api/admin/orders')->assertOk()->assertJsonPath('data.0.credited_amount', 60);
    }

    public function test_account_refund_can_be_corrected_after_spending_and_deleted(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'refund-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'refund-customer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'REFUND-API', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_status' => 'paid', 'payment_method_code' => 'bkash', 'paid_amount' => 600, 'subtotal' => 600, 'total' => 600, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $url = "/api/admin/orders/{$order->id}/refunded";
        $this->withToken($token)->postJson($url, ['amount' => 0.001])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->withToken($token)->postJson($url, ['amount' => 601])->assertUnprocessable()->assertJsonValidationErrors('amount');
        $this->withToken($token)->postJson($url, ['amount' => 600])->assertOk()->assertJsonPath('order.refunded_to', 'balance');
        $at = $order->fresh()->refunded_at->toISOString();
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'withdrawal', 'bucket' => 'withdrawable', 'amount' => 600, 'description' => 'Withdrawal']);
        $this->withToken($token)->postJson($url, ['amount' => 500])->assertOk()->assertJsonPath('order.refunded_at', $at);
        $this->assertEquals(-100, app(WalletBalanceService::class)->balance($customer->id));
        $this->withToken($token)->postJson($url.'/delete')->assertOk()->assertJsonPath('order.refunded_at', null);
        $this->assertEquals(-600, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_uncertain_account_is_refunded_manually(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'manual-refund-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'uncertain-refund@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'REFUND-UNKNOWN', 'customer_id' => $customer->id, 'status' => 'cancelled', 'payment_status' => 'paid', 'payment_method_code' => 'bkash', 'paid_amount' => 600, 'subtotal' => 600, 'total' => 600, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $url = "/api/admin/orders/{$order->id}/refunded";
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($token)->getJson("/api/admin/orders/{$order->id}")->assertOk()->assertJsonPath('refund_requires_manual', true);
        $this->withToken($token)->postJson($url, ['amount' => 600])->assertUnprocessable()->assertJsonValidationErrors('method');
        $this->withToken($token)->postJson($url, ['amount' => 600, 'method' => 'bkash', 'number' => '01711000000'])->assertOk()->assertJsonPath('order.refunded_to', 'manual');
        $log = \App\Models\AuditLog::where('actor_id', $admin->id)->where('action', 'order.refunded')->firstOrFail();
        $this->assertTrue(collect($log->changes)->contains(fn ($row) => ($row['label'] ?? null) === 'Refund amount' && (float) ($row['to'] ?? 0) === 600.0));
        $this->assertTrue(collect($log->changes)->contains(fn ($row) => ($row['label'] ?? null) === 'Refund destination' && ($row['to'] ?? null) === '01711000000'));
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_store_order_responses_do_not_expose_refund_details(): void
    {
        $seller = \App\Models\Seller::create(['seller_name' => 'Seller', 'email' => 'refund-privacy@example.test', 'store_name' => 'Store', 'store_slug' => 'refund-privacy', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $order = Order::create(['order_number' => 'REFUND-PRIVATE', 'status' => 'delivered', 'payment_status' => 'paid', 'subtotal' => 100, 'total' => 100, 'refunded_at' => now(), 'refunded_amount' => 50, 'refunded_to' => 'manual', 'refunded_number' => '01711000000', 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'number' => 'REFUND-PRIVATE-STORE', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'delivered', 'subtotal' => 100, 'shipping_charge' => 0]);
        \App\Models\OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'seller_id' => $seller->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'delivered']);
        $token = $seller->createToken('test', ['seller'])->plainTextToken;
        $this->withToken($token)->getJson("/api/seller/orders/{$order->id}")->assertOk()->assertJsonMissingPath('refunded_number')->assertJsonMissingPath('refunded_amount')->assertJsonMissingPath('refund_requires_manual');
        $this->withToken($token)->getJson('/api/seller/orders')->assertOk()->assertJsonMissingPath('data.0.refunded_number')->assertJsonMissingPath('data.0.refunded_amount');
    }
}
