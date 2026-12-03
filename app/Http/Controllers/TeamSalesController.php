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
            ])->values();

        return response()->json(['people' => $people]);
    }
}
