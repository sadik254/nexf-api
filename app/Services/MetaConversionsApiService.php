<?php

namespace App\Services;

use App\Models\OrderMarketingAttribution;
use App\Models\OrderMarketingDelivery;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MetaConversionsApiService
{
    public function sendDue(): int
    {
        $rows = OrderMarketingDelivery::query()->with(['attribution.marketingGroup', 'attribution.order'])
            ->where('platform', 'meta')->where('status', 'pending')
            ->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
            ->orderBy('id')->limit(100)->get();
        foreach ($rows as $row) {
            $this->send($row);
        }

        return $rows->count();
    }

    private function send(OrderMarketingDelivery $delivery): void
    {
        $row = $delivery->attribution;
        if (! $row) {
            return;
        }
        $group = $row->marketingGroup;
        $order = $row->order;
        if (! $group?->is_active || ! $group->capi_access_token || ! $row->pixel_id || ! $order) {
            $this->skip($delivery, 'Marketing group, Meta Pixel, or token is unavailable.');

            return;
        }
        $context = $row->browser_context ?? [];
        $user = array_filter(['em' => $this->hash($order->shipping_email), 'ph' => $this->hashPhone($order->shipping_phone), 'client_ip_address' => $context['client_ip_address'] ?? null, 'client_user_agent' => $context['client_user_agent'] ?? null, 'fbp' => $context['fbp'] ?? null, 'fbc' => $context['fbc'] ?? null]);
        $event = ['event_name' => 'Purchase', 'event_time' => $row->created_at->timestamp, 'event_id' => $row->event_id, 'action_source' => 'website', 'event_source_url' => $context['event_source_url'] ?? config('app.url'), 'user_data' => $user, 'custom_data' => ['currency' => $row->currency, 'value' => (float) $row->value, 'content_type' => 'product', 'contents' => $row->contents ?? [], 'order_id' => $order->order_number]];
        try {
            $response = Http::timeout(15)->post("https://graph.facebook.com/v22.0/{$row->pixel_id}/events", ['data' => [$event], 'access_token' => $group->capi_access_token]);
            if (! $response->successful()) {
                throw new \RuntimeException($response->body());
            }
            $delivery->update(['status' => 'sent', 'sent_at' => now(), 'attempts' => $delivery->attempts + 1, 'last_error' => null, 'next_attempt_at' => null]);
            $this->refreshAttribution($row);
        } catch (\Throwable $e) {
            $attempts = $delivery->attempts + 1;
            $delay = min(360, 2 ** min($attempts, 8));
            $delivery->update(['attempts' => $attempts, 'next_attempt_at' => now()->addMinutes($delay), 'last_error' => mb_strimwidth($e->getMessage(), 0, 2000)]);
            $this->refreshAttribution($row);
            Log::warning('Meta CAPI delivery failed.', ['attribution_id' => $row->id, 'attempts' => $attempts]);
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
        $value = preg_replace('/\D+/', '', (string) $value);
        if ($value === '') {
            return null;
        } if (str_starts_with($value, '0')) {
            $value = '880'.substr($value, 1);
        }

        return hash('sha256', $value);
    }
}
