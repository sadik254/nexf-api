<?php

namespace App\Services;

use App\Models\MarketingGroup;
use App\Models\Order;
use App\Models\OrderMarketingAttribution;
use App\Models\OrderMarketingDelivery;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/** Freezes each marketing group's own order value after checkout. */
class MarketingAttributionService
{
    public function createForOrder(Order $order, Request $request, array $marketing = []): Collection
    {
        if (! ($marketing['consent'] ?? false)) {
            return collect();
        }
        $groups = MarketingGroup::query()->with('sellers:id')->where('is_active', true)
            ->where(fn ($query) => $query->whereNotNull('pixel_id')->orWhereNotNull('tiktok_pixel_id')->orWhereNotNull('google_ads_id'))
            ->get();
        if ($groups->isEmpty()) {
            return collect();
        }
        $order->loadMissing('items', 'storeGroups.items');
        $sellerGroups = [];
        foreach ($groups as $group) {
            foreach ($group->sellers as $seller) {
                $sellerGroups[(int) $seller->id] = $group;
            }
        }
        $houseGroup = $groups->first(fn (MarketingGroup $group) => $group->includes_house);
        $byGroup = [];
        foreach ($order->items as $item) {
            $group = $item->seller_id === null ? $houseGroup : ($sellerGroups[(int) $item->seller_id] ?? null);
            if (! $group) {
                continue;
            }
            $byGroup[$group->id]['group'] = $group;
            $byGroup[$group->id]['items'][] = $item;
        }
        $context = $this->browserContext($request, $marketing);
        $eventIds = (array) ($marketing['event_ids'] ?? []);

        return collect($byGroup)->map(function (array $entry, int $groupId) use ($order, $eventIds, $context) {
            /** @var MarketingGroup $group */ $group = $entry['group'];
            $items = collect($entry['items']);
            $subtotal = round($items->sum(fn ($item) => (float) $item->line_subtotal), 2);
            $delivery = 0.0;
            $discount = 0.0;
            foreach ($order->storeGroups as $parcel) {
                $parcelItems = $parcel->items;
                $parcelSubtotal = (float) $parcelItems->sum(fn ($i) => (float) $i->line_subtotal);
                if ($parcelSubtotal <= 0) {
                    continue;
                }
                $partSubtotal = (float) $parcelItems->filter(fn ($i) => $this->belongsToGroup($i->seller_id, $group))->sum(fn ($i) => (float) $i->line_subtotal);
                if ($partSubtotal <= 0) {
                    continue;
                }
                $ratio = $partSubtotal / $parcelSubtotal;
                $delivery += round((float) $parcel->shipping_charge * $ratio, 2);
                $discount += round((float) $parcel->discount_share * $ratio, 2);
            }
            $value = round(max(0, $subtotal + $delivery - $discount), 2);
            $contents = $items->map(fn ($item) => ['id' => (string) $item->product_id, 'quantity' => (int) $item->quantity, 'item_price' => (float) $item->unit_selling_price])->values()->all();
            $eventId = $eventIds[(string) $groupId] ?? "purchase:{$order->order_number}:{$groupId}";
            $attribution = OrderMarketingAttribution::updateOrCreate(
                ['order_id' => $order->id, 'marketing_group_id' => $groupId],
                ['marketing_group_name' => $group->name, 'pixel_id' => $group->pixel_id, 'event_id' => $eventId, 'value' => $value, 'currency' => 'BDT', 'contents' => $contents, 'browser_context' => $context],
            );
            $this->createDeliveries($attribution, $group);

            return $this->publicShape($attribution);
        })->values();
    }

    public function publicShape(OrderMarketingAttribution $row): array
    {
        return ['group_id' => $row->marketing_group_id, 'pixel_id' => $row->pixel_id, 'event_id' => $row->event_id, 'value' => (float) $row->value, 'currency' => $row->currency, 'contents' => $row->contents ?? []];
    }

    private function belongsToGroup(?int $sellerId, MarketingGroup $group): bool
    {
        return $sellerId === null ? $group->includes_house : $group->sellers->contains('id', $sellerId);
    }

    private function browserContext(Request $request, array $marketing): array
    {
        return array_filter([
            'fbp' => isset($marketing['fbp']) ? trim((string) $marketing['fbp']) : null,
            'fbc' => isset($marketing['fbc']) ? trim((string) $marketing['fbc']) : null,
            'ttp' => isset($marketing['ttp']) ? trim((string) $marketing['ttp']) : null,
            'ttclid' => isset($marketing['ttclid']) ? trim((string) $marketing['ttclid']) : null,
            'event_source_url' => isset($marketing['event_source_url']) ? trim((string) $marketing['event_source_url']) : null,
            'client_ip_address' => $request->ip(),
            'client_user_agent' => Str::limit((string) $request->userAgent(), 1000, ''),
        ]);
    }

    private function createDeliveries(OrderMarketingAttribution $attribution, MarketingGroup $group): void
    {
        $platforms = [];
        if (filled($group->pixel_id) && filled($group->capi_access_token)) {
            $platforms[] = 'meta';
        }
        if (filled($group->tiktok_pixel_id) && filled($group->tiktok_access_token)) {
            $platforms[] = 'tiktok';
        }

        foreach ($platforms as $platform) {
            OrderMarketingDelivery::firstOrCreate([
                'order_marketing_attribution_id' => $attribution->id,
                'platform' => $platform,
            ], [
                'status' => 'pending',
                'next_attempt_at' => now(),
            ]);
        }

        $attribution->update([
            'status' => $platforms === [] ? 'browser_only' : 'pending',
            'next_attempt_at' => $platforms === [] ? null : now(),
        ]);
    }
}
