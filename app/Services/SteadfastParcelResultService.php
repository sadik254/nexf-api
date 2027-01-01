<?php

namespace App\Services;

use App\Http\Controllers\OrderController;
use App\Models\CourierWebhookEvent;
use App\Models\Order;
use App\Models\OrderStoreGroup;
use App\Models\Seller;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

class SteadfastParcelResultService
{
    /** Preserve the webhook rules for both live webhooks and checked statuses. */
    public function apply(OrderStoreGroup $group, array $payload, ?CourierWebhookEvent $event = null, ?string $expectedFingerprint = null, ?CarbonImmutable $checkedAt = null): string
    {
        $status = strtolower((string) ($payload['status'] ?? ''));
        return DB::transaction(function () use ($group, $status, $payload, $event, $expectedFingerprint, $checkedAt) {
                if ($event) {
                    $event = CourierWebhookEvent::query()->lockForUpdate()->findOrFail($event->id);
                    if ($event->processed_at) return 'duplicate';
                }
                $order = Order::query()->lockForUpdate()->findOrFail($group->order_id);
                $parcel = OrderStoreGroup::query()->lockForUpdate()->findOrFail($group->id);
                $reportedAt = $checkedAt ?? app(CourierDeliveryResultService::class)->reportedAt($payload['updated_at'] ?? null, $event->created_at);
                if ($expectedFingerprint !== null && ($parcel->status !== 'shipped' || $this->fingerprintLocked($order, $parcel) !== $expectedFingerprint)) return 'changed';
                if ($expectedFingerprint !== null && (($order->refunded_at && $order->refundParcels()->where('store_group_id', $parcel->id)->exists()) || ($parcel->cancelled_by && $parcel->cancelled_by !== 'courier') || (! $parcel->cancelled_by && $order->status === 'cancelled' && $order->cancelled_by !== 'courier'))) return 'protected';
                if ($parcel->courier_event_at && $reportedAt->lt($parcel->courier_event_at)) {
                    if ($event) $event->update(['processing_error' => 'An older courier status was ignored.', 'processed_at' => now()]);
                    return 'stale';
                }
                $lines = $parcel->items()->lockForUpdate()->get();
                $previousCourierStatus = strtolower((string) $parcel->courier_status);
                $parcel->update(['courier_status' => $payload['status'], 'courier_event_at' => $reportedAt]);
                foreach ($lines as $line) {
                    $line->update(['courier_status' => $payload['status'], 'courier_tracking_message' => $payload['tracking_message'] ?? $line->courier_tracking_message, 'courier_updated_at' => $checkedAt ?? now()]);
                }
                // A later courier notification cannot override a human cancellation or a refunded order.
                if (($order->refunded_at && $order->refundParcels()->where('store_group_id', $parcel->id)->exists()) || ($parcel->cancelled_by && $parcel->cancelled_by !== 'courier') || (! $parcel->cancelled_by && $order->status === 'cancelled' && $order->cancelled_by !== 'courier')) {
                    if ($event) $event->update(['processed_at' => now()]);
                    return 'ignored';
                }
                if (! in_array($status, ['partial_delivered', 'cancelled', 'delivered'], true)) {
                    if ($event) $event->update(['processed_at' => now()]);
                    return 'ignored';
                }
                if ($status === 'partial_delivered') {
                    // Steadfast's cod_amount has been observed to differ from actual collection.
                    // Keep an already entered manual result when this notification is repeated.
                    if ($parcel->collected_amount === null || $previousCourierStatus === 'cancelled') {
                        $zeroCod = $parcel->cod_amount !== null && (float) $parcel->cod_amount === 0.0;
                        $result = $zeroCod ? app(\App\Services\CourierDeliveryResultService::class)->classify('partial_delivered', (int) round((float) $parcel->prepaid_amount * 100), 0, (int) round((float) (\App\Models\ShippingMethod::query()->where('is_active', true)->max('charge') ?? 0) * 100)) : 'partial';
                        $parcel->update(['delivery_result' => $result, 'delivery_result_at' => $reportedAt, 'cancelled_at' => $result === 'not_received' ? $reportedAt : null, 'cancelled_by' => $result === 'not_received' ? 'courier' : null, 'collected_amount' => $zeroCod ? 0 : null, 'kept_items' => null]);
                        if ($result === 'not_received') {
                            $parcel->items()->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->update(['fulfillment_status' => 'cancelled', 'delivered_at' => null, 'courier_cancelled' => true]);
                            if (! $order->items()->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->exists()) $order->update(['cancelled_by' => 'courier', 'cancelled_at' => $reportedAt]);
                        } else {
                            $parcel->items()->where(fn ($query) => $query->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->orWhere('courier_cancelled', true))->update(['fulfillment_status' => 'delivered', 'delivered_at' => $checkedAt ?? now(), 'courier_cancelled' => false]);
                            if ($order->cancelled_by === 'courier') $order->update(['cancelled_by' => null, 'cancelled_at' => null]);
                        }
                    }
                } elseif ($status === 'cancelled') {
                    $collected = $parcel->cod_amount !== null && (float) $parcel->cod_amount === 0.0 ? 0 : ($parcel->delivery_result === 'not_received' ? $parcel->collected_amount : null);
                    $amountReset = $collected === null || $parcel->collected_amount === null || (float) $collected !== (float) $parcel->collected_amount;
                    $parcel->update(['delivery_result' => 'not_received', 'delivery_result_at' => $reportedAt, 'cancelled_at' => $reportedAt, 'cancelled_by' => 'courier', 'collected_amount' => $collected, 'kept_items' => $amountReset ? null : $parcel->kept_items]);
                    $parcel->items()->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->update(['fulfillment_status' => 'cancelled', 'delivered_at' => null, 'courier_cancelled' => true]);
                    if (! $order->items()->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->exists()) {
                        $order->update(['cancelled_by' => 'courier', 'cancelled_at' => $checkedAt ?? now()]);
                    }
                } else {
                    $parcel->update(['delivery_result' => null, 'delivery_result_at' => null, 'collected_amount' => null, 'kept_items' => null, 'cancelled_at' => null, 'cancelled_by' => null]);
                    $parcel->items()->where(fn ($query) => $query->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->orWhere('courier_cancelled', true))->update(['fulfillment_status' => 'delivered', 'delivered_at' => $checkedAt ?? now(), 'courier_cancelled' => false]);
                    if ($order->cancelled_by === 'courier') $order->update(['cancelled_by' => null, 'cancelled_at' => null]);
                }
                app(OrderController::class)->refreshOrderStatus($order, ! $parcel->historical_delivery_result);
                if ($event) $event->update(['processed_at' => now()]);
                return 'applied';
        }, 3);
    }

    /** Snapshot the full state that could make a delayed poll unsafe to apply. */
    public function fingerprint(OrderStoreGroup $group): string
    {
        $order = Order::query()->without('couponRedemptions')->findOrFail($group->order_id);
        // Use the same parcel object that will supply the account and CID for
        // the request; reloading here could validate a different consignment.
        return $this->fingerprintState($order, $group, false);
    }

    private function fingerprintLocked(Order $order, OrderStoreGroup $parcel): string
    {
        return $this->fingerprintState($order, $parcel, true);
    }

    private function fingerprintState(Order $order, OrderStoreGroup $parcel, bool $lock): string
    {
        $items = $parcel->items()->orderBy('id');
        $refunds = $order->refundParcels()->orderBy('id');
        if ($lock) { $items->lockForUpdate(); $refunds->lockForUpdate(); }
        $seller = null;
        if ($parcel->ships_by === 'seller') {
            $sellerQuery = Seller::query()->whereKey($parcel->seller_id);
            if ($lock) $sellerQuery->lockForUpdate();
            $seller = $sellerQuery->first(['id', 'steadfast_api_key', 'steadfast_secret_key', 'steadfast_connected_at']);
        }
        return hash('sha256', json_encode([
            $order->getAttributes(), $parcel->getAttributes(),
            $items->get()->map->getAttributes()->all(), $refunds->get()->map->getAttributes()->all(),
            $seller?->getAttributes(),
        ], JSON_THROW_ON_ERROR));
    }
}
