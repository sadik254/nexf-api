<?php

namespace App\Http\Controllers;

use App\Models\Order;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class TeamSalesController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from' => ['required', 'date_format:Y-m-d'],
            'to' => ['required', 'date_format:Y-m-d'],
        ]);
        $timezone = 'Asia/Dhaka';
        $from = Carbon::createFromFormat('Y-m-d', $data['from'], $timezone)->startOfDay()->utc();
        $to = Carbon::createFromFormat('Y-m-d', $data['to'], $timezone)->endOfDay()->utc();
        if ($from->gt($to)) throw ValidationException::withMessages(['to' => ['The end date must be on or after the start date.']]);

        $people = Order::query()
            ->leftJoin('admins', 'admins.id', '=', 'orders.created_by_admin_id')
            ->whereNotNull('orders.created_by_admin_id')
            ->whereBetween('orders.created_at', [$from, $to])
            ->selectRaw('orders.created_by_admin_id as id, COALESCE(admins.name, ?) as name, admins.role as role', ['Deleted account'])
            ->selectRaw('COUNT(*) as orders')
            ->selectRaw("COALESCE(SUM(CASE WHEN orders.status <> 'cancelled' THEN orders.total ELSE 0 END), 0) as sales")
            ->selectRaw("SUM(CASE WHEN orders.status IN ('delivered', 'completed') THEN 1 ELSE 0 END) as delivered")
            ->selectRaw("SUM(CASE WHEN orders.status = 'cancelled' THEN 1 ELSE 0 END) as cancelled")
            ->groupBy('orders.created_by_admin_id', 'admins.name', 'admins.role')
            ->orderByDesc('sales')
            ->orderBy('admins.name')
            ->get()
            ->map(fn ($person) => [
                'id' => (int) $person->id,
                'name' => $person->name,
                'role' => $person->role,
                'orders' => (int) $person->orders,
                'sales' => (float) $person->sales,
                'delivered' => (int) $person->delivered,
                'cancelled' => (int) $person->cancelled,
            ])->keyBy('id');

        // Keep the aggregate query for ordinary orders, then correct only
        // orders whose courier outcome changes the value of a parcel.
        $adjusted = Order::query()->without('couponRedemptions.coupon')
            ->whereNotNull('created_by_admin_id')->where('status', '!=', 'cancelled')
            ->whereBetween('created_at', [$from, $to])
            ->whereHas('storeGroups', fn ($groups) => $groups->whereNotNull('delivery_result'))
            ->with(['storeGroups.items', 'refundParcels'])->get();
        foreach ($adjusted as $order) {
            $person = $people->get($order->created_by_admin_id);
            if (! $person) continue;
            $allocation = app(\App\Services\OrderSaleAllocationService::class)->allocate($order);
            $actual = $allocation['total'] / 100;
            $person['sales'] += $actual - (float) $order->total;
            $people->put($order->created_by_admin_id, $person);
        }
        $people = $people->sortByDesc('sales')->values();

        return response()->json(['people' => $people]);
    }
}
