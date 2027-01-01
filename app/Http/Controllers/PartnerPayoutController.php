<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Models\ReturnRequest;
use App\Models\PartnerPayoutAccount;
use App\Models\PartnerWithdrawal;
use App\Models\Reseller;
use App\Models\Seller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class PartnerPayoutController extends Controller
{
    private const MINIMUM = 500;
    private const HOLD_DAYS = 7;

    public function sellerPayouts(Request $request): JsonResponse
    {
        $seller = $this->seller($request);
        return response()->json($this->payload('seller', $seller));
    }

    public function resellerPayouts(Request $request): JsonResponse
    {
        $reseller = $this->reseller($request);
        return response()->json($this->payload('reseller', $reseller));
    }

    public function withdrawSeller(Request $request): JsonResponse
    {
        return $this->withdraw($request, 'seller', $this->seller($request));
    }

    public function withdrawReseller(Request $request): JsonResponse
    {
        return $this->withdraw($request, 'reseller', $this->reseller($request));
    }

    public function accounts(Request $request, string $type): JsonResponse
    {
        $owner = $this->owner($request, $type);
        return response()->json($this->accountsFor($type, $owner)->orderBy('id')->get()->map(fn (PartnerPayoutAccount $account) => $this->account($account)));
    }

    public function saveAccount(Request $request, string $type, ?int $account = null): JsonResponse
    {
        $owner = $this->owner($request, $type);
        foreach (['account', 'holder', 'bank', 'branch'] as $field) {
            if ($request->has($field)) $request->merge([$field => trim((string) $request->input($field))]);
        }
        $data = $request->validate([
            'provider' => ['required', Rule::in(['bkash', 'nagad', 'rocket', 'upay', 'bank'])],
            'account' => ['required', 'string', 'max:100', $request->input('provider') === 'bank' ? 'regex:/^\d{6,}$/' : 'regex:/^01\d{9}$/'],
            'holder' => ['nullable', 'string', 'max:150'],
            'bank' => ['required_if:provider,bank', 'nullable', 'string', 'max:150'],
            'branch' => ['nullable', 'string', 'max:150'],
        ]);
        $saved = DB::transaction(function () use ($type, $owner, $account, $data) {
            $rows = $this->accountsFor($type, $owner);
            $model = $account ? $rows->whereKey($account)->lockForUpdate()->firstOrFail() : new PartnerPayoutAccount($this->ownerKey($type, $owner));
            if (! $account) {
                $rows->update(['is_selected' => false]);
                $model->is_selected = true;
            }
            $model->fill($data)->save();
            return $model;
        });
        return response()->json($this->account($saved), $account ? 200 : 201);
    }

    public function selectAccount(Request $request, string $type, int $account): JsonResponse
    {
        $owner = $this->owner($request, $type);
        $selected = DB::transaction(function () use ($type, $owner, $account) {
            $rows = $this->accountsFor($type, $owner);
            $model = $rows->whereKey($account)->lockForUpdate()->firstOrFail();
            $rows->update(['is_selected' => false]);
            $model->update(['is_selected' => true]);
            return $model;
        });
        return response()->json($this->account($selected));
    }

    public function deleteAccount(Request $request, string $type, int $account): JsonResponse
    {
        $owner = $this->owner($request, $type);
        DB::transaction(function () use ($type, $owner, $account) {
            $rows = $this->accountsFor($type, $owner);
            $model = $rows->whereKey($account)->lockForUpdate()->firstOrFail();
            $selected = $model->is_selected;
            $model->delete();
            if ($selected) $rows->orderBy('id')->first()?->update(['is_selected' => true]);
        });
        return response()->json(['message' => 'Payout method deleted.']);
    }

    public function adminIndex(Request $request): JsonResponse
    {
        $data = $request->validate(['payee' => ['nullable', Rule::in(['seller', 'reseller'])], 'per_page' => ['nullable', 'integer', 'min:1', 'max:100']]);
        $rows = PartnerWithdrawal::query()->with(['seller:id,seller_name,store_name,email,phone', 'reseller:id,name,email,phone', 'account', 'processedBy:id,name,role'])
            ->when(($data['payee'] ?? null) === 'seller', fn ($query) => $query->whereNotNull('seller_id'))
            ->when(($data['payee'] ?? null) === 'reseller', fn ($query) => $query->whereNotNull('reseller_id'))
            ->latest()->paginate($data['per_page'] ?? 25);
        $rows->getCollection()->transform(fn (PartnerWithdrawal $row) => $this->adminRow($row));
        return response()->json($rows);
    }

    public function adminUpdate(Request $request, PartnerWithdrawal $partnerWithdrawal): JsonResponse
    {
        $admin = $request->user(); abort_unless($admin instanceof Admin, 403);
        $data = $request->validate(['status' => ['required', Rule::in(['paid', 'rejected'])], 'transaction_id' => ['nullable', 'string', 'max:255', 'required_if:status,paid'], 'admin_note' => ['nullable', 'string', 'max:2000']]);
        $row = DB::transaction(function () use ($partnerWithdrawal, $admin, $data) {
            $seller = $partnerWithdrawal->seller_id ? Seller::whereKey($partnerWithdrawal->seller_id)->lockForUpdate()->first() : null;
            $locked = PartnerWithdrawal::lockForUpdate()->findOrFail($partnerWithdrawal->id);
            if ($locked->status !== 'requested') throw ValidationException::withMessages(['status' => ['Only pending requests may be processed.']]);
            if ($data['status'] === 'paid' && $seller) {
                app(\App\Services\SellerPayoutAllocationService::class)->allocate($seller, $locked, $this->earnings('seller', $seller));
            }
            $locked->update(['status' => $data['status'], 'transaction_id' => $data['transaction_id'] ?? null, 'admin_note' => $data['admin_note'] ?? null, 'processed_by_admin_id' => $admin->id, 'processed_at' => now()]);
            return $locked->fresh(['seller:id,seller_name,store_name,email,phone', 'reseller:id,name,email,phone', 'account', 'processedBy:id,name,role']);
        });
        return response()->json($this->adminRow($row));
    }

    private function withdraw(Request $request, string $type, Seller|Reseller $owner): JsonResponse
    {
        $data = $request->validate(['amount' => ['required', 'numeric', 'min:' . self::MINIMUM], 'payout_account_id' => ['required', 'integer']]);
        $withdrawal = DB::transaction(function () use ($type, $owner, $data) {
            $owner->newQuery()->whereKey($owner->id)->lockForUpdate()->firstOrFail();
            $account = $this->accountsFor($type, $owner)->whereKey($data['payout_account_id'])->lockForUpdate()->firstOrFail();
            $existing = $this->withdrawalsFor($type, $owner)->where('status', 'requested')->lockForUpdate()->exists();
            if ($existing) throw ValidationException::withMessages(['amount' => ['You already have a payout request in review.']]);
            $available = $this->balance($type, $owner)['available'];
            if ((float) $data['amount'] > $available) throw ValidationException::withMessages(['amount' => ['Amount exceeds your available balance.']]);
            $withdrawal = PartnerWithdrawal::create($this->ownerKey($type, $owner) + ['partner_payout_account_id' => $account->id, 'amount' => $data['amount']] + $this->accountSnapshot($account));
            $withdrawal->update(['reference' => 'PAY-' . str_pad((string) $withdrawal->id, 5, '0', STR_PAD_LEFT)]);
            return $withdrawal;
        });
        app(\App\Services\ConsoleNotificationService::class)->payout($type, $owner->id, $withdrawal->reference, (float) $withdrawal->amount);
        return response()->json($withdrawal, 201);
    }

    private function payload(string $type, Seller|Reseller $owner): array
    {
        $balance = $this->balance($type, $owner);
        return ['balance' => $balance, 'commission_rate' => (float) $owner->commission_rate,
            'rules' => ['min_amount' => self::MINIMUM, 'hold_days' => $type === 'seller' ? self::HOLD_DAYS : 0],
            'earnings' => $type === 'seller' ? app(\App\Services\SellerPayoutAllocationService::class)->withReferences($owner, $this->earnings($type, $owner)) : $this->earnings($type, $owner),
            'accounts' => $this->accountsFor($type, $owner)->orderBy('id')->get()->map(fn (PartnerPayoutAccount $account) => $this->account($account)),
            'withdrawals' => $this->withdrawalsFor($type, $owner)->with('account')->latest()->get()->map(fn (PartnerWithdrawal $row) => $this->withdrawalRow($row))];
    }

    private function balance(string $type, Seller|Reseller $owner): array
    {
        $earnings = collect($this->earnings($type, $owner));
        $settled = (float) $earnings->where('state', 'settled')->sum('amount');
        $settling = (float) $earnings->where('state', 'settling')->sum('amount');
        $withdrawals = $this->withdrawalsFor($type, $owner)->selectRaw("COALESCE(SUM(CASE WHEN status = 'requested' THEN amount ELSE 0 END), 0) pending, COALESCE(SUM(CASE WHEN status = 'paid' THEN amount ELSE 0 END), 0) paid")->first();
        $pending = (float) $withdrawals->pending; $paid = (float) $withdrawals->paid;
        $net = $settled - $pending - $paid;
        // `owed`: COD a store collected itself outweighs what NEXF holds for it - the store owes NEXF.
        return ['available' => round(max(0, $net), 2), 'owed' => round(max(0, -$net), 2), 'settling' => round($settling, 2), 'pending' => round($pending, 2), 'paid' => round($paid, 2), 'lifetime' => round($settled + $settling, 2)];
    }

    /** GET /admin/sellers/{seller}/payouts - a store's ledger and balance, including what it owes NEXF. */
    public function adminSellerPayouts(Request $request, Seller $seller): JsonResponse
    {
        abort_unless($request->user() instanceof Admin, 403);
        return response()->json($this->payload('seller', $seller));
    }

    private function earnings(string $type, Seller|Reseller $owner): array
    {
        if ($type === 'seller') {
            $rate = fn ($itemRate) => (float) ($itemRate ?? $owner->commission_rate) / 100;
            // One ledger row. `amount`/`state` drive the balance; `ref`/`gross`/`fee`/`net`/
            // `available_on`/`settled` are what the console's Earnings table shows.
            $row = function (string $id, string $kind, ?string $ref, $at, float $gross, float $fee, bool $held, ?string $orderNumber) {
                $availableOn = $held ? $at->copy()->addDays(self::HOLD_DAYS) : $at;
                $net = round($gross - $fee, 2);
                return ['id' => $id, 'kind' => $kind, 'ref' => $ref, 'order_number' => $orderNumber, 'date' => $at->toIso8601String(), 'gross' => round($gross, 2), 'fee' => round($fee, 2), 'net' => $net,
                    'available_on' => $availableOn->toIso8601String(), 'settled' => $availableOn->lte(now()), 'amount' => $net, 'state' => $availableOn->lte(now()) ? 'settled' : 'settling'];
            };
            // Sales: each delivered line, less NEXF's commission, held for the return window.
            $delivered = OrderItem::query()->with('order:id,order_number')->where('seller_id', $owner->id)->where('fulfillment_status', 'delivered')->whereNotNull('delivered_at')->get();
            $changedOrders = \App\Models\Order::query()->whereIn('id', $delivered->pluck('order_id')->unique())
                ->whereHas('storeGroups', fn ($groups) => $groups->whereNotNull('delivery_result'))
                ->with(['storeGroups.items', 'refundParcels'])->get()->keyBy('id');
            $allocations = $changedOrders->map(fn ($order) => app(\App\Services\OrderSaleAllocationService::class)->allocate($order));
            $historicPending = $changedOrders->flatMap(fn ($order) => $order->storeGroups->filter(fn ($group) => $group->historical_delivery_result && $group->delivery_result === 'partial' && $group->collected_amount === null))->keyBy('id');
            $rows = $delivered->map(function (OrderItem $item) use ($row, $rate, $allocations, $historicPending) {
                if ($historic = $historicPending->get($item->store_group_id)) {
                    $originalDate = data_get($historic->historical_payout_snapshot, 'items.'.$item->id);
                    return $originalDate ? $row('item-' . $item->id, 'order', $item->order?->order_number, Carbon::parse($originalDate), (float) $item->line_subtotal, (float) $item->line_subtotal * $rate($item->commission_rate), true, $item->order?->order_number) : null;
                }
                $allocation = $allocations->get($item->order_id);
                if ($allocation && in_array((int) $item->store_group_id, $allocation['pending_groups'], true)) return null;
                $amount = $allocation ? ($allocation['items'][$item->id] ?? 0) / 100 : (float) $item->line_subtotal;
                return $row('item-' . $item->id, 'order', $item->order?->order_number, $item->delivered_at, $amount, $amount * $rate($item->commission_rate), true, $item->order?->order_number);
            })->filter()->values();
            // Parcels the store shipped itself: it keeps the delivery charge, pays its own coupons,
            // and already holds the COD its courier collected - that is settled at once.
            $parcels = OrderStoreGroup::query()->with('order:id,order_number')->where('seller_id', $owner->id)->where('ships_by', 'seller')->whereNotNull('delivered_at')->whereNotIn('status', ['return_pending', 'returned', 'cancelled'])->get();
            foreach ($parcels as $group) {
                $allocation = $allocations->get($group->order_id);
                if ($historic = $historicPending->get($group->id)) {
                    $originalDate = data_get($historic->historical_payout_snapshot, 'parcel_delivered_at');
                    if (! $originalDate) continue;
                    $group->delivered_at = Carbon::parse($originalDate);
                    $allocation = null;
                }
                if ($allocation && in_array((int) $group->id, $allocation['pending_groups'], true)) continue;
                if ($allocation && $group->delivery_result !== null) {
                    $shipping = ($allocation['shipping'][$group->id] ?? 0) / 100;
                    if ($shipping > 0) $rows->push($row('delivery-' . $group->id, 'delivery', $group->number, $group->delivered_at, $shipping, 0, true, $group->order?->order_number));
                    $collected = $group->delivery_result === 'partial' ? (float) $group->collected_amount : (float) $group->cod_amount;
                    if ($collected > 0) $rows->push($row('cod-' . $group->id, 'cod', $group->number, $group->delivered_at, 0, $collected, false, $group->order?->order_number));
                    continue;
                }
                if ((float) $group->shipping_charge > 0 || (float) $group->seller_funded_discount > 0) {
                    $rows->push($row('delivery-' . $group->id, 'delivery', $group->number, $group->delivered_at, (float) $group->shipping_charge, (float) $group->seller_funded_discount, true, $group->order?->order_number));
                }
                if ((float) $group->cod_amount > 0) $rows->push($row('cod-' . $group->id, 'cod', $group->number, $group->delivered_at, 0, (float) $group->cod_amount, false, $group->order?->order_number));
            }
            $notReceived = OrderStoreGroup::query()->with(['order:id,order_number', 'order.refundParcels'])->where('seller_id', $owner->id)->where('ships_by', 'seller')->where('delivery_result', 'not_received')->whereNotNull('delivery_result_at')->get();
            foreach ($notReceived as $group) {
                if ((float) $group->cod_amount > 0 && $group->collected_amount === null) continue;
                $refunded = (float) ($group->order?->refundParcels?->firstWhere('store_group_id', $group->id)?->amount ?? 0);
                $shipping = min(max(0, (float) $group->shipping_charge - (float) $group->collected_amount), max(0, (float) $group->prepaid_amount - $refunded));
                if ($shipping > 0) $rows->push($row('delivery-'.$group->id, 'delivery', $group->number, $group->delivery_result_at, $shipping, 0, true, $group->order?->order_number));
            }
            // Refunds NEXF paid out on the store's returns come back off its earnings.
            $refunds = ReturnRequest::query()->with(['item:id,commission_rate', 'order:id,order_number'])->where('seller_id', $owner->id)->where('status', 'refunded')->where(fn ($query) => $query->where('refund_to', 'balance')->orWhere(fn ($manual) => $manual->where('refund_to', 'original')->where('manual_refund_deductible', true)))->whereNotNull('completed_at')->get();
            foreach ($refunds as $return) {
                $refund = (float) $return->refund_amount;
                $rows->push($row('refund-' . $return->id, 'refund', $return->reference, $return->completed_at, -$refund, -$refund * $rate($return->item?->commission_rate), false, $return->order?->order_number));
            }
            return $rows->sortByDesc('date')->values()->all();
        }
        $months = [];
        for ($month = now()->copy()->startOfMonth()->subMonths(11); $month->lte(now()->copy()->startOfMonth()); $month->addMonth()) {
            $from = $month->copy()->startOfMonth(); $to = $month->copy()->endOfMonth();
            $totals = OrderItem::query()->join('orders', 'orders.id', '=', 'order_items.order_id')->where('orders.reseller_id', $owner->id)->whereBetween('orders.created_at', [$from, $to])->whereIn('orders.status', ['delivered', 'completed'])->selectRaw('COALESCE(SUM(order_items.quantity), 0) units, COALESCE(SUM(order_items.line_subtotal), 0) sales, COALESCE(SUM(order_items.line_subtotal * COALESCE(orders.reseller_commission_rate, ?)/100), 0) commission, COALESCE(MAX(orders.reseller_monthly_target), ?) target', [$owner->commission_rate, $owner->monthly_target])->first();
            $adjustment = app(\App\Services\ResellerSaleAdjustmentService::class)->forPeriod($owner, $from, $to);
            $amount = max(0, (int) $totals->units + $adjustment['units']) >= (int) $totals->target ? round((float) $totals->commission + $adjustment['commission'], 2) : 0;
            if ($amount > 0) $months[] = ['id' => 'month-' . $from->format('Y-m'), 'month' => $from->format('Y-m'), 'amount' => $amount, 'state' => $from->lt(now()->startOfMonth()) ? 'settled' : 'settling'];
        }
        return array_reverse($months);
    }

    private function seller(Request $request): Seller
    {
        abort_if($request->attributes->get('seller_staff'), 403);
        $seller = $request->user(); abort_unless($seller instanceof Seller, 403); return $seller;
    }
    private function reseller(Request $request): Reseller { $reseller = $request->user(); abort_unless($reseller instanceof Reseller, 403); return $reseller; }
    private function owner(Request $request, string $type): Seller|Reseller { return $type === 'seller' ? $this->seller($request) : $this->reseller($request); }
    private function ownerKey(string $type, Seller|Reseller $owner): array { return [$type . '_id' => $owner->id]; }
    private function accountsFor(string $type, Seller|Reseller $owner) { return PartnerPayoutAccount::query()->where($this->ownerKey($type, $owner)); }
    private function withdrawalsFor(string $type, Seller|Reseller $owner) { return PartnerWithdrawal::query()->where($this->ownerKey($type, $owner)); }
    private function account(PartnerPayoutAccount $account): array { return ['id' => (string) $account->id, 'provider' => $account->provider, 'account' => $account->account, 'holder' => $account->holder, 'bank' => $account->bank, 'branch' => $account->branch, 'isSelected' => $account->is_selected]; }
    private function accountSnapshot(PartnerPayoutAccount $account): array { return ['method' => $account->provider, 'account_details' => json_encode(['provider' => $account->provider, 'account' => $account->account, 'holder' => $account->holder, 'bank' => $account->bank, 'branch' => $account->branch], JSON_THROW_ON_ERROR)]; }
    private function withdrawalRow(PartnerWithdrawal $row): array { $data = $row->toArray(); if ($row->method === null && $row->account && $row->created_at && $row->account->updated_at && $row->account->updated_at->lt($row->created_at)) $data = array_merge($data, $this->accountSnapshot($row->account)); return $data; }
    private function adminRow(PartnerWithdrawal $row): array { $payee = $row->seller ?: $row->reseller; return $this->withdrawalRow($row) + ['processed_by' => $row->processedBy?->only(['id', 'name', 'role']), 'payee' => ['name' => $payee?->seller_name ?? $payee?->name, 'email' => $payee?->email, 'phone' => $payee?->phone, 'store_name' => $payee instanceof Seller ? $payee->store_name : null], 'payee_type' => $row->seller_id ? 'seller' : 'reseller']; }
}
