<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\PartnerWithdrawal;
use App\Models\ReturnRequest;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PartnerPayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_migration_snapshots_existing_pending_requests_and_marks_legacy_paid(): void
    {
        $migration = require database_path('migrations/2026_12_26_000001_add_payout_account_snapshots.php');
        $migration->down();
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'migration-snapshot@example.test', 'store_name' => 'Store', 'store_slug' => 'migration-snapshot', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $account = \App\Models\PartnerPayoutAccount::create(['seller_id' => $seller->id, 'provider' => 'bkash', 'account' => '01700000000']);
        $pendingId = \Illuminate\Support\Facades\DB::table('partner_withdrawals')->insertGetId(['seller_id' => $seller->id, 'partner_payout_account_id' => $account->id, 'amount' => 500, 'status' => 'requested', 'created_at' => now(), 'updated_at' => now()]);
        $paidId = \Illuminate\Support\Facades\DB::table('partner_withdrawals')->insertGetId(['seller_id' => $seller->id, 'partner_payout_account_id' => $account->id, 'amount' => 500, 'status' => 'paid', 'created_at' => now(), 'updated_at' => now()]);
        $migration->up();
        $pending = PartnerWithdrawal::findOrFail($pendingId);
        $this->assertSame('bkash', $pending->method);
        $this->assertSame('01700000000', json_decode($pending->account_details, true)['account']);
        $this->assertSame(1, (int) PartnerWithdrawal::findOrFail($paidId)->allocation_legacy);
        $account->delete();
        $this->assertSame('bkash', $pending->fresh()->method);
    }

    public function test_withdrawal_snapshot_survives_account_edits_and_only_paid_requests_allocate(): void
    {
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'snapshot@example.test', 'store_name' => 'Store', 'store_slug' => 'snapshot-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123', 'commission_rate' => 0]);
        $sellerToken = $seller->createToken('seller', ['seller'])->plainTextToken;
        $admin = Admin::create(['name' => 'Admin', 'email' => 'snapshot-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $adminToken = $admin->createToken('admin', ['admin'])->plainTextToken;
        $order = Order::create(['order_number' => 'SNAP-1', 'status' => 'delivered', 'payment_status' => 'paid', 'subtotal' => 1500, 'total' => 1500, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 1500, 'unit_buying_price' => 0, 'line_subtotal' => 1500, 'line_cost' => 0, 'line_profit' => 1500, 'commission_rate' => 0, 'fulfillment_status' => 'delivered', 'delivered_at' => now()->subDays(10)]);
        $accountId = $this->withToken($sellerToken)->postJson('/api/seller/payout-accounts', ['provider' => 'bkash', 'account' => '01700000000'])->assertCreated()->json('id');
        $rejected = $this->withToken($sellerToken)->postJson('/api/seller/payouts/withdraw', ['amount' => 500, 'payout_account_id' => $accountId])->assertCreated()->json('id');
        $this->withToken($adminToken)->postJson("/api/admin/partner-withdrawals/{$rejected}", ['status' => 'rejected'])->assertOk();
        $this->assertDatabaseCount('seller_payout_allocations', 0);
        $withdrawal = $this->withToken($sellerToken)->postJson('/api/seller/payouts/withdraw', ['amount' => 1500, 'payout_account_id' => $accountId])->assertCreated()->assertJsonPath('method', 'bkash')->json('id');
        $this->withToken($sellerToken)->postJson("/api/seller/payout-accounts/{$accountId}", ['provider' => 'nagad', 'account' => '01800000000'])->assertOk();
        $this->withToken($adminToken)->postJson("/api/admin/partner-withdrawals/{$withdrawal}", ['status' => 'paid', 'transaction_id' => 'TX1'])->assertOk();
        $response = $this->withToken($sellerToken)->getJson('/api/seller/payouts')->assertOk()->assertJsonPath('earnings.0.order_number', 'SNAP-1')->assertJsonPath('earnings.0.withdrawal_reference', 'PAY-'.str_pad((string) $withdrawal, 5, '0', STR_PAD_LEFT))->assertJsonPath('withdrawals.0.method', 'bkash');
        $this->assertSame('01700000000', json_decode($response->json('withdrawals.0.account_details'), true)['account']);
        $this->withToken($sellerToken)->postJson("/api/seller/payout-accounts/{$accountId}/delete")->assertOk();
        $this->withToken($adminToken)->getJson('/api/admin/partner-withdrawals')->assertOk()->assertJsonPath('data.0.method', 'bkash');
    }

    public function test_seller_manages_a_payout_account_and_admin_settles_request(): void
    {
        $seller = Seller::create([
            'seller_name' => 'Payout Seller', 'email' => 'payout-seller@example.test', 'store_name' => 'Payout Store',
            'store_slug' => 'payout-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123',
        ]);
        $sellerToken = $seller->createToken('test', ['seller'])->plainTextToken;
        $account = $this->withToken($sellerToken)->postJson('/api/seller/payout-accounts', [
            'provider' => 'bkash', 'account' => '01700000000',
        ])->assertCreated()->assertJsonPath('isSelected', true)->json('id');
        $this->withToken($sellerToken)->getJson('/api/seller/payouts')->assertOk()
            ->assertJsonPath('rules.min_amount', 500)->assertJsonPath('accounts.0.id', $account);
        $this->withToken($sellerToken)->postJson('/api/seller/payout-accounts', [
            'provider' => 'upay', 'account' => '01800000000',
        ])->assertCreated()->assertJsonPath('provider', 'upay');

        $withdrawal = PartnerWithdrawal::create(['seller_id' => $seller->id, 'partner_payout_account_id' => $account, 'amount' => 500, 'reference' => 'PAY-00001']);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'payout-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $adminToken = $admin->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($adminToken)->postJson("/api/admin/partner-withdrawals/{$withdrawal->id}", [
            'status' => 'paid', 'transaction_id' => 'TXN-1',
        ])->assertOk()->assertJsonPath('status', 'paid')->assertJsonPath('payee.store_name', 'Payout Store');
    }

    public function test_only_balance_refunds_reduce_a_sellers_payout(): void
    {
        $seller = Seller::create(['seller_name' => 'Refund Seller', 'email' => 'refund-payout@example.test', 'store_name' => 'Refund Store', 'store_slug' => 'refund-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123', 'commission_rate' => 10]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'refund-buyer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'REFUND-PAYOUT', 'customer_id' => $customer->id, 'status' => 'delivered', 'subtotal' => 200, 'total' => 200, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $balanceItem = OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'product_name' => 'Balance item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'commission_rate' => 10, 'fulfillment_status' => 'delivered', 'delivered_at' => now()]);
        $originalItem = OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'product_name' => 'Original item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'commission_rate' => 10, 'fulfillment_status' => 'delivered', 'delivered_at' => now()]);
        ReturnRequest::create(['order_id' => $order->id, 'order_item_id' => $balanceItem->id, 'customer_id' => $customer->id, 'seller_id' => $seller->id, 'reference' => 'RET-BALANCE', 'type' => 'refund', 'status' => 'refunded', 'quantity' => 1, 'reason' => 'Damaged', 'refund_to' => 'balance', 'refund_amount' => 100, 'completed_at' => now()]);
        ReturnRequest::create(['order_id' => $order->id, 'order_item_id' => $originalItem->id, 'customer_id' => $customer->id, 'seller_id' => $seller->id, 'reference' => 'RET-ORIGINAL', 'type' => 'refund', 'status' => 'refunded', 'quantity' => 1, 'reason' => 'Damaged', 'refund_to' => 'original', 'refund_amount' => 100, 'completed_at' => now()]);

        $earnings = $this->withToken($seller->createToken('test', ['seller:basic'])->plainTextToken)->getJson('/api/seller/payouts')->assertOk()->json('earnings');

        $refund = collect($earnings)->firstWhere('id', 'refund-' . ReturnRequest::where('reference', 'RET-BALANCE')->value('id'));
        $this->assertNotNull($refund);
        $this->assertSame('REFUND-PAYOUT', $refund['order_number']);
        $this->assertFalse(collect($earnings)->contains('id', 'refund-' . ReturnRequest::where('reference', 'RET-ORIGINAL')->value('id')));
    }
}
