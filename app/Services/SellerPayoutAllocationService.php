<?php

namespace App\Services;

use App\Models\PartnerWithdrawal;
use App\Models\Seller;
use Illuminate\Support\Facades\DB;

class SellerPayoutAllocationService
{
    /** Called inside the withdrawal transaction, with the seller row locked. */
    public function allocate(Seller $seller, PartnerWithdrawal $withdrawal, array $earnings): void
    {
        $state = DB::table('seller_payout_allocation_states')->where('seller_id', $seller->id)->lockForUpdate()->first();
        $initializing = ! $state;
        if ($initializing) {
            $legacy = PartnerWithdrawal::where('seller_id', $seller->id)->where('status', 'paid')->where('allocation_legacy', true)->sum('amount');
            DB::table('seller_payout_allocation_states')->insert(['seller_id' => $seller->id, 'legacy_remaining_cents' => $this->cents($legacy), 'created_at' => now(), 'updated_at' => now()]);
            $state = (object) ['legacy_remaining_cents' => $this->cents($legacy)];
        }
        $rows = collect($earnings)->where('state', 'settled')->sortBy(fn ($row) => $row['date'].'|'.$row['id'])->keyBy('id');
        $history = DB::table('seller_payout_allocations')->where('seller_id', $seller->id)->get();
        $used = [];
        foreach ($history as $entry) $used[$entry->row_key][$entry->kind] = ($used[$entry->row_key][$entry->kind] ?? 0) + $entry->amount_cents;
        $positive = [];
        foreach ($rows as $key => $row) {
            $value = $this->cents($row['amount']);
            if ($value > 0) $positive[$key] = max(0, $value - ($used[$key]['payment'] ?? 0) - ($used[$key]['offset'] ?? 0) - ($used[$key]['legacy'] ?? 0));
        }
        if ($initializing && $state->legacy_remaining_cents > 0) {
            $lastLegacyAt = PartnerWithdrawal::where('seller_id', $seller->id)->where('status', 'paid')->where('allocation_legacy', true)
                ->selectRaw('MAX(COALESCE(processed_at, updated_at)) as last_paid')->value('last_paid');
            foreach ($rows as $key => $row) {
                $value = $this->cents($row['amount']);
                if ($value >= 0 || ! $lastLegacyAt || \Carbon\CarbonImmutable::parse($row['date'])->gt(\Carbon\CarbonImmutable::parse($lastLegacyAt))) continue;
                $remaining = -$value;
                $this->consume($seller, null, $positive, $remaining, 'legacy');
                $consumed = -$value - $remaining;
                if ($consumed > 0) {
                    $this->record($seller, null, $key, 'legacy_deduction', $consumed);
                    $used[$key]['legacy_deduction'] = $consumed;
                }
            }
        }
        $legacyRemaining = (int) $state->legacy_remaining_cents;
        $this->consume($seller, null, $positive, $legacyRemaining, 'legacy');
        DB::table('seller_payout_allocation_states')->where('seller_id', $seller->id)->update(['legacy_remaining_cents' => $legacyRemaining, 'updated_at' => now()]);

        $uncovered = max(0, ($used['__uncovered__']['uncovered'] ?? 0) - ($used['__uncovered__']['recovered'] ?? 0));
        $uncoveredBefore = $uncovered;
        $this->consume($seller, $withdrawal, $positive, $uncovered, 'offset');
        if ($uncoveredBefore > $uncovered) $this->record($seller, $withdrawal, '__uncovered__', 'recovered', $uncoveredBefore - $uncovered);

        // An allocated row that shrank or disappeared creates a debt once, not once per payout.
        foreach ($used as $key => $kinds) {
            $allocated = ($kinds['payment'] ?? 0) + ($kinds['offset'] ?? 0) + ($kinds['legacy'] ?? 0);
            if ($allocated <= 0) continue;
            $current = max(0, $this->cents($rows->get($key)['amount'] ?? 0));
            $debt = max(0, $allocated - $current - ($kinds['shortfall'] ?? 0));
            if ($debt > 0) {
                $original = $debt;
                $this->consume($seller, $withdrawal, $positive, $debt, 'offset');
                if ($original > $debt) $this->record($seller, $withdrawal, $key, 'shortfall', $original - $debt);
            }
        }
        foreach ($rows as $key => $row) {
            $value = $this->cents($row['amount']);
            if ($value >= 0) continue;
            $remaining = max(0, -$value - ($used[$key]['deduction'] ?? 0) - ($used[$key]['legacy_deduction'] ?? 0));
            $original = $remaining;
            $this->consume($seller, $withdrawal, $positive, $remaining, 'offset');
            if ($original > $remaining) $this->record($seller, $withdrawal, $key, 'deduction', $original - $remaining);
        }
        $remaining = $this->cents($withdrawal->amount);
        $this->consume($seller, $withdrawal, $positive, $remaining, 'payment');
        if ($remaining > 0) $this->record($seller, $withdrawal, '__uncovered__', 'uncovered', $remaining);
    }

    public function withReferences(Seller $seller, array $earnings): array
    {
        $entries = DB::table('seller_payout_allocations as a')->leftJoin('partner_withdrawals as w', 'w.id', '=', 'a.withdrawal_id')
            ->where('a.seller_id', $seller->id)->orderBy('a.id')->get(['a.row_key', 'a.kind', 'a.amount_cents', 'w.reference']);
        $byRow = $entries->groupBy('row_key');
        foreach ($earnings as &$row) {
            $allocations = $byRow->get($row['id'], collect());
            $kinds = $this->cents($row['amount']) < 0 ? ['legacy_deduction', 'deduction'] : ['legacy', 'offset', 'payment'];
            $used = $allocations->whereIn('kind', $kinds)->sum('amount_cents');
            $last = $allocations->whereIn('kind', $kinds)->whereNotNull('reference')->last();
            $row['withdrawal_reference'] = $this->cents($row['amount']) !== 0 && $used >= abs($this->cents($row['amount'])) ? ($last->reference ?? null) : null;
        }
        return $earnings;
    }

    private function consume(Seller $seller, ?PartnerWithdrawal $withdrawal, array &$positive, int &$amount, string $kind): void
    {
        foreach ($positive as $key => &$available) {
            if ($amount <= 0) break;
            $used = min($available, $amount);
            if ($used <= 0) continue;
            $this->record($seller, $withdrawal, $key, $kind, $used);
            $available -= $used;
            $amount -= $used;
        }
    }

    private function record(Seller $seller, ?PartnerWithdrawal $withdrawal, string $key, string $kind, int $cents): void
    {
        DB::table('seller_payout_allocations')->insert(['seller_id' => $seller->id, 'withdrawal_id' => $withdrawal?->id, 'row_key' => $key, 'kind' => $kind, 'amount_cents' => $cents, 'created_at' => now(), 'updated_at' => now()]);
    }

    private function cents(mixed $amount): int { return (int) round((float) $amount * 100); }
}
