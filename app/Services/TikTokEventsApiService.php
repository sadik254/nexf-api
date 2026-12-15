<?php

namespace App\Services;

use App\Models\OrderMarketingAttribution;
use App\Models\OrderMarketingDelivery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class TikTokEventsApiService
{
    public function sendDue(): int
    {
        $deliveries = OrderMarketingDelivery::query()->with(['attribution.marketingGroup', 'attribution.order'])
            ->where('platform', 'tiktok')->where('status', 'pending')
            ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')->limit(100)->get();

        foreach ($deliveries as $delivery) {
            $this->send($delivery);
        }

        return $deliveries->count();
    }

    private function send(OrderMarketingDelivery $delivery): void
    {
        $attribution = $delivery->attribution;
        if (! $attribution) {
            return;
        }
        $group = $attribution->marketingGroup;
        $order = $attribution->order;
        if (! $group?->is_active || ! $group->tiktok_pixel_id || ! $group->tiktok_access_token || ! $order) {
            $this->skip($delivery, 'Marketing group, TikTok Pixel, or token is unavailable.');

            return;
        }

        $context = $attribution->browser_context ?? [];
        $user = array_filter([
            'email' => $this->hash($order->shipping_email),
            'phone' => $this->hashPhone($order->shipping_phone),
            'ttp' => $context['ttp'] ?? null,
            'ttclid' => $context['ttclid'] ?? null,
            'ip' => $context['client_ip_address'] ?? null,
            'user_agent' => $context['client_user_agent'] ?? null,
        ]);
        $event = [
            'event' => 'CompletePayment',
            'event_time' => $attribution->created_at->timestamp,
            'event_id' => $attribution->event_id,
            'user' => $user,
            'page' => ['url' => $context['event_source_url'] ?? config('app.url')],
            'properties' => [
                'currency' => $attribution->currency,
                'value' => (float) $attribution->value,
                'order_id' => $order->order_number,
                'contents' => collect($attribution->contents ?? [])->map(fn (array $item) => [
                    'content_id' => (string) ($item['id'] ?? ''),
                    'content_type' => 'product',
                    'quantity' => (int) ($item['quantity'] ?? 0),
                    'price' => (float) ($item['item_price'] ?? 0),
                ])->values()->all(),
            ],
        ];

        try {
            $response = Http::timeout(15)->withHeaders(['Access-Token' => $group->tiktok_access_token])
                ->post('https://business-api.tiktok.com/open_api/v1.3/event/track/', [
                    'event_source' => 'web',
                    'event_source_id' => $group->tiktok_pixel_id,
                    'data' => [$event],
                ]);
            if (! $response->successful() || (int) $response->json('code', -1) !== 0) {
                throw new \RuntimeException($response->body());
            }
            $delivery->update(['status' => 'sent', 'sent_at' => now(), 'attempts' => $delivery->attempts + 1, 'last_error' => null, 'next_attempt_at' => null]);
            $this->refreshAttribution($attribution);
        } catch (\Throwable $exception) {
            $attempts = $delivery->attempts + 1;
            $delay = min(360, 2 ** min($attempts, 8));
            $delivery->update(['attempts' => $attempts, 'next_attempt_at' => now()->addMinutes($delay), 'last_error' => mb_strimwidth($exception->getMessage(), 0, 2000)]);
            $this->refreshAttribution($attribution);
            Log::warning('TikTok Events API delivery failed.', ['attribution_id' => $attribution->id, 'attempts' => $attempts]);
        }
    }

    private function skip(OrderMarketingDelivery $delivery, string $error): void
    {
        $delivery->update(['status' => 'skipped', 'next_attempt_at' => null, 'last_error' => $error]);
        $this->refreshAttribution($delivery->attribution);
    }

    private function refreshAttribution(?OrderMarketingAttribution $attribution): void
    {
        if (! $attribution) {
            return;
        }
        $deliveries = $attribution->deliveries()->get();
        $pending = $deliveries->where('status', 'pending');
        $sent = $deliveries->where('status', 'sent');
        $attribution->update([
            'status' => $pending->isNotEmpty() ? 'pending' : ($sent->isNotEmpty() ? 'sent' : 'skipped'),
            'attempts' => (int) $deliveries->sum('attempts'),
            'next_attempt_at' => $pending->min('next_attempt_at'),
            'sent_at' => $sent->max('sent_at'),
            'last_error' => $pending->sortByDesc('updated_at')->first()?->last_error,
        ]);
    }

    private function hash(?string $value): ?string
    {
        $value = strtolower(trim((string) $value));

        return $value === '' ? null : hash('sha256', $value);
    }

    private function hashPhone(?string $value): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $value);
        if ($digits === '') {
            return null;
        }
        if (str_starts_with($digits, '0')) {
            $digits = '880'.substr($digits, 1);
        }

        return hash('sha256', '+'.$digits);
    }
}
