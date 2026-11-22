<?php

namespace App\Services;

use App\Models\OrderMarketingAttribution;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

class MetaConversionsApiService
{
    public function sendDue(): int
    {
        $rows = OrderMarketingAttribution::query()->with(['marketingGroup', 'order'])->where('status', 'pending')->where(fn ($q) => $q->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))->orderBy('id')->limit(100)->get();
        foreach ($rows as $row) {
            $this->send($row);
        }

        return $rows->count();
    }

    private function send(OrderMarketingAttribution $row): void
    {
        $group = $row->marketingGroup;
        $order = $row->order;
        if (! $group?->is_active || ! $group->capi_access_token || ! $order) {
            $row->update(['status' => 'skipped', 'last_error' => 'Marketing group or token is unavailable.']);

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
            $row->update(['status' => 'sent', 'sent_at' => now(), 'attempts' => $row->attempts + 1, 'last_error' => null]);
        } catch (\Throwable $e) {
            $attempts = $row->attempts + 1;
            $delay = min(360, 2 ** min($attempts, 8));
            $row->update(['attempts' => $attempts, 'next_attempt_at' => now()->addMinutes($delay), 'last_error' => mb_strimwidth($e->getMessage(), 0, 2000)]);
            Log::warning('Meta CAPI delivery failed.', ['attribution_id' => $row->id, 'attempts' => $attempts]);
        }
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
