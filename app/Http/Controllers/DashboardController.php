<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Models\Product;
use App\Models\Review;
use App\Models\ReturnRequest;
use App\Models\Seller;
use App\Models\Store;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DashboardController extends Controller
{
    private array $partialOrderCache = [];

    /** @return \Illuminate\Support\Collection<int, array{order: Order, allocation: array}> */
    private function partialOrders(CarbonImmutable $from, CarbonImmutable $to): \Illuminate\Support\Collection
    {
        $key = $from->utc()->toIso8601String().'|'.$to->utc()->toIso8601String();
        if (! isset($this->partialOrderCache[$key])) {
            $this->partialOrderCache[$key] = Order::query()->placedBetween($from->utc(), $to->utc())
                ->where('status', '!=', 'cancelled')->whereHas('storeGroups', fn ($groups) => $groups->whereNotNull('delivery_result'))
                ->with(['items.product:id,category_id', 'storeGroups.items', 'refundParcels'])->get()->map(fn (Order $order) => [
                    'order' => $order,
                    'allocation' => app(\App\Services\OrderSaleAllocationService::class)->allocate($order),
                ]);
        }
        return $this->partialOrderCache[$key];
    }

    private function saleDelta(array $entry, ?Seller $seller = null, bool $houseOnly = false): float
    {
        $order = $entry['order'];
        $allocation = $entry['allocation'];
        if ($seller && $order->isHeldFromSeller()) return 0.0;
        if (! $seller && ! $houseOnly) {
            return $allocation['total'] / 100 - (float) $order->total;
        }
        $items = $order->items->filter(fn ($item) => $houseOnly ? $item->seller_id === null : (int) $item->seller_id === (int) $seller->id);
        return $items->sum(fn ($item) => ($allocation['items'][$item->id] ?? 0) / 100 - (float) $item->line_subtotal);
    }

    private function profitDelta(array $entry, ?Seller $seller = null, bool $houseOnly = false): float
    {
        if ($seller && $entry['order']->isHeldFromSeller()) return 0.0;
        return $entry['order']->items->filter(fn ($item) => $houseOnly ? $item->seller_id === null : (! $seller || (int) $item->seller_id === (int) $seller->id))
            ->sum(function ($item) use ($entry): float {
                $sale = ($entry['allocation']['items'][$item->id] ?? 0) / 100;
                $cost = (float) $item->line_subtotal > 0 ? (float) $item->line_cost * $sale / (float) $item->line_subtotal : 0;
                return $sale - $cost - (float) $item->line_profit;
            });
    }
    /** @var array<string, string> Bangladesh district name => division. */
    private const DISTRICT_DIVISIONS = [
        'bagerhat' => 'Khulna', 'bandarban' => 'Chattogram', 'barguna' => 'Barishal', 'barishal' => 'Barishal', 'barisal' => 'Barishal',
        'bhola' => 'Barishal', 'bogura' => 'Rajshahi', 'bogra' => 'Rajshahi', 'brahmanbaria' => 'Chattogram', 'chandpur' => 'Chattogram',
        'chapainawabganj' => 'Rajshahi', 'chattogram' => 'Chattogram', 'chittagong' => 'Chattogram', 'chuadanga' => 'Khulna', 'comilla' => 'Chattogram',
        'cumilla' => 'Chattogram', "cox's bazar" => 'Chattogram', 'coxs bazar' => 'Chattogram', 'dhaka' => 'Dhaka', 'dinajpur' => 'Rangpur',
        'faridpur' => 'Dhaka', 'feni' => 'Chattogram', 'gaibandha' => 'Rangpur', 'gazipur' => 'Dhaka', 'gopalganj' => 'Dhaka',
        'habiganj' => 'Sylhet', 'jamalpur' => 'Mymensingh', 'jashore' => 'Khulna', 'jessore' => 'Khulna', 'jhalokati' => 'Barishal', 'jhalokathi' => 'Barishal',
        'jhenaidah' => 'Khulna', 'joypurhat' => 'Rajshahi', 'khagrachhari' => 'Chattogram', 'khulna' => 'Khulna', 'kishoreganj' => 'Dhaka',
        'kurigram' => 'Rangpur', 'kushtia' => 'Khulna', 'lakshmipur' => 'Chattogram', 'lalmonirhat' => 'Rangpur', 'madaripur' => 'Dhaka',
        'magura' => 'Khulna', 'manikganj' => 'Dhaka', 'meherpur' => 'Khulna', 'moulvibazar' => 'Sylhet', 'munshiganj' => 'Dhaka',
        'mymensingh' => 'Mymensingh', 'naogaon' => 'Rajshahi', 'narail' => 'Khulna', 'narayanganj' => 'Dhaka', 'narsingdi' => 'Dhaka',
        'natore' => 'Rajshahi', 'netrokona' => 'Mymensingh', 'nilphamari' => 'Rangpur', 'noakhali' => 'Chattogram', 'pabna' => 'Rajshahi',
        'panchagarh' => 'Rangpur', 'patuakhali' => 'Barishal', 'pirojpur' => 'Barishal', 'rajbari' => 'Dhaka', 'rajshahi' => 'Rajshahi',
        'rangamati' => 'Chattogram', 'rangpur' => 'Rangpur', 'satkhira' => 'Khulna', 'shariatpur' => 'Dhaka', 'sherpur' => 'Mymensingh',
        'sirajganj' => 'Rajshahi', 'sunamganj' => 'Sylhet', 'sylhet' => 'Sylhet', 'tangail' => 'Dhaka', 'thakurgaon' => 'Rangpur',
    ];
    public function admin(Request $request): JsonResponse
    {
        $this->partialOrderCache = [];
        abort_unless($request->user() instanceof Admin, 403);
        $data = $request->validate([
            'seller_id' => ['sometimes', 'nullable', 'integer', 'exists:sellers,id'],
            'store' => ['sometimes', 'string', 'in:house'],
        ]);
        abort_if(isset($data['seller_id']) && isset($data['store']), 422, 'Choose either a seller or the house store.');
        $seller = isset($data['seller_id']) ? Seller::findOrFail($data['seller_id']) : null;
        [$from, $to, $previousFrom, $previousTo] = $this->period($request);
        if (($data['store'] ?? null) === 'house') {
            return response()->json($this->redactProfit($this->housePayload($from, $to, $previousFrom, $previousTo), $request));
        }
        return response()->json($this->redactProfit($this->payload($seller, $from, $to, $previousFrom, $previousTo), $request));
    }

    public function seller(Request $request): JsonResponse
    {
        $this->partialOrderCache = [];
        $seller = $request->user();
        abort_unless($seller instanceof Seller, 403);
        [$from, $to, $previousFrom, $previousTo] = $this->period($request);
        return response()->json($this->redactProfit($this->payload($seller, $from, $to, $previousFrom, $previousTo), $request));
    }

    private function period(Request $request): array
    {
        $data = $request->validate([
            'from' => ['sometimes', 'date_format:Y-m-d'],
            'to' => ['sometimes', 'date_format:Y-m-d', 'after_or_equal:from'],
        ]);
        $to = isset($data['to']) ? CarbonImmutable::parse($data['to'], 'Asia/Dhaka')->endOfDay() : CarbonImmutable::now('Asia/Dhaka')->endOfDay();
        $from = isset($data['from']) ? CarbonImmutable::parse($data['from'], 'Asia/Dhaka')->startOfDay() : $to->startOfMonth();
        abort_if($from->diffInDays($to) > 366, 422, 'Dashboard date range cannot exceed 367 days.');
        $days = $from->diffInDays($to) + 1;
        return [$from, $to, $from->subDays($days), $from->subDay()->endOfDay()];
    }

    private function redactProfit(array $payload, Request $request): array
    {
        if (! app(\App\Services\CostVisibilityService::class)->mustHide($request)) return $payload;
        array_walk_recursive($payload, function (&$value, $key): void {
            if ($key === 'profit') $value = null;
        });
        return $payload;
    }

    private function payload(?Seller $seller, CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $previousFrom, CarbonImmutable $previousTo, bool $houseOnly = false): array
    {
        $orders = $this->orders($seller)->when($houseOnly, fn ($q) => $q->whereHas('items', fn ($items) => $items->whereNull('seller_id')))->placedBetween($from->utc(), $to->utc());
        $previousOrders = $this->orders($seller)->when($houseOnly, fn ($q) => $q->whereHas('items', fn ($items) => $items->whereNull('seller_id')))->placedBetween($previousFrom->utc(), $previousTo->utc());
        $revenue = $this->revenue($seller, $from, $to);
        $previousRevenue = $this->revenue($seller, $previousFrom, $previousTo);
        $orderCount = (clone $orders)->count();
        $previousOrderCount = (clone $previousOrders)->count();
        $productQuery = Product::query()->when($seller, fn (Builder $q) => $q->where('seller_id', $seller->id));
        $productsCreated = (clone $productQuery)->whereBetween('created_at', [$from->utc(), $to->utc()])->count();
        $previousProductsCreated = (clone $productQuery)->whereBetween('created_at', [$previousFrom->utc(), $previousTo->utc()])->count();
        $newCustomers = $seller ? null : Customer::whereBetween('created_at', [$from->utc(), $to->utc()])->count();
        $previousNewCustomers = $seller ? null : Customer::whereBetween('created_at', [$previousFrom->utc(), $previousTo->utc()])->count();
        $reviewQuery = Review::query()->where('status', 'approved')->whereHas('product', fn (Builder $q) => $seller ? $q->where('seller_id', $seller->id) : $q->whereNull('seller_id'));

        [$salesByDivision, $salesByDistrict] = $this->salesByLocation($seller, $from, $to, $houseOnly);

        return [
            'period' => ['from' => $from->toDateString(), 'to' => $to->toDateString()],
            'stats' => [
                'revenue' => round($revenue, 2),
                'revenue_change' => $this->change($revenue, $previousRevenue),
                'orders' => $orderCount,
                'orders_change' => $this->change($orderCount, $previousOrderCount),
                'average_order_value' => $orderCount ? round($revenue / $orderCount, 2) : 0,
                'products' => (clone $productQuery)->count(),
                'products_change' => $this->change($productsCreated, $previousProductsCreated),
                'customers' => $seller ? null : Customer::count(),
                'customers_change' => $seller ? null : $this->change($newCustomers ?? 0, $previousNewCustomers ?? 0),
                'new_customers' => $newCustomers,
                'units_sold' => (int) $this->items($seller)->whereHas('order', fn (Builder $q) => $q->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled'))->sum('quantity'),
                'average_rating' => $seller ? round((float) $reviewQuery->avg('rating'), 1) : null,
                'review_count' => $seller ? $reviewQuery->count() : null,
            ],
            'sales_trend' => $this->trend($seller, $from->startOfMonth()->subMonths(7), $to),
            'metric_trends' => $this->metricTrends($seller, $from, $to),
            'order_pipeline' => $this->pipeline($seller, $from, $to, $houseOnly),
            'top_products' => $this->topProducts($seller, $from, $to, $houseOnly),
            'top_sellers' => $seller ? [] : $this->topSellers($from, $to),
            'sales_breakdown' => $this->salesBreakdown($seller, $from, $to, $houseOnly),
            'top_categories' => $this->topCategories($seller, $from, $to, $houseOnly),
            'sales_by_division' => $salesByDivision,
            'sales_by_district' => $salesByDistrict,
            'recent_orders' => $this->recentOrders($seller),
            'inventory_alerts' => $this->inventoryAlerts($productQuery),
        ];
    }

    /** NEXF Lifestyle's card is house lines only, never the whole marketplace. */
    private function housePayload(CarbonImmutable $from, CarbonImmutable $to, CarbonImmutable $previousFrom, CarbonImmutable $previousTo): array
    {
        // Keep the full dashboard contract for the console, but replace the
        // store-card measurements with the actual house-store scope.
        $payload = $this->payload(null, $from, $to, $previousFrom, $previousTo, true);
        $items = fn (CarbonImmutable $start, CarbonImmutable $end) => OrderItem::query()
            ->whereNull('seller_id')
            ->whereHas('order', fn (Builder $order) => $order->placedBetween($start->utc(), $end->utc())->where('status', '!=', 'cancelled'));
        $revenue = (float) $items($from, $to)->sum('line_subtotal') + $this->partialOrders($from, $to)->sum(fn ($entry) => $this->saleDelta($entry, null, true));
        $previousRevenue = (float) $items($previousFrom, $previousTo)->sum('line_subtotal') + $this->partialOrders($previousFrom, $previousTo)->sum(fn ($entry) => $this->saleDelta($entry, null, true));
        $payload['stats']['revenue'] = round($revenue, 2);
        $payload['stats']['average_order_value'] = $payload['stats']['orders'] ? round($revenue / $payload['stats']['orders'], 2) : 0;
        $payload['stats']['revenue_change'] = $this->change($revenue, $previousRevenue);
        $payload['stats']['units_sold'] = (int) $items($from, $to)->sum('quantity');
        $payload['sales_trend'] = $this->houseTrend($from->startOfMonth()->subMonths(7), $to);
        $payload['metric_trends'] = $this->metricTrends(null, $from, $to, true);
        return $payload;
    }

    private function houseTrend(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $items = OrderItem::query()->whereNull('seller_id')
            ->whereHas('order', fn (Builder $order) => $order->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled'))
            ->with('order:id,created_at,placed_at')->get();
        $daily = $items->groupBy(fn (OrderItem $item) => ($item->order->placed_at ?? $item->order->created_at)->copy()->timezone('Asia/Dhaka')->toDateString())
            ->map(fn ($rows) => round((float) $rows->sum('line_subtotal'), 2));
        foreach ($this->partialOrders($from, $to) as $entry) {
            $date = ($entry['order']->placed_at ?? $entry['order']->created_at)->copy()->timezone('Asia/Dhaka')->toDateString();
            $daily[$date] = ($daily[$date] ?? 0) + $this->saleDelta($entry, null, true);
        }
        $span = $from->diffInDays($to);
        $monthly = $span > 62;
        $points = [];
        for ($cursor = $from; $cursor <= $to; $cursor = $monthly ? $cursor->addMonth()->startOfMonth() : $cursor->addDay()) {
            $key = $cursor->toDateString();
            $value = $monthly ? $daily->filter(fn ($amount, $date) => str_starts_with($date, $cursor->format('Y-m')))->sum() : ($daily[$key] ?? 0);
            $points[] = ['label' => $monthly ? $cursor->format('M') : ($span <= 14 ? $cursor->format('D') : $cursor->format('M j')), 'value' => round((float) $value, 2)];
        }
        return $points;
    }

    private function orders(?Seller $seller): Builder
    {
        return Order::query()->when($seller, fn (Builder $q) => $q->visibleToSeller()->whereHas('items', fn (Builder $items) => $items->where('seller_id', $seller->id)));
    }

    private function items(?Seller $seller): Builder
    {
        return OrderItem::query()->when($seller, fn (Builder $q) => $q->where('order_items.seller_id', $seller->id)->whereHas('order', fn (Builder $orders) => $orders->visibleToSeller()));
    }

    private function revenue(?Seller $seller, CarbonImmutable $from, CarbonImmutable $to): float
    {
        $baseline = ! $seller ? (float) Order::placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled')->sum('total')
            : (float) OrderItem::where('seller_id', $seller->id)->whereHas('order', fn (Builder $q) => $q->visibleToSeller()->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled'))->sum('line_subtotal');
        return $baseline + $this->partialOrders($from, $to)->sum(fn ($entry) => $this->saleDelta($entry, $seller));
    }

    private function change(float|int $current, float|int $previous): ?float
    {
        if ((float) $previous === 0.0) return (float) $current === 0.0 ? 0 : null;
        return round((($current - $previous) / $previous) * 100, 1);
    }

    private function trend(?Seller $seller, CarbonImmutable $from, CarbonImmutable $to): array
    {
        $items = $seller
            ? OrderItem::where('seller_id', $seller->id)->whereHas('order', fn (Builder $q) => $q->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled'))->with('order:id,created_at,placed_at')->get()
            : Order::placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled')->get(['created_at', 'placed_at', 'total']);
        $daily = $items->groupBy(fn ($row) => ($seller ? ($row->order->placed_at ?? $row->order->created_at) : ($row->placed_at ?? $row->created_at))->copy()->timezone('Asia/Dhaka')->toDateString())
            ->map(fn ($rows) => round((float) $rows->sum($seller ? 'line_subtotal' : 'total'), 2));
        foreach ($this->partialOrders($from, $to) as $entry) {
            $date = ($entry['order']->placed_at ?? $entry['order']->created_at)->copy()->timezone('Asia/Dhaka')->toDateString();
            $daily[$date] = ($daily[$date] ?? 0) + $this->saleDelta($entry, $seller);
        }
        $span = $from->diffInDays($to);
        $step = $span > 62 ? 'month' : 'day';
        $points = [];
        for ($cursor = $from; $cursor <= $to; $cursor = $step === 'month' ? $cursor->addMonth()->startOfMonth() : $cursor->addDay()) {
            if ($step === 'month') {
                $key = $cursor->format('Y-m');
                $value = $daily->filter(fn ($v, $date) => str_starts_with($date, $key))->sum();
                $label = $cursor->format('M');
            } else {
                $value = $daily[$cursor->toDateString()] ?? 0;
                $label = $span <= 14 ? $cursor->format('D') : $cursor->format('M j');
            }
            $points[] = ['label' => $label, 'value' => round((float) $value, 2)];
        }
        return $points;
    }

    private function metricTrends(?Seller $seller, CarbonImmutable $from, CarbonImmutable $to, bool $houseOnly = false): array
    {
        $monthly = $from->diffInDays($to) > 62;
        $bucket = fn ($date) => CarbonImmutable::parse($date)->timezone('Asia/Dhaka')->format($monthly ? 'Y-m' : 'Y-m-d');
        $orders = $this->orders($seller)->when($houseOnly, fn ($query) => $query->whereHas('items', fn ($items) => $items->whereNull('seller_id')))->placedBetween($from->utc(), $to->utc())
            ->get(['id', 'created_at', 'placed_at', 'total', 'status']);
        $items = $this->items($seller)->when($houseOnly, fn ($query) => $query->whereNull('order_items.seller_id'))->whereHas('order', fn (Builder $q) => $q
            ->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled'))
            ->with('order:id,created_at,placed_at')->get(['id', 'order_id', 'quantity', 'line_subtotal', 'line_profit']);
        $customerRows = $seller
            ? Review::query()->where('status', 'approved')->whereBetween('created_at', [$from->utc(), $to->utc()])
                ->whereHas('product', fn (Builder $q) => $q->where('seller_id', $seller->id))->get(['id', 'created_at'])
            : Customer::query()->whereBetween('created_at', [$from->utc(), $to->utc()])->get(['id', 'created_at']);

        $orderBuckets = $orders->groupBy(fn ($order) => $bucket($order->placed_at ?? $order->created_at));
        $itemBuckets = $items->groupBy(fn ($item) => $bucket($item->order->placed_at ?? $item->order->created_at));
        $adjustmentBuckets = $this->partialOrders($from, $to)->groupBy(fn ($entry) => $bucket($entry['order']->placed_at ?? $entry['order']->created_at));
        $customerBuckets = $customerRows->groupBy(fn ($row) => $bucket($row->created_at));
        $result = ['sales' => [], 'profit' => [], 'orders' => [], 'units' => [], 'average' => [], 'customers' => []];
        for ($cursor = $from; $cursor <= $to; $cursor = $monthly ? $cursor->addMonth()->startOfMonth() : $cursor->addDay()) {
            $key = $bucket($cursor);
            $label = $monthly ? $cursor->format('M Y') : ($from->diffInDays($to) <= 14 ? $cursor->format('M j') : $cursor->format('M j'));
            $periodOrders = $orderBuckets->get($key, collect());
            $periodItems = $itemBuckets->get($key, collect());
            $adjustments = $adjustmentBuckets->get($key, collect());
            $count = $periodOrders->count();
            $sales = ($seller || $houseOnly) ? (float) $periodItems->sum('line_subtotal') : (float) $periodOrders->where('status', '!=', 'cancelled')->sum('total');
            $sales += $adjustments->sum(fn ($entry) => $this->saleDelta($entry, $seller, $houseOnly));
            $values = [
                'sales' => round($sales, 2),
                'profit' => round((float) $periodItems->sum('line_profit') + $adjustments->sum(fn ($entry) => $this->profitDelta($entry, $seller, $houseOnly)), 2),
                'orders' => $count,
                'units' => (int) $periodItems->sum('quantity'),
                'average' => $count ? round($sales / $count, 2) : 0,
                'customers' => $customerBuckets->get($key, collect())->count(),
            ];
            foreach ($values as $metric => $value) {
                $result[$metric][] = ['label' => $label, 'value' => $value];
            }
        }
        return $result;
    }

    private function pipeline(?Seller $seller, CarbonImmutable $from, CarbonImmutable $to, bool $houseOnly = false): array
    {
        $statuses = ['pending', 'confirmed', 'packed', 'shipped', 'delivered', 'completed', 'cancelled'];
        $counts = $this->orders($seller)->when($houseOnly, fn ($q) => $q->whereHas('items', fn ($items) => $items->whereNull('seller_id')))->placedBetween($from->utc(), $to->utc())->select('status')->get()->countBy('status');
        return collect($statuses)->map(fn ($status) => ['status' => $status, 'label' => ucfirst($status), 'value' => (int) ($counts[$status] ?? 0)])->values()->all();
    }

    private function topProducts(?Seller $seller, CarbonImmutable $from, CarbonImmutable $to, bool $houseOnly = false): array
    {
        $rows = $this->items($seller)->when($houseOnly, fn ($q) => $q->whereNull('order_items.seller_id'))->whereHas('order', fn (Builder $q) => $q->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled'))
            ->leftJoin('products', 'products.id', '=', 'order_items.product_id')
            ->selectRaw('order_items.product_id, order_items.product_name, COALESCE(products.slug, order_items.product_slug) as product_slug, order_items.product_thumbnail, sum(order_items.quantity) as units_sold, sum(order_items.line_subtotal) as revenue')
            ->groupBy('order_items.product_id', 'order_items.product_name', 'order_items.product_slug', 'products.slug', 'order_items.product_thumbnail')->orderByDesc('units_sold')->limit(5)->get()->map(fn ($row) => [
                'product_id' => $row->product_id, 'name' => $row->product_name, 'slug' => $row->product_slug,
                'thumbnail' => $row->product_thumbnail, 'units_sold' => (int) $row->units_sold, 'revenue' => (float) $row->revenue,
            ])->all();
        foreach ($this->partialOrders($from, $to) as $entry) {
            if ($seller && $entry['order']->isHeldFromSeller()) continue;
            foreach ($entry['order']->items as $item) {
                if (($houseOnly && $item->seller_id !== null) || ($seller && (int) $item->seller_id !== (int) $seller->id)) continue;
                foreach ($rows as &$row) {
                    if (($row['product_id'] === null && $item->product_id === null || $row['product_id'] !== null && $item->product_id !== null && (int) $row['product_id'] === (int) $item->product_id) && $row['name'] === $item->product_name && $row['thumbnail'] === $item->product_thumbnail) {
                        $row['revenue'] += ($entry['allocation']['items'][$item->id] ?? 0) / 100 - (float) $item->line_subtotal;
                        break;
                    }
                }
                unset($row);
            }
        }
        foreach ($rows as &$row) $row['revenue'] = round($row['revenue'], 2);
        unset($row);
        return $rows;
    }

    private function topSellers(CarbonImmutable $from, CarbonImmutable $to): array
    {
        $items = OrderItem::query()->whereHas('order', fn (Builder $q) => $q->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled'));
        $total = (float) (clone $items)->sum('line_subtotal');
        $house = Store::primary();

        $rows = $items
            ->selectRaw('seller_id, sum(quantity) as units_sold, sum(line_subtotal) as revenue')->groupBy('seller_id')->orderByDesc('revenue')->with('seller:id,store_name,store_slug,store_logo')->get()->map(fn ($row) => [
                'seller_id' => $row->seller_id, 'name' => $row->seller_id === null ? ($house?->name ?? config('app.name')) : $row->seller?->store_name,
                'slug' => $row->seller_id === null ? 'admin' : $row->seller?->store_slug,
                'logo' => $row->seller_id === null ? $house?->logo : $row->seller?->store_logo,
                'units_sold' => (int) $row->units_sold, 'revenue' => (float) $row->revenue,
                'product_count' => $row->seller_id === null ? Product::whereNull('seller_id')->count() : Product::where('seller_id', $row->seller_id)->count(),
                'share' => $total ? round(((float) $row->revenue / $total) * 100, 1) : 0,
            ])->all();
        foreach ($this->partialOrders($from, $to) as $entry) {
            foreach ($entry['order']->items as $item) {
                $delta = ($entry['allocation']['items'][$item->id] ?? 0) / 100 - (float) $item->line_subtotal;
                $total += $delta;
                foreach ($rows as &$row) if (($row['seller_id'] === null && $item->seller_id === null) || ($row['seller_id'] !== null && $item->seller_id !== null && (int) $row['seller_id'] === (int) $item->seller_id)) { $row['revenue'] += $delta; break; }
                unset($row);
            }
        }
        foreach ($rows as &$row) { $row['revenue'] = round($row['revenue'], 2); $row['share'] = $total > 0 ? round($row['revenue'] / $total * 100, 1) : 0; }
        unset($row);
        usort($rows, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
        return array_slice($rows, 0, 5);
    }

    private function salesBreakdown(?Seller $seller, CarbonImmutable $from, CarbonImmutable $to, bool $houseOnly = false): array
    {
        $items = $this->items($seller)
            ->when($houseOnly, fn (Builder $query) => $query->whereNull('order_items.seller_id'))
            ->whereHas('order', fn (Builder $q) => $q->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled'));
        $gross = (float) (clone $items)->sum('line_subtotal');
        $profit = (float) (clone $items)->sum('line_profit');
        $returns = ReturnRequest::query()
            ->with('item:id,quantity,line_subtotal,line_cost,line_profit')
            ->where('status', 'refunded')
            ->whereBetween('completed_at', [$from->utc(), $to->utc()])
            ->when($seller, fn (Builder $query) => $query->where('seller_id', $seller->id))
            ->when($houseOnly, fn (Builder $query) => $query->whereNull('seller_id'))
            ->get();
        $returnTotal = (float) $returns->sum(fn (ReturnRequest $return) => (float) $return->refund_amount);
        $returnedProfit = (float) $returns->sum(function (ReturnRequest $return): float {
            $item = $return->item;
            if (! $item || (int) $item->quantity <= 0) return 0.0;

            return (float) $item->line_profit * min(1, (int) $return->quantity / (int) $item->quantity);
        });
        $orderScope = fn (Builder $query) => $query->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled');
        $discounts = $seller
            ? (float) \App\Models\CouponRedemption::query()
                ->whereHas('order', $orderScope)
                ->whereHas('coupon', fn (Builder $coupon) => $coupon->where('seller_id', $seller->id)
                    ->where(fn (Builder $shipping) => $shipping->where('discount_kind', '!=', 'shipping')->where('applies_to', '!=', 'shipping')))
                ->sum('discount_amount')
            : ($houseOnly ? $this->houseDiscounts($from, $to) : (float) Order::query()->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled')->sum('discount_total'));
        $shipping = $seller
            ? (float) OrderStoreGroup::query()->where('seller_id', $seller->id)->where('status', '!=', 'cancelled')
                ->whereHas('order', fn (Builder $order) => $order->visibleToSeller()->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled'))->sum('shipping_charge')
            : ($houseOnly
                ? (float) OrderStoreGroup::query()->where('ships_by', 'nexf')->where('status', '!=', 'cancelled')
                    ->whereHas('order', fn (Builder $order) => $order->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled'))->sum('shipping_charge')
                : (float) Order::query()->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled')->sum('shipping_charge'));
        foreach ($this->partialOrders($from, $to) as $entry) {
            $order = $entry['order'];
            if ($seller && $order->isHeldFromSeller()) continue;
            // Affected parcel item amounts are net of their allocated discounts.
            if (! $seller && ! $houseOnly) {
                $gross += $order->items->sum(fn ($item) => ($entry['allocation']['items'][$item->id] ?? 0) / 100 - (float) $item->line_subtotal);
            } else {
                $gross += $this->saleDelta($entry, $seller, $houseOnly);
            }
            $profit += $this->profitDelta($entry, $seller, $houseOnly);
            if ($seller) {
                $discounts -= $order->storeGroups->filter(fn ($group) => (int) $group->seller_id === (int) $seller->id && ($group->delivery_result !== null || $group->status === 'cancelled'))->sum(fn ($group) => max(0, (float) $group->seller_funded_discount - (float) $group->manual_discount));
            } elseif ($houseOnly) {
                $discounts -= $order->storeGroups->filter(fn ($group) => $group->delivery_result !== null || $group->status === 'cancelled')
                    ->sum(fn ($group) => $this->houseDiscountShare($order->items->where('store_group_id', $group->id), (float) $group->discount_share));
            } else {
                $discounts -= $order->storeGroups->filter(fn ($group) => $group->delivery_result !== null || $group->status === 'cancelled')->sum('discount_share');
            }
            $groups = $order->storeGroups->filter(fn ($group) => $seller
                ? (int) $group->seller_id === (int) $seller->id && $group->status !== 'cancelled'
                : (! $houseOnly || ($group->ships_by === 'nexf' && $group->status !== 'cancelled')));
            $adjustedShipping = $groups->sum(fn ($group) => ($entry['allocation']['shipping'][$group->id] ?? 0) / 100);
            $originalShipping = ! $seller && ! $houseOnly ? (float) $order->shipping_charge : (float) $groups->sum('shipping_charge');
            $shipping += $adjustedShipping - $originalShipping;
        }
        $netSales = $gross - $discounts - $returnTotal;

        return ['gross_sales' => round($gross, 2), 'discounts' => round($discounts, 2), 'returns' => round($returnTotal, 2), 'net_sales' => round($netSales, 2), 'shipping' => round($shipping, 2), 'total_sales' => round($netSales + $shipping, 2), 'profit' => round($profit - $returnedProfit, 2)];
    }

    private function houseDiscounts(CarbonImmutable $from, CarbonImmutable $to): float
    {
        $orders = Order::query()->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled')
            ->whereHas('items', fn ($items) => $items->whereNull('seller_id'))->with(['items', 'storeGroups'])->get();
        return (float) $orders->sum(function (Order $order): float {
            if ($order->storeGroups->isEmpty()) return $this->houseDiscountShare($order->items, (float) $order->discount_total);
            return (float) $order->storeGroups->sum(fn ($group) => $this->houseDiscountShare($order->items->where('store_group_id', $group->id), (float) $group->discount_share));
        });
    }

    private function houseDiscountShare(\Illuminate\Support\Collection $items, float $discount): float
    {
        $total = (float) $items->sum('line_subtotal');
        return $total > 0 ? $discount * (float) $items->whereNull('seller_id')->sum('line_subtotal') / $total : 0.0;
    }

    private function topCategories(?Seller $seller, CarbonImmutable $from, CarbonImmutable $to, bool $houseOnly = false): array
    {
        $rows = $this->items($seller)->when($houseOnly, fn ($q) => $q->whereNull('order_items.seller_id'))->whereHas('order', fn (Builder $q) => $q->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled'))
            ->join('products', 'products.id', '=', 'order_items.product_id')
            ->join('product_categories', 'product_categories.id', '=', 'products.category_id')
            ->selectRaw('product_categories.id, product_categories.name, sum(order_items.quantity) as units_sold, sum(order_items.line_subtotal) as revenue')
            ->groupBy('product_categories.id', 'product_categories.name')->orderByDesc('revenue')->get()
            ->map(fn ($row) => ['category_id' => $row->id, 'name' => $row->name, 'units_sold' => (int) $row->units_sold, 'revenue' => (float) $row->revenue])->all();
        foreach ($this->partialOrders($from, $to) as $entry) {
            if ($seller && $entry['order']->isHeldFromSeller()) continue;
            foreach ($entry['order']->items as $item) {
                if (($houseOnly && $item->seller_id !== null) || ($seller && (int) $item->seller_id !== (int) $seller->id) || ! $item->product?->category_id) continue;
                foreach ($rows as &$row) if ((int) $row['category_id'] === (int) $item->product->category_id) {
                    $row['revenue'] += ($entry['allocation']['items'][$item->id] ?? 0) / 100 - (float) $item->line_subtotal;
                    break;
                }
                unset($row);
            }
        }
        foreach ($rows as &$row) $row['revenue'] = round($row['revenue'], 2);
        unset($row);
        usort($rows, fn ($a, $b) => $b['revenue'] <=> $a['revenue']);
        return array_slice($rows, 0, 6);
    }

    /** Sales geography comes from the delivery district, never visitor IP location. */
    private function salesByLocation(?Seller $seller, CarbonImmutable $from, CarbonImmutable $to, bool $houseOnly = false): array
    {
        if ($seller || $houseOnly) {
            $items = OrderItem::query()
                ->when($seller, fn (Builder $query) => $query->where('order_items.seller_id', $seller->id))
                ->when($houseOnly, fn (Builder $query) => $query->whereNull('order_items.seller_id'))
                ->whereHas('order', fn (Builder $order) => $order
                    ->placedBetween($from->utc(), $to->utc())
                    ->where('status', '!=', 'cancelled')
                    ->when($seller, fn (Builder $query) => $query->visibleToSeller()))
                ->join('orders', 'orders.id', '=', 'order_items.order_id')
                ->selectRaw('orders.shipping_district, COUNT(DISTINCT order_items.order_id) as orders, SUM(order_items.line_subtotal) as revenue')
                ->groupBy('orders.shipping_district')->get();
        } else {
            $items = Order::query()->placedBetween($from->utc(), $to->utc())->where('status', '!=', 'cancelled')
                ->selectRaw('shipping_district, COUNT(*) as orders, SUM(total) as revenue')
                ->groupBy('shipping_district')->get();
        }

        $aliases = [
            'barisal' => 'barishal', 'bogra' => 'bogura', 'chittagong' => 'chattogram',
            'comilla' => 'cumilla', 'coxs bazar' => "cox's bazar", 'jessore' => 'jashore',
            'jhalokati' => 'jhalokathi',
        ];
        $districts = $items->map(function ($row) use ($aliases): array {
            $district = strtolower(trim((string) $row->shipping_district));
            $district = $aliases[$district] ?? $district;
            $division = self::DISTRICT_DIVISIONS[$district] ?? 'Other';
            return ['district' => $division === 'Other' ? 'Other' : ucwords($district), 'division' => $division, 'orders' => (int) $row->orders, 'revenue' => (float) $row->revenue];
        })->groupBy('district')->map(fn ($rows, string $district) => [
            'district' => $district,
            'division' => $rows->first()['division'],
            'orders' => (int) $rows->sum('orders'),
            'revenue' => round((float) $rows->sum('revenue'), 2),
        ])->sortByDesc('revenue')->values();

        $districts = $districts->keyBy('district');
        foreach ($this->partialOrders($from, $to) as $entry) {
            $district = strtolower(trim((string) $entry['order']->shipping_district));
            $district = $aliases[$district] ?? $district;
            $name = isset(self::DISTRICT_DIVISIONS[$district]) ? ucwords($district) : 'Other';
            if (! $districts->has($name)) continue;
            $row = $districts->get($name);
            $row['revenue'] = round($row['revenue'] + $this->saleDelta($entry, $seller, $houseOnly), 2);
            $districts->put($name, $row);
        }
        $districts = $districts->sortByDesc('revenue')->values();

        $divisions = $districts->groupBy('division')->map(fn ($rows, string $division) => [
            'division' => $division,
            'orders' => (int) $rows->sum('orders'),
            'revenue' => round((float) $rows->sum('revenue'), 2),
        ])->sortByDesc('revenue')->values()->all();

        return [$divisions, $districts->all()];
    }

    private function recentOrders(?Seller $seller): array
    {
        return $this->orders($seller)->with(['items' => fn ($q) => $seller ? $q->where('seller_id', $seller->id) : $q, 'customer:id,name', 'storeGroups.items', 'refundParcels'])
            ->latest()->limit(5)->get()->map(function (Order $order) use ($seller) {
                $amount = $seller ? $order->items->sum(fn ($item) => (float) $item->line_subtotal) : (float) $order->total;
                if ($order->storeGroups->contains(fn ($group) => $group->delivery_result !== null)) {
                    $allocation = app(\App\Services\OrderSaleAllocationService::class)->allocate($order);
                    $amount = $seller ? $order->items->sum(fn ($item) => ($allocation['items'][$item->id] ?? 0) / 100)
                        : $allocation['total'] / 100;
                }
                $item = $order->items->first();
                return ['id' => $order->id, 'order_number' => $order->order_number, 'status' => $order->status, 'customer_name' => $order->customer?->name ?? $order->shipping_name, 'amount' => round($amount, 2), 'created_at' => $order->created_at, 'thumbnail' => $item?->product_image_variants['thumbnail']['thumb'] ?? $item?->product_thumbnail];
            })->all();
    }

    private function inventoryAlerts(Builder $productQuery): array
    {
        return $productQuery->withSum('lots as direct_stock', 'quantity_remaining')->with(['variations' => fn ($q) => $q->withSum('lots as stock', 'quantity_remaining')])->get()
            ->map(fn (Product $product) => ['product_id' => $product->id, 'name' => $product->name, 'slug' => $product->slug, 'thumbnail' => $product->image_variants['thumbnail']['thumb'] ?? $product->thumbnail, 'available_quantity' => $product->product_type === 'simple' ? (int) ($product->direct_stock ?? 0) : (int) $product->variations->sum('stock')])
            ->filter(fn ($row) => $row['available_quantity'] <= 20)->sortBy('available_quantity')->values()->all();
    }
}
