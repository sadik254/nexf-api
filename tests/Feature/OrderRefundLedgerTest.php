<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Services\OrderRefundLedger;
use App\Services\WalletBalanceService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderRefundLedgerTest extends TestCase
{
    use RefreshDatabase;

    public function test_correction_is_a_delta_and_may_create_debt_without_duplicate_credits(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'refund-ledger@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'REFUND-LEDGER', 'customer_id' => $customer->id, 'status' => 'cancelled', 'payment_status' => 'paid', 'subtotal' => 600, 'total' => 600, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $ledger = app(OrderRefundLedger::class);
        DB::transaction(fn () => $ledger->set($order, 0, 60000));
        $order->update(['refunded_at' => now()]);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'withdrawal', 'bucket' => 'withdrawable', 'amount' => 600, 'description' => 'Withdrawal']);
        DB::transaction(fn () => $ledger->set($order, 0, 50000));
        $this->assertEquals(-100, app(WalletBalanceService::class)->balance($customer->id));
        $this->assertDatabaseHas('customer_wallet_transactions', ['order_id' => $order->id, 'type' => 'debit', 'kind' => 'refund_correction', 'amount' => 100]);
        DB::transaction(fn () => $ledger->set($order, 0, 50000));
        $this->assertSame(2, CustomerWalletTransaction::where('order_id', $order->id)->count());
        DB::transaction(fn () => $ledger->set($order, 0, 0));
        $this->assertEquals(-600, app(WalletBalanceService::class)->balance($customer->id));
    }
}
