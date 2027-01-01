<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\Order;
use App\Models\OrderStoreGroup;
use App\Models\ShippingMethod;
use App\Models\Seller;
use App\Services\AuditLogService;
use App\Services\CourierDeliveryResultService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ManualDeliveryResultController extends Controller
{
    public function update(Request $request, Order $order, OrderStoreGroup $group): JsonResponse
    {
        $actor = $request->user();
        $isSeller = $actor instanceof Seller;
        abort_unless($isSeller || ($actor instanceof Admin && in_array($actor->role, ['admin', 'super_admin'], true)), 403);
        abort_if((int) $group->order_id !== (int) $order->id, 404);
        if ($isSeller) abort_unless($group->ships_by === 'seller' && (int) $group->seller_id === (int) $actor->id, 404);
        $data = $request->validate(['collected_amount' => ['required', 'numeric', 'decimal:0,2', 'min:0', 'max:9999999999.99']]);

        $updated = DB::transaction(function () use ($order, $group, $data, $request, $actor, $isSeller) {
            $lockedOrder = Order::query()->lockForUpdate()->findOrFail($order->id);
            $parcel = OrderStoreGroup::query()->where('order_id', $lockedOrder->id)->lockForUpdate()->findOrFail($group->id);
            $previousAmount = $parcel->collected_amount;
            $previousKept = $parcel->kept_items;
            $courierStatus = strtolower((string) $parcel->courier_status);
            if ($isSeller) {
                abort_unless($parcel->ships_by === 'seller' && (int) $parcel->seller_id === (int) $actor->id, 404);
                if ($previousAmount !== null && ($courierStatus !== 'partial_delivered' || $previousKept !== null)) throw ValidationException::withMessages(['collected_amount' => ['The collected amount has already been saved. Contact NEXF to correct it.']]);
            }
            if (! in_array($courierStatus, ['partial_delivered', 'cancelled'], true) || ! in_array($parcel->delivery_result, ['partial', 'not_received'], true)) {
                throw ValidationException::withMessages(['collected_amount' => ['This parcel has not been reported as partially delivered or cancelled by the courier.']]);
            }
            if (($parcel->cancelled_by !== null && $parcel->cancelled_by !== 'courier') || ($parcel->cancelled_by === null && $lockedOrder->status === 'cancelled' && $lockedOrder->cancelled_by !== 'courier')) {
                throw ValidationException::withMessages(['collected_amount' => ['This parcel was cancelled by staff or the customer.']]);
            }
            $highestCharge = (float) (ShippingMethod::query()->where('is_active', true)->max('charge') ?? 0);
            $amount = round((float) $data['collected_amount'], 2);
            if ($amount > (float) $parcel->cod_amount) {
                throw ValidationException::withMessages(['collected_amount' => ['The collected amount cannot exceed the parcel’s cash on delivery amount.']]);
            }
            $kept = $previousKept;
            if ($courierStatus === 'partial_delivered') {
                $answer = validator($request->all(), ['kept_items' => ['required', 'boolean']], ['kept_items.required' => 'Pick Yes or No.', 'kept_items.boolean' => 'Pick Yes or No.'])->validate();
                $kept = filter_var($answer['kept_items'], FILTER_VALIDATE_BOOLEAN);
            }
            $result = $courierStatus === 'partial_delivered' ? ($kept ? 'partial' : 'not_received') : app(CourierDeliveryResultService::class)->classify($courierStatus, (int) round((float) $parcel->prepaid_amount * 100), (int) round($amount * 100), (int) round($highestCharge * 100));
            if ($lockedOrder->refunded_at && $lockedOrder->refundParcels()->where('store_group_id', $parcel->id)->exists() && $parcel->delivery_result !== $result) {
                throw ValidationException::withMessages(['status' => ['Clear the refund before changing the order status.']]);
            }
            [$actorType, $actorId] = app(\App\Services\ConsoleActorService::class)->current($request);
            $parcel->manualCollection = true;
            $parcel->update(['collected_amount' => $amount, 'collected_by_type' => $actorType, 'collected_by_id' => $actorId, 'collected_at' => now(), 'kept_items' => $kept, 'delivery_result' => $result, 'delivery_result_at' => $parcel->delivery_result_at ?? now(), 'cancelled_at' => $result === 'not_received' ? ($parcel->cancelled_at ?? $parcel->delivery_result_at ?? now()) : null, 'cancelled_by' => $result === 'not_received' ? 'courier' : null]);
            if ($result === 'not_received') {
                $parcel->items()->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->update(['fulfillment_status' => 'cancelled', 'delivered_at' => null, 'courier_cancelled' => true]);
            } else {
                $parcel->items()->where(fn ($items) => $items->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->orWhere('courier_cancelled', true))
                    ->get()->each(fn ($item) => $item->update(['fulfillment_status' => 'delivered', 'delivered_at' => $item->delivered_at ?? $parcel->delivery_result_at ?? now(), 'courier_cancelled' => false]));
            }
            if ($result !== 'not_received' && $lockedOrder->cancelled_by === 'courier') $lockedOrder->update(['cancelled_by' => null, 'cancelled_at' => null]);
            if ($result === 'not_received' && ! $lockedOrder->items()->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->exists()) $lockedOrder->update(['cancelled_by' => 'courier', 'cancelled_at' => $lockedOrder->cancelled_at ?? $parcel->delivery_result_at ?? now()]);
            app(OrderController::class)->refreshOrderStatus($lockedOrder, ! $parcel->historical_delivery_result);
            $updated = $lockedOrder->fresh()->load(['items', 'storeGroups']);
            app(\App\Services\OrderSalePresentationService::class)->attach(collect([$updated]));
            $changes = [['label' => 'Collected amount', 'from' => $previousAmount === null ? null : '৳'.number_format((float) $previousAmount, 2), 'to' => '৳'.number_format((float) $data['collected_amount'], 2)]];
            if ($courierStatus === 'partial_delivered' && $kept !== $previousKept) $changes[] = ['label' => 'Customer kept a product', 'from' => $previousKept === null ? null : ($previousKept ? 'Yes' : 'No'), 'to' => $kept ? 'Yes' : 'No'];
            app(AuditLogService::class)->record($request, 'orders.manage', 'order.delivery_result_updated', $updated, $changes);
            return $isSeller ? app(OrderController::class)->showSeller($request, $updated)->getData(true) : $updated;
        }, 3);
        return response()->json(['order' => $updated]);
    }

}
