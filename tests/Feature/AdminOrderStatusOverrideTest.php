<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AdminOrderStatusOverrideTest extends TestCase
{
    use RefreshDatabase;

    public function test_reopening_reverses_overpayment_on_another_parcel_before_previous_balance_is_settled(): void
    {
        [$admin, $order, $house, $item, , $customer] = $this->order('cancelled', [], true);
        $order->update(['refund_ownership_verified' => true, 'is_guest' => false, 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'previous_balance' => 100]);
        $order->forceFill(['cashback_policy' => ['enabled' => false, 'percent' => 0, 'min' => 0, 'max' => 0]])->save();
        $house->update(['prepaid_amount' => 500, 'previous_balance' => 100, 'delivery_result' => 'not_received', 'cancelled_by' => 'courier']);
        $item->update(['courier_cancelled' => true]);
        $store = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'R23-STORE', 'ships_by' => 'seller', 'status' => 'cancelled', 'store_name' => 'Store', 'subtotal' => 500, 'shipping_charge' => 0, 'discount_share' => 0, 'prepaid_amount' => 500]);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $store->id, 'product_name' => 'Store item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'cancelled']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'previous_balance_reversal', 'bucket' => 'withdrawable', 'amount' => 100, 'description' => 'Existing debt']);
        $ledger = app(\App\Services\WalletLedgerService::class);
        $ledger->parcelCancellationCredit($order->fresh(), $store);
        $ledger->parcelExcessCancellationCredit($order->fresh(), $store);
        $balance = fn () => app(\App\Services\WalletBalanceService::class)->balance($customer->id);
        $this->assertEquals(500, $balance());
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertEquals(400, $balance());
        $this->assertSame('cancelled', $store->fresh()->status);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'delivered'])->assertOk();
        $this->assertEquals(500, $balance());
    }

    public function test_courier_cancelled_only_parcel_can_be_reopened(): void
    {
        [$admin, $order, $group, $item] = $this->order('cancelled', [], true);
        $group->update(['delivery_result' => 'not_received', 'cancelled_by' => 'courier', 'delivery_result_at' => now()]);
        $item->update(['courier_cancelled' => true]);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertNull($group->fresh()->delivery_result);
        $this->assertSame('confirmed', $item->fresh()->fulfillment_status);
    }

    public function test_courier_cancelled_refunded_parcel_cannot_reopen_until_refund_is_cleared(): void
    {
        [$admin, $order, $group, $item] = $this->order('cancelled', [], true);
        $group->update(['delivery_result' => 'not_received', 'cancelled_by' => 'courier']);
        $item->update(['courier_cancelled' => true]);
        $order->update(['refunded_at' => now(), 'refunded_amount' => 10, 'refunded_to' => 'manual']);
        $order->refundParcels()->create(['store_group_id' => $group->id, 'amount' => 10]);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('not_received', $group->fresh()->delivery_result);
        $this->assertSame('cancelled', $item->fresh()->fulfillment_status);
    }

    public function test_shipped_last_parcel_returns_overpayment_when_other_parcel_was_not_received(): void
    {
        [$admin, $order, $house, $item, , $customer] = $this->order('shipped');
        $order->update(['refund_ownership_verified' => true, 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000]);
        $house->update(['prepaid_amount' => 500]);
        $item->update(['line_subtotal' => 500]);
        $failed = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'SHIPPED-FAILED', 'ships_by' => 'nexf', 'status' => 'cancelled', 'store_name' => 'House', 'subtotal' => 500, 'shipping_charge' => 0, 'discount_share' => 0, 'prepaid_amount' => 500, 'delivery_result' => 'not_received', 'cancelled_by' => 'courier']);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $failed->id, 'product_name' => 'Returned', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'cancelled', 'courier_cancelled' => true]);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/cancel")->assertOk();
        $this->assertSame('return_pending', $item->fresh()->fulfillment_status);
        $this->assertEquals(600, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
    }

    public function test_reopening_shipped_order_keeps_credit_for_store_parcel_awaiting_return(): void
    {
        [$admin, $order, $house, $item, , $customer] = $this->order('shipped');
        $order->update(['refund_ownership_verified' => true, 'payment_method_code' => 'bkash', 'paid_amount' => 1000, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000]);
        $house->update(['prepaid_amount' => 500]);
        $item->update(['line_subtotal' => 500]);
        $store = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'SHIPPED-STORE', 'ships_by' => 'seller', 'status' => 'shipped', 'store_name' => 'Store', 'subtotal' => 500, 'shipping_charge' => 0, 'discount_share' => 0, 'prepaid_amount' => 500]);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $store->id, 'product_name' => 'Store item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'shipped']);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/cancel")->assertOk();
        $this->assertEquals(1000, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertEquals(500, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
        $this->assertSame('return_pending', $store->fresh()->status);
    }

    public function test_reopening_restores_existing_debt_without_treating_it_as_spent_credit(): void
    {
        [$admin, $order, , , , $customer] = $this->order('cancelled', [], true);
        $order->update(['refund_ownership_verified' => true, 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'previous_balance' => 100]);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'previous_balance_reversal', 'bucket' => 'withdrawable', 'amount' => 100, 'description' => 'Existing debt']);
        app(\App\Services\WalletLedgerService::class)->cancellationCredit($order->fresh());
        $this->assertEquals(1000, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertEquals(-100, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
    }

    public function test_reopening_still_refuses_when_cancelled_credit_was_spent_despite_existing_debt(): void
    {
        [$admin, $order, , $item, , $customer] = $this->order('cancelled', [], true);
        $order->update(['refund_ownership_verified' => true, 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'previous_balance' => 100]);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'previous_balance_reversal', 'bucket' => 'withdrawable', 'amount' => 100, 'description' => 'Existing debt']);
        app(\App\Services\WalletLedgerService::class)->cancellationCredit($order->fresh());
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'spend', 'bucket' => 'withdrawable', 'amount' => 50, 'description' => 'Spent']);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('cancelled', $item->fresh()->fulfillment_status);
        $this->assertEquals(950, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
    }

    public function test_mixed_parcel_cancel_reopen_and_cancel_again_preserves_the_store_credit(): void
    {
        [$admin, $order, $house, $item, , $customer] = $this->order('confirmed');
        $order->update(['refund_ownership_verified' => true, 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000]);
        $house->update(['prepaid_amount' => 500]);
        $item->update(['line_subtotal' => 500]);
        $store = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'CYCLE-STORE', 'ships_by' => 'seller', 'status' => 'cancelled', 'store_name' => 'Store', 'subtotal' => 500, 'shipping_charge' => 0, 'discount_share' => 0, 'prepaid_amount' => 500]);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $store->id, 'product_name' => 'Store item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'cancelled']);
        app(\App\Services\WalletLedgerService::class)->parcelCancellationCredit($order->fresh(), $store);
        $balance = fn () => app(\App\Services\WalletBalanceService::class)->balance($customer->id);
        $this->assertEquals(500, $balance());
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/cancel")->assertOk();
        $this->assertEquals(1100, $balance());
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertEquals(500, $balance());
        $this->assertSame('cancelled', $store->fresh()->status);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/cancel")->assertOk();
        $this->assertEquals(1100, $balance());
    }

    public function test_reopen_and_recancel_leaves_courier_returned_parcel_and_its_refund_untouched(): void
    {
        [$admin, $order, $house, , , $customer] = $this->order('cancelled', [], true);
        $order->update(['refund_ownership_verified' => true, 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000]);
        $house->update(['prepaid_amount' => 500]);
        $returned = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'CYCLE-COURIER', 'ships_by' => 'nexf', 'status' => 'cancelled', 'store_name' => 'House', 'subtotal' => 500, 'shipping_charge' => 0, 'discount_share' => 0, 'prepaid_amount' => 500, 'delivery_result' => 'not_received', 'cancelled_by' => 'courier']);
        $returnedItem = OrderItem::create(['order_id' => $order->id, 'store_group_id' => $returned->id, 'product_name' => 'Returned item', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'cancelled', 'courier_cancelled' => true]);
        app(\App\Services\WalletLedgerService::class)->parcelCancellationCredit($order->fresh(), $house);
        app(\App\Services\WalletLedgerService::class)->parcelExcessCancellationCredit($order->fresh(), $house);
        $balance = fn () => app(\App\Services\WalletBalanceService::class)->balance($customer->id);
        $this->assertEquals(600, $balance());
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertEquals(0, $balance());
        $this->assertSame('not_received', $returned->fresh()->delivery_result);
        $this->assertSame('cancelled', $returnedItem->fresh()->fulfillment_status);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/cancel")->assertOk();
        $this->assertEquals(600, $balance());
    }

    public function test_cancelling_the_last_parcel_returns_excess_not_already_refunded(): void
    {
        [$admin, $order, $house, $item, , $customer] = $this->order('confirmed');
        $order->update(['refund_ownership_verified' => true, 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'refunded_at' => now(), 'refunded_amount' => 550]);
        $house->update(['prepaid_amount' => 500]);
        $item->update(['line_subtotal' => 500]);
        $failed = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'OVERPAY-FAILED', 'ships_by' => 'nexf', 'status' => 'cancelled', 'store_name' => 'House', 'subtotal' => 500, 'shipping_charge' => 0, 'discount_share' => 0, 'prepaid_amount' => 500, 'delivery_result' => 'not_received', 'cancelled_by' => 'courier']);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $failed->id, 'product_name' => 'Returned', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'cancelled', 'courier_cancelled' => true]);
        $order->refundParcels()->create(['store_group_id' => $failed->id, 'amount' => 550]);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/cancel")->assertOk();
        $this->assertEquals(550, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
        $this->assertSame('not_received', $failed->fresh()->delivery_result);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertEquals(0, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
        $this->assertSame('not_received', $failed->fresh()->delivery_result);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/cancel")->assertOk();
        $this->assertEquals(550, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
        $this->assertEquals(550, $order->fresh()->refunded_amount);
    }

    public function test_cancelling_after_a_partial_parcel_refund_returns_the_full_remaining_overpayment(): void
    {
        [$admin, $order, $house, $item, , $customer] = $this->order('confirmed');
        $order->update(['refund_ownership_verified' => true, 'payment_method_code' => 'bkash', 'paid_amount' => 1100, 'payment_received_at' => now(), 'subtotal' => 1000, 'total' => 1000, 'refunded_at' => now(), 'refunded_amount' => 400]);
        $house->update(['prepaid_amount' => 500]);
        $item->update(['line_subtotal' => 500]);
        $failed = OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'OVERPAY-400-FAILED', 'ships_by' => 'nexf', 'status' => 'cancelled', 'store_name' => 'House', 'subtotal' => 500, 'shipping_charge' => 0, 'discount_share' => 0, 'prepaid_amount' => 500, 'delivery_result' => 'not_received', 'cancelled_by' => 'courier']);
        OrderItem::create(['order_id' => $order->id, 'store_group_id' => $failed->id, 'product_name' => 'Returned', 'quantity' => 1, 'unit_selling_price' => 500, 'unit_buying_price' => 0, 'line_subtotal' => 500, 'line_cost' => 0, 'line_profit' => 500, 'fulfillment_status' => 'cancelled', 'courier_cancelled' => true]);
        $order->refundParcels()->create(['store_group_id' => $failed->id, 'amount' => 400]);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/cancel")->assertOk();
        $this->assertEquals(600, app(\App\Services\WalletBalanceService::class)->balance($customer->id));
        $this->assertSame('not_received', $failed->fresh()->delivery_result);
    }

    public function test_refunded_order_cannot_change_status_until_refund_is_cleared(): void
    {
        [$admin, $order, $group, $item] = $this->order('confirmed');
        $order->update(['refunded_at' => now(), 'refunded_amount' => 10, 'refunded_to' => 'manual']);
        $order->refundParcels()->create(['store_group_id' => $group->id, 'amount' => 10]);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'delivered'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('confirmed', $item->fresh()->fulfillment_status);
        $this->assertSame('confirmed', $order->fresh()->status);
    }

    public function test_manual_status_change_clears_the_courier_result(): void
    {
        [$admin, $order, $group] = $this->order('delivered');
        $group->update(['delivery_result' => 'partial', 'delivery_result_at' => now(), 'collected_amount' => 75, 'courier_status' => 'partial_delivered']);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();
        $this->assertNull($group->fresh()->delivery_result);
        $this->assertNull($group->fresh()->collected_amount);
        $this->assertNotNull($group->fresh()->courier_event_at);
    }

    public function test_staff_can_jump_a_nexf_parcel_to_delivered_without_booking_steadfast(): void
    {
        [$admin, $order, $group, $item] = $this->order('confirmed');
        Http::fake();
        Mail::fake();

        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'delivered'])
            ->assertOk()->assertJsonPath('order.status', 'delivered');

        $this->assertSame('delivered', $item->fresh()->fulfillment_status);
        $this->assertNotNull($item->fresh()->delivered_at);
        $this->assertNull($group->fresh()->courier_consignment_id);
        Http::assertNothingSent();
    }

    public function test_staff_can_take_a_shipped_nexf_parcel_back_and_clear_its_local_courier_record(): void
    {
        [$admin, $order, $group, $item] = $this->order('shipped', [
            'courier_provider' => 'steadfast', 'courier_consignment_id' => '123', 'tracking_number' => 'SFR-123',
            'courier_tracking_url' => 'https://steadfast.test/tl/123', 'courier_invoice' => 'INV-123',
            'courier_status' => 'in_review', 'shipped_at' => now(),
        ]);
        $item->update([
            'courier_provider' => 'steadfast', 'courier_consignment_id' => '123', 'tracking_number' => 'SFR-123',
            'courier_tracking_url' => 'https://steadfast.test/tl/123', 'courier_invoice' => 'INV-123',
            'courier_status' => 'in_review', 'shipped_at' => now(),
        ]);

        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'confirmed'])->assertOk();

        $this->assertSame('confirmed', $item->fresh()->fulfillment_status);
        $this->assertNull($item->fresh()->courier_consignment_id);
        $this->assertNull($item->fresh()->tracking_number);
        $this->assertNull($item->fresh()->shipped_at);
        $this->assertNull($group->fresh()->courier_consignment_id);
        $this->assertNull($group->fresh()->tracking_number);
        $this->assertNull($group->fresh()->shipped_at);
    }

    public function test_reopening_a_cancelled_nexf_order_retakes_stock_and_reverses_its_cancellation_credit(): void
    {
        [$admin, $order, $group, $item, $product, $customer] = $this->order('cancelled', [], true);
        CustomerWalletTransaction::create([
            'customer_id' => $customer->id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'cancellation_credit',
            'bucket' => 'reward', 'amount' => 100, 'source_key' => "order:{$order->id}:cancellation:reward", 'description' => 'Cancellation credit',
        ]);

        $this->assertSame(5, (int) ProductLot::where('product_id', $product->id)->value('quantity_remaining'));
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'pending'])->assertOk();

        $this->assertSame('pending', $order->fresh()->status);
        $this->assertNull($order->fresh()->cancelled_at);
        $this->assertSame('pending', $item->fresh()->fulfillment_status);
        $this->assertSame(4, (int) ProductLot::where('product_id', $product->id)->value('quantity_remaining'));
        $this->assertDatabaseHas('customer_wallet_transactions', [
            'customer_id' => $customer->id, 'order_id' => $order->id, 'type' => 'debit', 'kind' => 'cancellation_reversal',
            'source_key' => "order:{$order->id}:cancellation:reward:reversal",
        ]);
    }

    public function test_reopening_does_not_make_a_spent_cancellation_credit_negative(): void
    {
        [$admin, $order, , $item, $product, $customer] = $this->order('cancelled', [], true);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'order_id' => $order->id, 'type' => 'credit', 'kind' => 'cancellation_credit', 'bucket' => 'reward', 'amount' => 100, 'source_key' => "order:{$order->id}:cancellation:reward", 'description' => 'Cancellation credit']);
        CustomerWalletTransaction::create(['customer_id' => $customer->id, 'type' => 'debit', 'kind' => 'spend', 'bucket' => 'reward', 'amount' => 100, 'description' => 'Spent']);
        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'pending'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('cancelled', $item->fresh()->fulfillment_status);
        $this->assertSame(5, (int) ProductLot::where('product_id', $product->id)->value('quantity_remaining'));
    }

    public function test_status_override_leaves_a_seller_parcel_alone(): void
    {
        [$admin, $order, $group, $item] = $this->order('confirmed');
        $seller = Seller::create(['seller_name' => 'Store owner', 'store_name' => 'Store', 'store_slug' => 'store', 'email' => 'store@example.test', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $sellerGroup = OrderStoreGroup::create(['order_id' => $order->id, 'number' => "{$order->order_number}-STORE", 'seller_id' => $seller->id, 'ships_by' => 'seller', 'status' => 'shipped', 'store_name' => 'Store', 'subtotal' => 10, 'shipping_charge' => 0, 'discount_share' => 0]);
        $sellerItem = OrderItem::create(['order_id' => $order->id, 'store_group_id' => $sellerGroup->id, 'seller_id' => $seller->id, 'product_name' => 'Seller item', 'quantity' => 1, 'unit_selling_price' => 10, 'unit_buying_price' => 5, 'line_subtotal' => 10, 'line_cost' => 5, 'line_profit' => 5, 'fulfillment_status' => 'shipped', 'tracking_number' => 'SELLER-1']);

        $this->as($admin)->postJson("/api/admin/orders/{$order->id}/status", ['status' => 'pending'])->assertOk();

        $this->assertSame('pending', $item->fresh()->fulfillment_status);
        $this->assertSame('shipped', $sellerItem->fresh()->fulfillment_status);
        $this->assertSame('SELLER-1', $sellerItem->fresh()->tracking_number);
    }

    private function order(string $status, array $groupAttributes = [], bool $cancelled = false): array
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => "admin-{$status}-{$cancelled}@example.test", 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Customer', 'email' => "customer-{$status}-{$cancelled}@example.test", 'password' => 'password123']);
        $category = ProductCategory::create(['name' => "Category {$status} {$cancelled}", 'slug' => "category-{$status}-{$cancelled}"]);
        $product = Product::create(['category_id' => $category->id, 'name' => 'House item', 'slug' => "house-item-{$status}-{$cancelled}", 'product_type' => 'simple', 'status' => 'active', 'default_selling_price' => 100]);
        ProductLot::create(['product_id' => $product->id, 'lot_number' => "LOT-{$status}-{$cancelled}", 'buying_price' => 50, 'selling_price' => 100, 'quantity' => 5, 'quantity_remaining' => 5]);
        $order = Order::create(['customer_id' => $customer->id, 'order_number' => "OVERRIDE-{$status}-{$cancelled}", 'status' => $cancelled ? 'cancelled' : $status, 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Customer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka', 'cancelled_at' => $cancelled ? now() : null, 'cancelled_by' => $cancelled ? 'admin' : null]);
        $group = OrderStoreGroup::create(array_merge(['order_id' => $order->id, 'number' => "{$order->order_number}-NEXF", 'ships_by' => 'nexf', 'status' => $status, 'store_name' => 'NEXF', 'subtotal' => 100, 'shipping_charge' => 0, 'discount_share' => 0], $groupAttributes));
        $item = OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_id' => $product->id, 'product_name' => $product->name, 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'lot_allocations' => [['lot_id' => ProductLot::where('product_id', $product->id)->value('id'), 'quantity' => 1]], 'fulfillment_status' => $cancelled ? 'cancelled' : $status]);

        return [$admin, $order, $group, $item, $product, $customer];
    }

    private function as(Admin $admin): static
    {
        return $this->withToken($admin->createToken('test', ['admin:orders'])->plainTextToken);
    }
}
