<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\AnalyticsEvent;
use App\Models\Seller;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AnalyticsController extends Controller
{
    public function track(Request $request): JsonResponse
    {
        $data = $request->validate([
            'session_id' => ['required', 'string', 'max:100'], 'visitor_id' => ['nullable', 'string', 'max:100'],
            'seller_id' => ['nullable', 'integer', 'exists:sellers,id'], 'store_type' => ['nullable', Rule::in(['house'])], 'event' => ['required', Rule::in(AnalyticsEvent::EVENTS)],
            'page' => ['nullable', 'string', 'max:500'], 'channel' => ['nullable', 'string', 'max:80'],
            'referrer' => ['nullable', 'string', 'max:500'], 'device' => ['nullable', 'string', 'max:40'], 'location' => ['nullable', 'string', 'max:120'],
        ]);
        $location = trim((string) ($data['location'] ?? ''));
        AnalyticsEvent::create(array_merge($data, [
            'location' => $location !== '' ? $location : $this->locationFromRequest($request),
            'ip' => $request->ip(),
        ]));
        return response()->json(['ok' => true], 201);
    }

    public function admin(Request $request): JsonResponse
    {
        $data = $request->validate(['seller_id' => ['nullable', 'integer', 'exists:sellers,id'], 'store' => ['nullable', Rule::in(['all', 'house'])], 'from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        return response()->json($this->summary($data, $data['seller_id'] ?? null, ($data['store'] ?? 'all') === 'house'));
    }

    public function seller(Request $request): JsonResponse
    {
        $seller = $request->user(); abort_unless($seller instanceof Seller, 403);
        $data = $request->validate(['from' => ['nullable', 'date'], 'to' => ['nullable', 'date', 'after_or_equal:from']]);
        return response()->json($this->summary($data, $seller->id, false));
    }

    private function summary(array $data, ?int $sellerId, bool $house): array
    {
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'], 'Asia/Dhaka')->startOfDay() : CarbonImmutable::now('Asia/Dhaka')->subDays(29)->startOfDay();
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'], 'Asia/Dhaka')->endOfDay() : CarbonImmutable::now('Asia/Dhaka')->endOfDay();
        $rows = $this->scopedEvents($sellerId, $house)->whereBetween('created_at', [$from->utc(), $to->utc()])->get();
        $sessions = $rows->pluck('session_id')->unique()->count();
        $orders = $rows->where('event', 'order_completed')->pluck('session_id')->unique()->count();
        $funnel = collect(['page_view' => 'Sessions', 'product_view' => 'Product views', 'add_to_cart' => 'Added to cart', 'checkout_started' => 'Checkout', 'order_completed' => 'Orders'])->map(fn ($label, $event) => [
            'label' => $label,
            'value' => $event === 'page_view' ? $sessions : $rows->whereIn('event', $event === 'add_to_cart' ? ['add_to_cart', 'checkout_started'] : [$event])->pluck('session_id')->unique()->count(),
        ])->values();
        $breakdown = fn (string $field) => $rows->filter(fn ($row) => filled($row->{$field}))->groupBy($field)->map(fn ($group, $name) => ['name' => $name, 'value' => $group->pluck('session_id')->unique()->count()])->sortByDesc('value')->values();
        $returning = $rows->filter(fn ($row) => $row->visitor_id)->groupBy('visitor_id')->filter(fn ($group) => $group->pluck('session_id')->unique()->count() > 1)->count();
        $visitors = $rows->filter(fn ($row) => filled($row->visitor_id))->pluck('visitor_id')->unique()->count();
        $storeScoped = $sellerId !== null || $house;
        return ['period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()], 'sessions' => $sessions,
            'session_metric' => $storeScoped ? 'store_engaged_sessions' : 'site_sessions',
            'session_label' => $storeScoped ? 'Store visits' : 'Site sessions',
            'orders' => $orders,
            'conversion' => $sessions ? round($orders / $sessions * 100, 2) : 0, 'returning_customers' => $returning, 'visitors' => $visitors,
            'trends' => $this->trends($sellerId, $house, $from, $to, $rows),
            'funnel' => $funnel, 'channels' => $breakdown('channel'), 'devices' => $breakdown('device'), 'locations' => $breakdown('location'), 'referrers' => $breakdown('referrer')];
    }

    private function scopedEvents(?int $sellerId, bool $house): \Illuminate\Database\Eloquent\Builder
    {
        $events = AnalyticsEvent::query()->when($sellerId !== null, fn ($query) => $query->where('seller_id', $sellerId));
        if ($house) {
            $events->where(function ($query): void {
                // Keep historic house product/conversion traffic, but not general site page views.
                $query->where('store_type', 'house')->orWhere(function ($legacy): void {
                    $legacy->whereNull('store_type')->whereNull('seller_id')
                        ->whereIn('event', ['product_view', 'add_to_cart', 'checkout_started', 'order_completed']);
                });
            });
        }

        return $events;
    }

    /** Daily traffic lines, including visitors who had already visited before this selected range. */
    private function trends(?int $sellerId, bool $house, CarbonImmutable $from, CarbonImmutable $to, \Illuminate\Support\Collection $rows): array
    {
        $daily = $rows->groupBy(fn (AnalyticsEvent $event) => $event->created_at->copy()->timezone('Asia/Dhaka')->toDateString());
        $prior = $this->scopedEvents($sellerId, $house)->where('created_at', '<', $from->utc())
            ->whereNotNull('visitor_id')->get(['visitor_id', 'session_id']);
        $sessionsByVisitor = [];
        foreach ($prior as $event) $sessionsByVisitor[$event->visitor_id][$event->session_id] = true;

        $trends = ['sessions' => [], 'conversion' => [], 'returning' => []];
        for ($day = $from; $day <= $to; $day = $day->addDay()) {
            $dayRows = $daily->get($day->toDateString(), collect());
            foreach ($dayRows->filter(fn (AnalyticsEvent $event) => filled($event->visitor_id)) as $event) {
                $sessionsByVisitor[$event->visitor_id][$event->session_id] = true;
            }
            $daySessions = $dayRows->pluck('session_id')->unique()->count();
            $dayOrders = $dayRows->where('event', 'order_completed')->pluck('session_id')->unique()->count();
            $dayVisitors = $dayRows->filter(fn (AnalyticsEvent $event) => filled($event->visitor_id))->pluck('visitor_id')->unique();
            $returning = $dayVisitors->filter(fn (string $visitor) => count($sessionsByVisitor[$visitor] ?? []) > 1)->count();
            $label = $day->format('M j');
            $trends['sessions'][] = ['label' => $label, 'value' => $daySessions];
            $trends['conversion'][] = ['label' => $label, 'value' => $daySessions ? round($dayOrders / $daySessions * 100, 2) : 0];
            $trends['returning'][] = ['label' => $label, 'value' => $dayVisitors->isNotEmpty() ? round($returning / $dayVisitors->count() * 100, 2) : 0];
        }

        return $trends;
    }

    private function locationFromRequest(Request $request): ?string
    {
        // Cloudflare sends CF-IPCity as URL-encoded text. The extra names make
        // local/proxied deployments work with their equivalent geo headers.
        foreach (['CF-IPCity', 'X-Geo-City', 'X-Vercel-IP-City', 'X-Appengine-City'] as $header) {
            $value = trim(rawurldecode((string) $request->header($header, '')));
            if ($value !== '') return mb_substr($value, 0, 120);
        }
        $country = trim((string) $request->header('CF-IPCountry', ''));
        return $country !== '' && $country !== 'XX' ? mb_substr($country, 0, 120) : null;
    }
}
