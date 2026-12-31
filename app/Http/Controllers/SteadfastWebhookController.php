<?php
namespace App\Http\Controllers;

use App\Models\CourierWebhookEvent;
use App\Models\OrderItem;
use App\Models\Order;
use App\Models\OrderStoreGroup;
use App\Models\Seller;
use App\Services\InventoryService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;

class SteadfastWebhookController extends Controller
{
    public function __construct(private InventoryService $inventory) {}

    public function handle(Request $request): JsonResponse
    {
        $expected = (string) (config('services.steadfast.webhook_token') ?: config('services.steadfast.api_key'));
        $provided = preg_replace('/^Bearer\s+/i', '', (string) $request->header('Authorization'));
        // NEXF's own account, or a store's own Steadfast account (its token from Store settings).
        $store = $provided !== '' && ($expected === '' || !hash_equals($expected, $provided))
            ? Seller::query()->whereNotNull('steadfast_connected_at')->where('steadfast_webhook_token', $provided)->first()
            : null;
        if (!$store && ($expected === '' || $provided === '' || !hash_equals($expected, $provided))) {
            // Steadfast application-log output intentionally disabled after integration.
            // Log::warning('Steadfast webhook rejected', ['ip' => $request->ip(), 'reason' => 'unauthorized']);
            return response()->json(['status' => 'error', 'message' => 'Unauthorized webhook.'], 401);
        }

        $payload = $request->json()->all();
        $validator = Validator::make($payload, [
            'notification_type' => ['required', 'in:delivery_status,tracking_update'],
            'consignment_id' => ['required'], 'invoice' => ['required', 'string'],
            'tracking_message' => ['nullable', 'string'], 'status' => ['required_if:notification_type,delivery_status', 'string'],
        ]);
        if ($validator->fails()) {
            // Steadfast application-log output intentionally disabled after integration.
            // Log::warning('Steadfast webhook rejected', ['ip' => $request->ip(), 'reason' => 'invalid_payload', 'payload' => $payload, 'errors' => $validator->errors()->toArray()]);
            return response()->json(['status' => 'error', 'message' => 'Invalid webhook payload.', 'errors' => $validator->errors()], 422);
        }

        // Durable webhook records remain in courier_webhook_events; application-log
        // output is intentionally disabled after integration.
        // Log::info('Steadfast webhook received', ['ip' => $request->ip(), 'payload' => $payload]);

        $hash = hash('sha256', $request->getContent());
        $event = CourierWebhookEvent::firstOrCreate(['event_hash' => $hash], [
            'provider' => 'steadfast', 'notification_type' => $payload['notification_type'],
            'consignment_id' => (string) $payload['consignment_id'], 'invoice' => $payload['invoice'], 'payload' => $payload,
        ]);
        if ($event->processed_at) {
            // Log::info('Steadfast webhook ignored', ['event_id' => $event->id, 'reason' => 'duplicate']);
            return response()->json(['status' => 'success', 'message' => 'Webhook already processed.']);
        }

        // A parcel is a store group; parcels booked before sub-orders are a single line.
        // A store's token only reaches that store's own parcels.
        $group = OrderStoreGroup::query()
            ->where(fn ($q) => $q->where('courier_consignment_id', (string) $payload['consignment_id'])->orWhere('courier_invoice', $payload['invoice']))
            ->when($store, fn ($q) => $q->where('seller_id', $store->id)->where('ships_by', 'seller'), fn ($q) => $q->where('ships_by', 'nexf'))
            ->first();
        $items = $group
            ? $group->items()->get()
            // Parcels booked one line at a time before sub-orders (`…-ITEM-…` invoices) are found by line.
            : ($store ? collect() : OrderItem::query()
                ->where(fn ($q) => $q->where('courier_consignment_id', (string) $payload['consignment_id'])->orWhere('courier_invoice', $payload['invoice']))
                ->where(fn ($q) => $q->whereNull('store_group_id')->orWhere('courier_invoice', 'like', '%-ITEM-%')->orWhereHas('storeGroup', fn ($g) => $g->whereNull('courier_consignment_id')))
                ->limit(1)->get());
        $item = $items->first();
        if (!$item) {
            $event->update([
                'processing_error' => 'No matching local consignment; event ignored.',
                'processed_at' => now(),
            ]);

            // Log::warning('Steadfast webhook ignored', ['event_id' => $event->id, 'reason' => 'no_matching_consignment']);

            return response()->json([
                'status' => 'success',
                'message' => 'Webhook received successfully.',
            ]);
        }

        $status = strtolower((string) ($payload['status'] ?? ''));
        if ($group && $payload['notification_type'] === 'delivery_status') {
            DB::transaction(function () use ($group, $status, $payload, $event) {
                $event = CourierWebhookEvent::query()->lockForUpdate()->findOrFail($event->id);
                if ($event->processed_at) return;
                $order = Order::query()->lockForUpdate()->findOrFail($group->order_id);
                $parcel = OrderStoreGroup::query()->lockForUpdate()->findOrFail($group->id);
                $reportedAt = app(\App\Services\CourierDeliveryResultService::class)->reportedAt($payload['updated_at'] ?? null, $event->created_at);
                if ($parcel->courier_event_at && $reportedAt->lt($parcel->courier_event_at)) {
                    $event->update(['processing_error' => 'An older courier status was ignored.', 'processed_at' => now()]);
                    return;
                }
                $lines = $parcel->items()->lockForUpdate()->get();
                $previousCourierStatus = strtolower((string) $parcel->courier_status);
                $parcel->update(['courier_status' => $payload['status'], 'courier_event_at' => $reportedAt]);
                foreach ($lines as $line) {
                    $line->update(['courier_status' => $payload['status'], 'courier_tracking_message' => $payload['tracking_message'] ?? $line->courier_tracking_message, 'courier_updated_at' => now()]);
                }
                // A later courier notification cannot override a human cancellation or a refunded order.
                if (($order->refunded_at && $order->refundParcels()->where('store_group_id', $parcel->id)->exists()) || ($parcel->cancelled_by && $parcel->cancelled_by !== 'courier') || (! $parcel->cancelled_by && $order->status === 'cancelled' && $order->cancelled_by !== 'courier')) {
                    $event->update(['processed_at' => now()]);
                    return;
                }
                if (! in_array($status, ['partial_delivered', 'cancelled', 'delivered'], true)) {
                    $event->update(['processed_at' => now()]);
                    return;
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
                            $parcel->items()->where(fn ($query) => $query->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->orWhere('courier_cancelled', true))->update(['fulfillment_status' => 'delivered', 'delivered_at' => now(), 'courier_cancelled' => false]);
                            if ($order->cancelled_by === 'courier') $order->update(['cancelled_by' => null, 'cancelled_at' => null]);
                        }
                    }
                } elseif ($status === 'cancelled') {
                    $collected = $parcel->cod_amount !== null && (float) $parcel->cod_amount === 0.0 ? 0 : ($parcel->delivery_result === 'not_received' ? $parcel->collected_amount : null);
                    $amountReset = $collected === null || $parcel->collected_amount === null || (float) $collected !== (float) $parcel->collected_amount;
                    $parcel->update(['delivery_result' => 'not_received', 'delivery_result_at' => $reportedAt, 'cancelled_at' => $reportedAt, 'cancelled_by' => 'courier', 'collected_amount' => $collected, 'kept_items' => $amountReset ? null : $parcel->kept_items]);
                    $parcel->items()->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->update(['fulfillment_status' => 'cancelled', 'delivered_at' => null, 'courier_cancelled' => true]);
                    if (! $order->items()->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->exists()) {
                        $order->update(['cancelled_by' => 'courier', 'cancelled_at' => now()]);
                    }
                } else {
                    $parcel->update(['delivery_result' => null, 'delivery_result_at' => null, 'collected_amount' => null, 'kept_items' => null, 'cancelled_at' => null, 'cancelled_by' => null]);
                    $parcel->items()->where(fn ($query) => $query->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->orWhere('courier_cancelled', true))->update(['fulfillment_status' => 'delivered', 'delivered_at' => now(), 'courier_cancelled' => false]);
                    if ($order->cancelled_by === 'courier') $order->update(['cancelled_by' => null, 'cancelled_at' => null]);
                }
                app(OrderController::class)->refreshOrderStatus($order, ! $parcel->historical_delivery_result);
                $event->update(['processed_at' => now()]);
            }, 3);
            return response()->json(['status' => 'success', 'message' => 'Webhook received successfully.']);
        }
        $group?->update(['courier_status' => $payload['status'] ?? $group->courier_status]);
        foreach ($items as $line) {
            $line->update(['courier_status' => $payload['status'] ?? $line->courier_status, 'courier_tracking_message' => $payload['tracking_message'] ?? $line->courier_tracking_message, 'courier_updated_at' => now()]);
            if ($payload['notification_type'] === 'delivery_status' && $status === 'delivered' && !in_array($line->fulfillment_status, ['returned', 'cancelled'], true)) {
                $line->update(['fulfillment_status' => 'delivered', 'delivered_at' => now()]);
            } elseif ($payload['notification_type'] === 'delivery_status' && $status === 'cancelled' && !in_array($line->fulfillment_status, ['returned', 'cancelled'], true)) {
                $line->update(['fulfillment_status' => 'return_pending']);
            }
        }
        app(OrderController::class)->refreshOrderStatus($item->order);
        $event->update(['processed_at' => now()]);
        // Log::info('Steadfast webhook processed', ['event_id' => $event->id, 'order_item_id' => $item->id, 'fulfillment_status' => $item->fresh()->fulfillment_status]);
        return response()->json(['status' => 'success', 'message' => 'Webhook received successfully.']);
    }
}
