<?php

namespace Tests\Feature;

use App\Models\PartnerWithdrawal;
use App\Models\Seller;
use App\Services\SellerPayoutAllocationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SellerPayoutAllocationTest extends TestCase
{
    use RefreshDatabase;

    public function test_old_deductions_and_old_payout_do_not_assign_a_new_reference_to_old_earnings(): void
    {
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'legacy-deduction@example.test', 'store_name' => 'Seller', 'store_slug' => 'legacy-deduction', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $legacy = PartnerWithdrawal::create(['seller_id' => $seller->id, 'amount' => 800, 'reference' => 'OLD', 'status' => 'paid']);
        DB::table('partner_withdrawals')->where('id', $legacy->id)->update(['allocation_legacy' => true, 'processed_at' => '2026-01-03 00:00:00']);
        $new = PartnerWithdrawal::create(['seller_id' => $seller->id, 'amount' => 500, 'reference' => 'NEW']);
        $rows = [['id' => 'item-1', 'date' => '2026-01-01', 'amount' => 1000, 'state' => 'settled'], ['id' => 'refund-1', 'date' => '2026-01-02', 'amount' => -200, 'state' => 'settled'], ['id' => 'item-2', 'date' => '2026-01-04', 'amount' => 500, 'state' => 'settled']];
        $service = app(SellerPayoutAllocationService::class);
        DB::transaction(fn () => $service->allocate($seller, $new, $rows));
        $result = collect($service->withReferences($seller, $rows))->keyBy('id');
        $this->assertNull($result['item-1']['withdrawal_reference']);
        $this->assertNull($result['refund-1']['withdrawal_reference']);
        $this->assertSame('NEW', $result['item-2']['withdrawal_reference']);
    }

    public function test_uncovered_payment_is_applied_before_later_earnings_are_paid(): void
    {
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'uncovered@example.test', 'store_name' => 'Seller', 'store_slug' => 'uncovered', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $service = app(SellerPayoutAllocationService::class);
        $first = PartnerWithdrawal::create(['seller_id' => $seller->id, 'amount' => 500, 'reference' => 'PAY-1']);
        DB::transaction(fn () => $service->allocate($seller, $first, []));
        $rows = [['id' => 'item-1', 'date' => '2026-01-01', 'amount' => 1000, 'state' => 'settled']];
        $second = PartnerWithdrawal::create(['seller_id' => $seller->id, 'amount' => 500, 'reference' => 'PAY-2']);
        DB::transaction(fn () => $service->allocate($seller, $second, $rows));
        $this->assertEquals(50000, DB::table('seller_payout_allocations')->where('withdrawal_id', $second->id)->where('kind', 'offset')->sum('amount_cents'));
        $this->assertEquals(50000, DB::table('seller_payout_allocations')->where('withdrawal_id', $second->id)->where('kind', 'payment')->sum('amount_cents'));
    }

    public function test_shrinking_a_paid_row_reduces_the_next_unpaid_earnings_once_and_shortage_is_allowed(): void
    {
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'shrink@example.test', 'store_name' => 'Seller', 'store_slug' => 'shrink', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $rows = [['id' => 'item-1', 'date' => '2026-01-01', 'amount' => 500, 'state' => 'settled'], ['id' => 'item-2', 'date' => '2026-01-02', 'amount' => 1000, 'state' => 'settled']];
        $service = app(SellerPayoutAllocationService::class);
        $first = PartnerWithdrawal::create(['seller_id' => $seller->id, 'amount' => 500, 'reference' => 'PAY-1']);
        DB::transaction(fn () => $service->allocate($seller, $first, $rows));
        $rows[0]['amount'] = 300;
        $second = PartnerWithdrawal::create(['seller_id' => $seller->id, 'amount' => 500, 'reference' => 'PAY-2']);
        DB::transaction(fn () => $service->allocate($seller, $second, $rows));
        $this->assertEquals(20000, DB::table('seller_payout_allocations')->where('withdrawal_id', $second->id)->where('kind', 'offset')->sum('amount_cents'));
        $third = PartnerWithdrawal::create(['seller_id' => $seller->id, 'amount' => 500, 'reference' => 'PAY-3']);
        DB::transaction(fn () => $service->allocate($seller, $third, $rows));
        $this->assertEquals(0, DB::table('seller_payout_allocations')->where('withdrawal_id', $third->id)->where('kind', 'offset')->sum('amount_cents'));
        $this->assertEquals(30000, DB::table('seller_payout_allocations')->where('withdrawal_id', $third->id)->where('kind', 'payment')->sum('amount_cents'));
    }

    public function test_deductions_and_split_payments_use_oldest_earnings_and_keep_full_allocations(): void
    {
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'alloc@example.test', 'store_name' => 'Seller', 'store_slug' => 'alloc', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $rows = [
            ['id' => 'item-1', 'date' => '2026-01-01', 'amount' => 1000, 'state' => 'settled'],
            ['id' => 'item-2', 'date' => '2026-01-02', 'amount' => 1000, 'state' => 'settled'],
            ['id' => 'refund-1', 'date' => '2026-01-03', 'amount' => -200, 'state' => 'settled'],
        ];
        $service = app(SellerPayoutAllocationService::class);
        $first = PartnerWithdrawal::create(['seller_id' => $seller->id, 'amount' => 500, 'reference' => 'PAY-1']);
        DB::transaction(fn () => $service->allocate($seller, $first, $rows));
        $result = collect($service->withReferences($seller, $rows))->keyBy('id');
        $this->assertNull($result['item-1']['withdrawal_reference']);
        $this->assertSame('PAY-1', $result['refund-1']['withdrawal_reference']);
        $second = PartnerWithdrawal::create(['seller_id' => $seller->id, 'amount' => 500, 'reference' => 'PAY-2']);
        DB::transaction(fn () => $service->allocate($seller, $second, $rows));
        $result = collect($service->withReferences($seller, $rows))->keyBy('id');
        $this->assertSame('PAY-2', $result['item-1']['withdrawal_reference']);
        $this->assertNull($result['item-2']['withdrawal_reference']);
        $this->assertEquals(50000, DB::table('seller_payout_allocations')->where('withdrawal_id', $first->id)->where('kind', 'payment')->sum('amount_cents'));
        $this->assertEquals(50000, DB::table('seller_payout_allocations')->where('withdrawal_id', $second->id)->where('kind', 'payment')->sum('amount_cents'));
    }

    public function test_legacy_paid_amount_is_not_attributed_to_a_new_withdrawal(): void
    {
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'legacy-alloc@example.test', 'store_name' => 'Seller', 'store_slug' => 'legacy-alloc', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $legacy = PartnerWithdrawal::create(['seller_id' => $seller->id, 'amount' => 500, 'reference' => 'PAY-OLD', 'status' => 'paid']);
        DB::table('partner_withdrawals')->where('id', $legacy->id)->update(['allocation_legacy' => true]);
        $new = PartnerWithdrawal::create(['seller_id' => $seller->id, 'amount' => 500, 'reference' => 'PAY-NEW']);
        $rows = [['id' => 'item-1', 'date' => '2026-01-01', 'amount' => 500, 'state' => 'settled'], ['id' => 'item-2', 'date' => '2026-01-02', 'amount' => 500, 'state' => 'settled']];
        $service = app(SellerPayoutAllocationService::class);
        DB::transaction(fn () => $service->allocate($seller, $new, $rows));
        $result = collect($service->withReferences($seller, $rows))->keyBy('id');
        $this->assertNull($result['item-1']['withdrawal_reference']);
        $this->assertSame('PAY-NEW', $result['item-2']['withdrawal_reference']);
    }
}
