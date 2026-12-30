<?php

namespace Tests\Feature;

use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\ShippingMethod;
use App\Services\WalletBalanceService;
use App\Services\CheckoutService;
use App\Services\WalletLedgerService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class WalletBucketTest extends TestCase
{
    use RefreshDatabase;

    public function test_overpayment_on_another_parcel_can_be_reversed_and_credited_again(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'r23-cycle@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'R23-CYCLE', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $store = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'R23-CYCLE-STORE', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $house = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'R23-CYCLE-HOUSE', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500, 'delivery_result' => 'not_received']);
        $ledger = app(WalletLedgerService::class);
        $ledger->parcelCancellationCredit($order, $store);
        $ledger->parcelExcessCancellationCredit($order, $store);
        $ledger->reverseCancellationCredit($order, [$house->id]);
        $this->assertEquals(500, app(WalletBalanceService::class)->balance($customer->id));
        $ledger->parcelExcessCancellationCredit($order, $store);
        $ledger->parcelExcessCancellationCredit($order, $store);
        $this->assertEquals(600, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_reopening_refuses_when_overpayment_credit_has_already_been_spent(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'r23-spent@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'R23-SPENT', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $store = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'R23-SPENT-STORE', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $house = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'R23-SPENT-HOUSE', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500, 'delivery_result' => 'not_received']);
        $ledger = app(WalletLedgerService::class);
        $ledger->parcelCancellationCredit($order, $store);
        $ledger->parcelExcessCancellationCredit($order, $store);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'spend', 'bucket' => 'withdrawable', 'amount' => 550, 'description' => 'Spent']);
        try {
            $ledger->reverseCancellationCredit($order, [$house->id]);
            $this->fail('Reopening must refuse to take back spent funds.');
        } catch (\Illuminate\Validation\ValidationException $exception) {
            $this->assertArrayHasKey('status', $exception->errors());
        }
        $this->assertEquals(50, app(WalletBalanceService::class)->balance($customer->id));
        $this->assertDatabaseMissing('customer_wallet_transactions', ['order_id' => $order->id, 'kind' => 'cancellation_reversal']);
    }

    public function test_reopening_keeps_whole_order_credit_for_a_store_parcel_awaiting_return(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'pending-return-credit@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'PENDING-RETURN-CREDIT', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 1000, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $store = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'PENDING-RETURN-STORE', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'return_pending', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $house = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'PENDING-RETURN-HOUSE', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $ledger = app(WalletLedgerService::class);
        $ledger->cancellationCredit($order);
        $ledger->reverseCancellationCredit($order, [$house->id]);
        $this->assertEquals(500, app(WalletBalanceService::class)->balance($customer->id));
        $this->assertEquals(500, $ledger->creditedParcels($order)[$store->id]);
    }

    public function test_overpayment_after_a_parcel_refund_only_returns_the_remaining_excess(): void
    {
        foreach ([400 => 600, 550 => 550] as $refund => $expected) {
            $customer = Customer::create(['name' => 'Buyer', 'email' => "excess-{$refund}@example.test", 'password' => 'password123']);
            $order = Order::create(['order_number' => "EXCESS-{$refund}", 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'refunded_at' => now(), 'refunded_amount' => $refund, 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
            $failed = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => "EXCESS-FAILED-{$refund}", 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500, 'delivery_result' => 'not_received']);
            $remaining = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => "EXCESS-REMAINING-{$refund}", 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
            $order->refundParcels()->create(['store_group_id' => $failed->id, 'amount' => $refund]);
            $ledger = app(WalletLedgerService::class);
            $ledger->parcelCancellationCredit($order, $remaining);
            $ledger->parcelExcessCancellationCredit($order, $remaining);
            $ledger->parcelExcessCancellationCredit($order, $remaining);
            $this->assertEquals($expected, app(WalletBalanceService::class)->balance($customer->id));
        }
    }

    public function test_overpayment_is_not_automatically_returned_when_legacy_refund_has_no_parcel_allocation(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'legacy-excess@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'LEGACY-EXCESS', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'refunded_at' => now(), 'refunded_amount' => 400, 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'LEGACY-EXCESS-HOUSE', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        app(WalletLedgerService::class)->parcelExcessCancellationCredit($order, $group);
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_unverified_manual_prepayment_does_not_create_an_automatic_overpayment_credit(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'unverified-excess@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'UNVERIFIED-EXCESS', 'customer_id' => $customer->id, 'claimed_at' => now(), 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'UNVERIFIED-EXCESS-HOUSE', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 1000, 'shipping_charge' => 0, 'prepaid_amount' => 1000]);
        $this->assertTrue($order->fresh()->refund_requires_manual);
        app(WalletLedgerService::class)->parcelExcessCancellationCredit($order->fresh(), $group);
        $this->assertEquals(0, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_cancelled_order_overpayment_is_applied_against_existing_wallet_debt(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'excess-debt@example.test', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'previous_balance_reversal', 'bucket' => 'withdrawable', 'amount' => 100, 'description' => 'Previous balance']);
        $order = Order::create(['order_number' => 'EXCESS-DEBT', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'previous_balance' => 100, 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'EXCESS-DEBT-HOUSE', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $ledger = app(WalletLedgerService::class);
        $ledger->parcelCancellationCredit($order, $group);
        $ledger->parcelExcessCancellationCredit($order, $group);
        $this->assertEquals(500, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_cancellation_credit_cannot_exceed_what_remains_after_a_refund(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'excess-cap@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'EXCESS-CAP', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'refunded_at' => now(), 'refunded_amount' => 800, 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'EXCESS-CAP-HOUSE', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        app(WalletLedgerService::class)->parcelCancellationCredit($order, $group);
        $this->assertEquals(300, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_cancel_reopen_and_cancel_again_recredits_only_reopened_parcels(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'cycles@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'CYCLES', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $store = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'CYCLES-STORE', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $house = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'CYCLES-HOUSE', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $ledger = app(WalletLedgerService::class);
        $ledger->parcelCancellationCredit($order, $store);
        $ledger->cancellationCredit($order);
        $this->assertEquals(1100, app(WalletBalanceService::class)->balance($customer->id));
        $ledger->reverseCancellationCredit($order, [$house->id]);
        $this->assertEquals(500, app(WalletBalanceService::class)->balance($customer->id));
        $ledger->cancellationCredit($order);
        $ledger->cancellationCredit($order);
        $this->assertEquals(1100, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_parcel_cancellation_can_be_reversed_and_recredited_without_reversing_another_parcel(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'parcel-cycles@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'PARCEL-CYCLES', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 1000, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $groups = collect(['ONE', 'TWO'])->map(fn ($number) => \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'PARCEL-'.$number, 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]));
        $ledger = app(WalletLedgerService::class);
        $groups->each(fn ($group) => $ledger->parcelCancellationCredit($order, $group));
        $ledger->reverseCancellationCredit($order, [$groups[1]->id]);
        $this->assertEquals(500, app(WalletBalanceService::class)->balance($customer->id));
        $this->assertEquals(0, $ledger->creditedParcels($order)[$groups[1]->id]);
        $ledger->parcelCancellationCredit($order, $groups[1]);
        $this->assertEquals(1000, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_whole_order_credit_keeps_the_share_of_a_parcel_that_does_not_reopen(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'whole-split@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'WHOLE-SPLIT', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 1000, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $store = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'WHOLE-STORE', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $house = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'WHOLE-HOUSE', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $ledger = app(WalletLedgerService::class);
        $ledger->cancellationCredit($order);
        $ledger->reverseCancellationCredit($order, [$house->id]);
        $this->assertEquals(500, app(WalletBalanceService::class)->balance($customer->id));
        $this->assertEquals(500, $ledger->creditedParcels($order)[$store->id]);
        $ledger->cancellationCredit($order);
        $this->assertEquals(1000, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_retained_parcel_preserves_the_withdrawable_bucket_before_rewards(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'whole-buckets@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'WHOLE-BUCKETS', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'wallet', 'wallet_amount' => 1000, 'wallet_withdrawable_amount' => 500, 'wallet_reward_amount' => 500, 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $store = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'BUCKET-STORE', 'store_name' => 'Store', 'ships_by' => 'seller', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $house = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'BUCKET-HOUSE', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 500, 'shipping_charge' => 0, 'prepaid_amount' => 500]);
        $ledger = app(WalletLedgerService::class);
        $ledger->cancellationCredit($order);
        $ledger->reverseCancellationCredit($order, [$house->id]);
        $this->assertEquals(['reward' => 0.0, 'withdrawable' => 500.0, 'total' => 500.0], app(WalletBalanceService::class)->buckets($customer->id));
        $this->assertEquals(500, $ledger->creditedParcels($order)[$store->id]);
    }

    public function test_uncertain_older_order_returns_wallet_payment_but_not_unverified_manual_payment(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'older-wallet@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'OLDER-WALLET', 'customer_id' => $customer->id, 'claimed_at' => now(), 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 100, 'wallet_amount' => 200, 'wallet_reward_amount' => 200, 'subtotal' => 300, 'total' => 300, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        app(WalletLedgerService::class)->cancellationCredit($order);
        $this->assertEquals(200, app(WalletBalanceService::class)->balance($customer->id));
    }

    public function test_rewards_are_visible_but_cannot_be_withdrawn(): void
    {
        $customer = Customer::create(['name' => 'Reward customer', 'email' => 'reward-bucket@example.test', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'credit', 'kind' => 'cashback', 'bucket' => 'reward', 'amount' => 80, 'description' => 'Cashback']);
        $token = $customer->createToken('test', ['customer:basic'])->plainTextToken;

        $this->withToken($token)->getJson('/api/customers/wallet')
            ->assertOk()->assertJsonPath('balance', 80)->assertJsonPath('withdrawable_balance', 0)->assertJsonPath('transactions.0.bucket', 'reward');
        $this->withToken($token)->postJson('/api/customers/withdrawals', ['amount' => 1, 'method' => 'bkash', 'account_details' => '01700000000'])
            ->assertUnprocessable()->assertJsonValidationErrors('amount')->assertJsonPath('errors.amount.0', 'Rewards can only be used at checkout.');
    }

    public function test_cancelling_a_wallet_order_restores_each_original_bucket(): void
    {
        $customer = Customer::create(['name' => 'Split customer', 'email' => 'split-bucket@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'SPLIT-1', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'pending', 'payment_method_code' => 'wallet', 'subtotal' => 100, 'total' => 100, 'shipping_charge' => 0, 'wallet_amount' => 100, 'wallet_reward_amount' => 60, 'wallet_withdrawable_amount' => 40, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);

        app(WalletLedgerService::class)->cancellationCredit($order);
        $buckets = app(WalletBalanceService::class)->buckets($customer->id);

        $this->assertSame(60.0, $buckets['reward']);
        $this->assertSame(40.0, $buckets['withdrawable']);
        $this->assertSame(2, CustomerWalletTransaction::count());
    }

    public function test_cancelling_a_verified_order_returns_full_confirmed_prepayment_including_previous_debt(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'cancel-debt@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'CANCEL-DEBT', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'cancelled', 'payment_method_code' => 'bkash', 'paid_amount' => 830, 'payment_received_at' => now(), 'subtotal' => 730, 'total' => 730, 'previous_balance' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        app(WalletLedgerService::class)->cancellationCredit($order);
        $this->assertEquals(830, app(WalletBalanceService::class)->withdrawableBalance($customer->id));
        app(WalletLedgerService::class)->cancellationCredit($order);
        $this->assertEquals(830, app(WalletBalanceService::class)->withdrawableBalance($customer->id));
    }

    public function test_return_refund_preserves_withdrawable_wallet_funds(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'wallet-return-bucket@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'BUCKET-RETURN', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'wallet_amount' => 100, 'wallet_withdrawable_amount' => 70, 'wallet_reward_amount' => 30, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $item = \App\Models\OrderItem::create(['order_id' => $order->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'delivered']);
        $return = \App\Models\ReturnRequest::create(['order_id' => $order->id, 'order_item_id' => $item->id, 'customer_id' => $customer->id, 'reference' => 'RET-BUCKET', 'type' => 'refund', 'status' => 'refunded', 'quantity' => 1, 'reason' => 'Damaged']);
        app(WalletLedgerService::class)->refundCredit($return->fresh('order', 'customer'), 100);
        $balances = app(WalletBalanceService::class)->buckets($customer->id);
        $this->assertEquals(70, $balances['withdrawable']);
        $this->assertEquals(30, $balances['reward']);
    }

    public function test_checkout_uses_rewards_before_withdrawable_balance(): void
    {
        $customer = Customer::create(['name' => 'Checkout customer', 'email' => 'checkout-bucket@example.test', 'password' => 'password123']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'credit', 'kind' => 'cashback', 'bucket' => 'reward', 'amount' => 60, 'description' => 'Cashback']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'credit', 'kind' => 'refund', 'bucket' => 'withdrawable', 'amount' => 80, 'description' => 'Refund']);
        $category = ProductCategory::create(['name' => 'Bucket category', 'slug' => 'bucket-category']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Bucket product', 'slug' => 'bucket-product', 'product_type' => 'simple', 'status' => 'active', 'default_selling_price' => 100]);
        ProductLot::create(['product_id' => $product->id, 'lot_number' => 'BUCKET-LOT', 'buying_price' => 50, 'selling_price' => 100, 'quantity' => 1, 'quantity_remaining' => 1]);
        $payment = PaymentMethod::create(['name' => 'Cash on Delivery', 'code' => 'cod', 'is_active' => true]);
        $shipping = ShippingMethod::create(['name' => 'Standard', 'code' => 'standard', 'charge' => 0, 'currency' => 'BDT', 'is_active' => true]);

        $preview = app(CheckoutService::class)->preview($customer, [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method_id' => $payment->id,
            'shipping_method_id' => $shipping->id,
            'use_wallet' => true,
            'shipping_phone' => '01700000000',
            'shipping_address' => 'Dhaka',
        ]);

        $this->assertSame(100.0, $preview['wallet_amount']);
        $this->assertSame(60.0, $preview['wallet_reward_amount']);
        $this->assertSame(40.0, $preview['wallet_withdrawable_amount']);
    }
}
