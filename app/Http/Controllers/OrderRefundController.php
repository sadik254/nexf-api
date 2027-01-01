<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\CustomerWalletTransaction;
use App\Models\Order;
use App\Models\ReturnRequest;
use App\Services\AuditLogService;
use App\Services\OrderRefundAmounts;
use App\Services\OrderRefundLedger;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class OrderRefundController extends Controller
{
    public function save(Request $request, Order $order): JsonResponse
    {
        $this->authorizeOrder($request, $order);
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0', 'max:9999999999.99'],
            'method' => ['sometimes', 'nullable', Rule::in(['bkash', 'nagad', 'rocket', 'upay', 'bank'])],
            'number' => ['sometimes', 'nullable', 'string', 'max:100'],
            'reference' => ['sometimes', 'nullable', 'string', 'max:255'],
            'parcels' => ['sometimes', 'array', 'min:1'],
            'parcels.*.group_id' => ['required', 'integer', 'distinct'],
            'parcels.*.amount' => ['required', 'numeric', 'decimal:0,2', 'gt:0'],
        ]);
        $updated = DB::transaction(function () use ($order, $data, $request) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $accountRefund = $locked->refund_requires_manual === false;
            if ($locked->refunded_at && $locked->refunded_to !== ($accountRefund ? 'balance' : 'manual')) {
                throw ValidationException::withMessages(['amount' => ['Clear the existing refund before changing its destination.']]);
            }
            if (! $accountRefund && (empty($data['method']) || empty($data['number']))) {
                throw ValidationException::withMessages(['method' => ['Enter the manual refund method and account number.']]);
            }
            if ($locked->customer_id) Customer::query()->whereKey($locked->customer_id)->lockForUpdate()->firstOrFail();
            $manualPaid = $locked->payment_received_at || $locked->payment_status === 'paid' ? (float) ($locked->paid_amount ?? 0) : 0.0;
            $prepaid = (float) ($locked->wallet_amount ?? 0) + $manualPaid;
            $returnRefunds = (float) ReturnRequest::query()->where('order_id', $locked->id)->where('status', 'refunded')->sum('refund_amount');
            $credits = CustomerWalletTransaction::query()->where('order_id', $locked->id)->where('kind', 'cancellation_credit')->where('type', 'credit')->sum('amount');
            $reversals = CustomerWalletTransaction::query()->where('order_id', $locked->id)->where('kind', 'cancellation_reversal')->where('type', 'debit')->sum('amount');
            $amountPaisa = (int) round((float) $data['amount'] * 100);
            $groups = $locked->storeGroups()->lockForUpdate()->get()->filter(fn ($group) => in_array($group->delivery_result, ['partial', 'not_received'], true) || $group->status === 'cancelled')->keyBy('id');
            $parts = $data['parcels'] ?? null;
            if ($parts === null && $groups->count() === 1) $parts = [['group_id' => $groups->keys()->first(), 'amount' => $data['amount']]];
            if ($parts === null && $groups->count() > 1) {
                $existingParts = $locked->refundParcels()->get();
                if ((int) round((float) $existingParts->sum('amount') * 100) === $amountPaisa) $parts = $existingParts->map(fn ($part) => ['group_id' => $part->store_group_id, 'amount' => $part->amount])->all();
                else throw ValidationException::withMessages(['parcels' => ['Choose the affected parcels and the amount for each.']]);
            }
            if ($parts !== null) {
                $sum = 0;
                foreach ($parts as $part) {
                    if (! $groups->has((int) $part['group_id'])) throw ValidationException::withMessages(['parcels' => ['Choose only affected parcels belonging to this order.']]);
                    $sum += (int) round((float) $part['amount'] * 100);
                }
                if ($sum !== $amountPaisa) throw ValidationException::withMessages(['parcels' => ['The parcel amounts must add up to the refund amount.']]);
            }
            $remaining = app(OrderRefundAmounts::class)->remaining((int) round($prepaid * 100), (int) round(max(0, (float) $credits - (float) $reversals) * 100), (int) round($returnRefunds * 100));
            if ($amountPaisa > $remaining) throw ValidationException::withMessages(['amount' => ['The amount exceeds what is left to refund.']]);
            $oldAmount = $locked->refunded_amount;
            $oldDestination = $locked->refunded_at ? ($locked->refunded_number ?? 'NEXF Balance') : null;
            if ($accountRefund) {
                $withdrawablePaid = (float) ($locked->wallet_withdrawable_amount ?? 0) + $manualPaid;
                $withdrawableReturns = (float) CustomerWalletTransaction::query()->where('order_id', $locked->id)
                    ->whereIn('kind', ['refund', 'cancellation_credit', 'cancellation_reversal'])->where('bucket', 'withdrawable')
                    ->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) AS amount")->value('amount');
                $split = app(OrderRefundAmounts::class)->split($amountPaisa, (int) round($withdrawablePaid * 100), (int) round($withdrawableReturns * 100));
                app(OrderRefundLedger::class)->set($locked, $split['reward'], $split['withdrawable']);
            }
            $locked->refunded_by_admin_id = $request->user()->id;
            $locked->update(['refunded_at' => $locked->refunded_at ?? now(), 'refunded_amount' => $amountPaisa / 100, 'refunded_to' => $accountRefund ? 'balance' : 'manual', 'refunded_method' => $accountRefund ? null : $data['method'], 'refunded_number' => $accountRefund ? null : $data['number'], 'refunded_reference' => $accountRefund ? null : ($data['reference'] ?? null)]);
            $locked->refundParcels()->delete();
            foreach ($parts ?? [] as $part) $locked->refundParcels()->create(['store_group_id' => $part['group_id'], 'amount' => $part['amount']]);
            if (! $locked->storeGroups()->where('historical_delivery_result', true)->exists()) app(\App\Services\WalletRewardService::class)->reconcileCashback($locked);
            $updated = $locked->fresh()->load(['items', 'storeGroups']);
            $updated->setAttribute('refund_parcels', $locked->refundParcels()->get(['store_group_id', 'amount'])->map(fn ($part) => ['group_id' => $part->store_group_id, 'amount' => (float) $part->amount])->all());
            app(\App\Services\OrderSalePresentationService::class)->attach(collect([$updated]));
            app(AuditLogService::class)->record($request, 'orders.manage', 'order.refunded', $updated, [['label' => 'Refund amount', 'from' => $oldAmount, 'to' => $updated->refunded_amount], ['label' => 'Refund destination', 'from' => $oldDestination, 'to' => $updated->refunded_number ?? 'NEXF Balance']]);
            return $updated;
        }, 3);
        return response()->json(['order' => $updated]);
    }

    public function destroy(Request $request, Order $order): JsonResponse
    {
        $this->authorizeOrder($request, $order);
        $updated = DB::transaction(function () use ($order, $request) {
            $locked = Order::query()->lockForUpdate()->findOrFail($order->id);
            $oldAmount = $locked->refunded_amount;
            $oldDestination = $locked->refunded_at ? ($locked->refunded_number ?? 'NEXF Balance') : null;
            if ($locked->refunded_to === 'balance' && $locked->customer_id) {
                Customer::query()->whereKey($locked->customer_id)->lockForUpdate()->firstOrFail();
                app(OrderRefundLedger::class)->set($locked, 0, 0);
            }
            $locked->refunded_by_admin_id = null;
            $locked->update(['refunded_at' => null, 'refunded_amount' => null, 'refunded_to' => null, 'refunded_method' => null, 'refunded_number' => null, 'refunded_reference' => null]);
            $locked->refundParcels()->delete();
            if (! $locked->storeGroups()->where('historical_delivery_result', true)->exists()) app(\App\Services\WalletRewardService::class)->reconcileCashback($locked);
            $updated = $locked->fresh()->load(['items', 'storeGroups']);
            $updated->setAttribute('refund_parcels', []);
            app(\App\Services\OrderSalePresentationService::class)->attach(collect([$updated]));
            app(AuditLogService::class)->record($request, 'orders.manage', 'order.refund_deleted', $updated, [['label' => 'Refund amount', 'from' => $oldAmount, 'to' => null], ['label' => 'Refund destination', 'from' => $oldDestination, 'to' => null]]);
            return $updated;
        }, 3);
        return response()->json(['order' => $updated]);
    }

    private function authorizeOrder(Request $request, Order $order): void
    {
        $actor = $request->user();
        abort_unless($actor instanceof Admin, 403);
        abort_if($actor->isModerator() && (int) $order->created_by_admin_id !== (int) $actor->id, 404);
        abort_if($actor->isHouseStaff() && ! $order->storeGroups()->where('ships_by', 'nexf')->exists(), 404);
    }
}
