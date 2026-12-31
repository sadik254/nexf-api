<?php

namespace App\Console\Commands;

use App\Http\Controllers\OrderController;
use App\Models\CourierWebhookEvent;
use App\Models\Order;
use App\Models\OrderStoreGroup;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillCourierResults extends Command
{
    protected $signature = 'courier:backfill-results {--apply : Write the reported outcomes} {--invoice= : Limit to one exact courier invoice}';
    protected $description = 'Review or backfill final Steadfast parcel outcomes without guessing collected amounts';

    public function handle(): int
    {
        $latest = [];
        CourierWebhookEvent::query()->where('provider', 'steadfast')->where('notification_type', 'delivery_status')
            ->when($this->option('invoice'), fn ($query, $invoice) => $query->where('invoice', $invoice))
            ->orderByDesc('id')->lazy()->each(function (CourierWebhookEvent $event) use (&$latest): void {
                $key = (string) $event->invoice;
                if ($key === '') { $this->warn("Webhook #{$event->id}: skipped because the invoice is missing."); return; }
                $reportedAt = app(\App\Services\CourierDeliveryResultService::class)->reportedAt($event->payload['updated_at'] ?? null, $event->created_at);
                if (! isset($latest[$key]) || $reportedAt->gt($latest[$key]['reported_at'])) $latest[$key] = ['event' => $event, 'reported_at' => $reportedAt];
            });
        $counts = ['partial' => 0, 'not_received' => 0, 'delivered' => 0, 'skipped' => 0];
        foreach ($latest as $invoice => $latestEvent) {
            $event = $latestEvent['event'];
            $reportedAt = $latestEvent['reported_at'];
            $status = strtolower((string) ($event->payload['status'] ?? ''));
            $group = OrderStoreGroup::query()->where('courier_invoice', $invoice)
                ->where('courier_consignment_id', (string) $event->consignment_id)->first();
            if (! $group || ! in_array($status, ['partial_delivered', 'cancelled', 'delivered'], true)) {
                $this->warn("{$invoice}: skipped because ".(! $group ? 'no matching parcel was found' : "courier status {$status} is not final").'.');
                $counts['skipped']++; continue;
            }
            $current = $group->items()->pluck('fulfillment_status')->unique()->values();
            $expected = $status === 'cancelled' ? 'return_pending' : ($status === 'partial_delivered' ? 'shipped' : 'delivered');
            $this->line("{$invoice}: current ".$current->implode(', ')."; courier {$status}");
            $allowed = $status === 'delivered' ? ['shipped', 'delivered'] : ($status === 'cancelled' ? ['return_pending', 'returned'] : [$expected]);
            if (! $this->option('invoice') && $current->contains(fn ($itemStatus) => ! in_array($itemStatus, $allowed, true))) {
                $this->warn("{$invoice}: skipped because the parcel may have been corrected manually.");
                $counts['skipped']++;
                continue;
            }
            $result = $status === 'cancelled' ? 'not_received' : ($status === 'partial_delivered' ? 'partial' : null);
            if ($status === 'partial_delivered' && $group->cod_amount !== null && (float) $group->cod_amount === 0.0) {
                $result = app(\App\Services\CourierDeliveryResultService::class)->classify($status, (int) round((float) $group->prepaid_amount * 100), 0, (int) round((float) (\App\Models\ShippingMethod::query()->where('is_active', true)->max('charge') ?? 0) * 100));
            }
            $reason = null;
            $eligible = DB::transaction(function () use ($group, $result, $reportedAt, $status, &$reason): bool {
                $order = Order::query()->lockForUpdate()->find($group->order_id);
                $parcel = OrderStoreGroup::query()->lockForUpdate()->find($group->id);
                if (! $order || ! $parcel) $reason = 'the order or parcel no longer exists';
                elseif ($order->refunded_at) $reason = 'the order has a refund';
                elseif ($parcel->delivery_result !== null || ($result === null && $parcel->courier_event_at !== null)) $reason = 'a delivery result is already recorded';
                elseif ($parcel->courier_event_at && $reportedAt->lt($parcel->courier_event_at)) $reason = 'a newer courier update is recorded';
                elseif ($parcel->cancelled_by !== null && $parcel->cancelled_by !== 'courier') $reason = 'the parcel was cancelled by staff, the store, or the customer';
                elseif ($order->cancelled_by !== null && $order->cancelled_by !== 'courier'
                    && ! ($status === 'cancelled' && $order->cancelled_at && $order->cancelled_at->gt($reportedAt))) $reason = 'the order was cancelled before the courier result or its cancellation time is unknown';
                elseif (! $parcel->items()->exists()) $reason = 'the parcel has no items';
                if ($reason !== null) return false;
                if (! $this->option('apply')) return true;
                $payoutSnapshot = $result === 'partial' ? [
                    'items' => $parcel->items()->where('fulfillment_status', 'delivered')->whereNotNull('delivered_at')->pluck('delivered_at', 'id')->all(),
                    'parcel_delivered_at' => $parcel->delivered_at && ! in_array($parcel->status, ['return_pending', 'returned', 'cancelled'], true) ? $parcel->delivered_at->toISOString() : null,
                ] : null;
                $parcel->update(['courier_status' => $status, 'delivery_result' => $result, 'delivery_result_at' => $result === null ? null : $reportedAt, 'courier_event_at' => $reportedAt, 'historical_delivery_result' => true,
                    'historical_payout_snapshot' => $payoutSnapshot,
                    'collected_amount' => $result !== null && $parcel->cod_amount !== null && (float) $parcel->cod_amount === 0.0 ? 0 : null, 'kept_items' => null, 'cancelled_at' => $result === 'not_received' ? $reportedAt : null,
                    'cancelled_by' => $result === 'not_received' ? 'courier' : null]);
                $parcel->items()->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->update($result === 'not_received'
                    ? ['fulfillment_status' => 'cancelled', 'delivered_at' => null, 'courier_cancelled' => true]
                    : ['fulfillment_status' => 'delivered', 'delivered_at' => $reportedAt]);
                if ($result === 'not_received' && ! $order->items()->whereNotIn('fulfillment_status', ['cancelled', 'returned'])->exists()) {
                    $order->update(['cancelled_by' => 'courier', 'cancelled_at' => $reportedAt]);
                }
                app(OrderController::class)->refreshOrderStatus($order, false);
                return true;
            }, 3);
            if ($eligible) $this->line("{$invoice}: ".($result ?? 'delivered').($result === 'partial' ? ' (amount requires manual entry)' : ''));
            else $this->warn("{$invoice}: skipped because {$reason}.");
            $counts[$eligible ? ($result ?? 'delivered') : 'skipped']++;
        }
        $this->line(($this->option('apply') ? 'Applied' : 'Dry run').': '.json_encode($counts));
        $this->line('Partial amounts are left empty and must be entered from the merchant panel.');
        return self::SUCCESS;
    }
}
