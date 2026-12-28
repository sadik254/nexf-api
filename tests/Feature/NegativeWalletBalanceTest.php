<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Services\PreviousBalanceService;
use App\Services\WalletBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NegativeWalletBalanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_debt_credit_requires_delivery_and_confirmed_collection_and_is_idempotent(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'paid-debt@example.test', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'refund_correction', 'bucket' => 'reward', 'amount' => 100, 'description' => 'Correction']);
        $order = Order::create(['order_number' => 'DEBT-PAID', 'customer_id' => $customer->id, 'status' => 'shipped', 'payment_status' => 'unpaid', 'subtotal' => 730, 'total' => 730, 'previous_balance' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $parcel = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'ships_by' => 'nexf', 'status' => 'shipped', 'number' => 'DEBT-PAID-NEXF', 'store_name' => 'House', 'subtotal' => 730, 'shipping_charge' => 0, 'previous_balance' => 100, 'delivery_result' => 'partial']);
        $service = app(PreviousBalanceService::class);
        $service->creditWhenCollected($order);
        $this->assertEquals(-100, app(WalletBalanceService::class)->balance($customer->id));
        $order->update(['status' => 'delivered']);
        $parcel->update(['collected_amount' => 99]);
        $service->creditWhenCollected($order);
        $this->assertEquals(-100, app(WalletBalanceService::class)->balance($customer->id));
        $parcel->update(['collected_amount' => 100]);
        $service->creditWhenCollected($order);
        $service->creditWhenCollected($order);
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($customer->id));
        $this->assertSame(1, CustomerWalletTransaction::where('kind', 'previous_balance')->count());
    }

    public function test_customer_roster_shows_amount_owed_without_exposing_net_aggregate(): void
    {
        $customer = Customer::create(['name' => 'Debt Buyer', 'email' => 'debt-roster@example.test', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'refund_correction', 'bucket' => 'reward', 'amount' => 100, 'description' => 'Correction']);
        $admin = \App\Models\Admin::create(['name' => 'Admin', 'email' => 'debt-roster-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->getJson('/api/admin/customers?search=debt-roster@example.test')->assertOk()
            ->assertJsonPath('data.0.balance_owed', 100)->assertJsonMissingPath('data.0.wallet_net_balance');
    }

    public function test_delivered_courier_cod_collects_a_previous_balance(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'cod-debt@example.test', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'refund_correction', 'bucket' => 'reward', 'amount' => 100, 'description' => 'Correction']);
        $order = Order::create(['order_number' => 'COD-DEBT', 'customer_id' => $customer->id, 'status' => 'delivered', 'payment_status' => 'unpaid', 'subtotal' => 730, 'total' => 730, 'previous_balance' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $parcel = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'ships_by' => 'nexf', 'status' => 'delivered', 'number' => 'COD-DEBT-NEXF', 'store_name' => 'House', 'subtotal' => 730, 'shipping_charge' => 0, 'previous_balance' => 100, 'cod_amount' => 830]);
        $service = app(PreviousBalanceService::class);
        $service->creditWhenCollected($order);
        $this->assertEquals(-100, app(WalletBalanceService::class)->balance($customer->id));
        $parcel->update(['courier_status' => 'delivered']);
        $service->creditWhenCollected($order);
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_partial_collection_with_prepaid_debt_credits_balance_even_when_cod_zero(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'prepaid-debt@example.test', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'refund_correction', 'bucket' => 'withdrawable', 'amount' => 100, 'description' => 'Correction']);
        $order = Order::create(['order_number' => 'PREPAID-DEBT', 'customer_id' => $customer->id, 'status' => 'delivered', 'payment_method_code' => 'bkash', 'paid_amount' => 600, 'subtotal' => 500, 'total' => 500, 'previous_balance' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'ships_by' => 'nexf', 'status' => 'delivered', 'number' => 'PREPAID-DEBT-NEXF', 'store_name' => 'House', 'subtotal' => 500, 'shipping_charge' => 0, 'previous_balance' => 100, 'delivery_result' => 'partial', 'collected_amount' => 0]);
        app(PreviousBalanceService::class)->creditWhenCollected($order);
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_signed_in_checkout_reserves_debt_and_adds_it_to_one_parcel(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'debt-checkout@example.test', 'phone' => '01700000000', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'refund_correction', 'bucket' => 'reward', 'amount' => 100, 'description' => 'Correction']);
        $category = \App\Models\ProductCategory::create(['name' => 'Debt category', 'slug' => 'debt-category']);
        $product = \App\Models\Product::create(['category_id' => $category->id, 'name' => 'Debt item', 'slug' => 'debt-item', 'product_type' => 'simple', 'status' => 'active', 'default_selling_price' => 730]);
        \App\Models\ProductLot::create(['product_id' => $product->id, 'lot_number' => 'DEBT-LOT', 'quantity' => 5, 'quantity_remaining' => 5, 'buying_price' => 100, 'selling_price' => 730]);
        $payment = \App\Models\PaymentMethod::create(['name' => 'COD', 'code' => 'cod', 'is_active' => true]);
        $shipping = \App\Models\ShippingMethod::create(['name' => 'Outside', 'code' => 'outside_dhaka', 'charge' => 0, 'currency' => 'BDT', 'is_active' => true]);
        $data = ['items' => [['product_id' => $product->id, 'quantity' => 1]], 'payment_method_id' => $payment->id, 'shipping_method_id' => $shipping->id, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka'];
        $token = $customer->createToken('test', ['customer:basic'])->plainTextToken;
        $this->withToken($token)->postJson('/api/customers/orders/preview', $data)->assertOk()->assertJsonPath('previous_balance', 100)->assertJsonPath('payable', 830);
        $response = $this->withToken($token)->postJson('/api/customers/orders', $data)->assertCreated();
        $this->assertEquals(100, $response->json('order.previous_balance'));
        $this->assertEquals(830, $response->json('order.store_groups.0.cod_amount'));
        $this->assertEquals(100, $response->json('order.store_groups.0.previous_balance'));
        $this->withToken($token)->postJson('/api/customers/orders/preview', $data)->assertOk()->assertJsonPath('previous_balance', 0);
    }

    public function test_open_order_reservations_prevent_collecting_the_same_debt_twice(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'reservation@example.test', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'refund_correction', 'bucket' => 'reward', 'amount' => 100, 'description' => 'Correction']);
        $order = Order::create(['order_number' => 'DEBT-1', 'customer_id' => $customer->id, 'status' => 'pending', 'payment_status' => 'unpaid', 'subtotal' => 500, 'total' => 500, 'previous_balance' => 60, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $service = app(PreviousBalanceService::class);
        $this->assertEquals(40, $service->availableToCollect($customer->id));
        $order->update(['status' => 'cancelled']);
        $this->assertEquals(100, $service->availableToCollect($customer->id));
        $order->update(['status' => 'delivered']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'previous_balance', 'bucket' => 'reward', 'amount' => 60, 'description' => 'Debt paid']);
        $this->assertEquals(40, $service->availableToCollect($customer->id));
    }

    public function test_debt_is_available_again_when_its_parcel_is_not_received(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'failed-debt@example.test', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'refund_correction', 'bucket' => 'reward', 'amount' => 100, 'description' => 'Correction']);
        $order = Order::create(['order_number' => 'FAILED-DEBT', 'customer_id' => $customer->id, 'status' => 'delivered', 'subtotal' => 500, 'total' => 500, 'previous_balance' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'ships_by' => 'nexf', 'status' => 'cancelled', 'number' => 'FAILED-DEBT-NEXF', 'store_name' => 'House', 'subtotal' => 500, 'shipping_charge' => 0, 'previous_balance' => 100, 'delivery_result' => 'not_received']);
        $this->assertEquals(100, app(PreviousBalanceService::class)->availableToCollect($customer->id));
        app(PreviousBalanceService::class)->creditWhenCollected($order);
        $this->assertEquals(-100, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_corrected_collection_reverses_and_restores_debt_once(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'debt-reversal@example.test', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'refund_correction', 'bucket' => 'reward', 'amount' => 100, 'description' => 'Correction']);
        $order = Order::create(['order_number' => 'DEBT-REVERSAL', 'customer_id' => $customer->id, 'status' => 'delivered', 'subtotal' => 500, 'total' => 500, 'previous_balance' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $parcel = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'ships_by' => 'nexf', 'status' => 'delivered', 'number' => 'DEBT-REVERSAL-NEXF', 'store_name' => 'House', 'subtotal' => 500, 'shipping_charge' => 0, 'previous_balance' => 100, 'delivery_result' => 'partial', 'collected_amount' => 100]);
        $service = app(PreviousBalanceService::class);
        $service->creditWhenCollected($order);
        $parcel->update(['collected_amount' => 50]);
        $service->creditWhenCollected($order);
        $service->creditWhenCollected($order);
        $this->assertEquals(-100, app(WalletBalanceService::class)->balance($customer->id));
        $this->assertSame(1, CustomerWalletTransaction::where('kind', 'previous_balance_reversal')->count());
        $parcel->update(['collected_amount' => 100]);
        $service->creditWhenCollected($order);
        $service->creditWhenCollected($order);
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($customer->id));
        $this->assertSame(2, CustomerWalletTransaction::where('kind', 'previous_balance')->count());
    }

    public function test_wallet_debt_is_visible_and_nets_against_the_other_bucket(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'debt@example.test', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'credit', 'kind' => 'refund', 'bucket' => 'withdrawable', 'amount' => 600, 'description' => 'Refund']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'withdrawal', 'bucket' => 'withdrawable', 'amount' => 600, 'description' => 'Withdrawal']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'refund_correction', 'bucket' => 'withdrawable', 'amount' => 100, 'description' => 'Correction']);
        $balances = app(WalletBalanceService::class)->buckets($customer->id);
        $this->assertEquals(-100, $balances['total']);
        $this->assertEquals(0, $balances['withdrawable']);
        $this->withToken($customer->createToken('test', ['customer:basic'])->plainTextToken)->getJson('/api/customers/wallet')->assertOk()->assertJsonPath('balance', -100);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'credit', 'kind' => 'cashback', 'bucket' => 'reward', 'amount' => 150, 'description' => 'Cashback']);
        $balances = app(WalletBalanceService::class)->buckets($customer->id);
        $this->assertEquals(50, $balances['total']);
        $this->assertEquals(50, $balances['reward']);
        $this->assertEquals(0, $balances['withdrawable']);
    }
}
