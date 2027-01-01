<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\Seller;
use App\Models\SellerStaff;
use Illuminate\Http\Request;

class ConsoleActorService
{
    public function current(Request $request): array
    {
        $actor = $request->attributes->get('seller_staff') ?? $request->attributes->get('order_actor') ?? $request->user();
        return match (true) {
            $actor instanceof Admin => ['admin', $actor->id],
            $actor instanceof SellerStaff => ['seller_staff', $actor->id],
            $actor instanceof Seller => ['seller', $actor->id],
            default => [null, null],
        };
    }

    public function visible(?string $type, ?int $id, Request $request): ?array
    {
        if (! $type || ! $id) return null;
        $viewer = $request->attributes->get('order_actor') ?? $request->user();
        if (! $viewer instanceof Admin && ! $viewer instanceof Seller) return null;
        $cache = $request->attributes->get('console_actor_cache', []);
        $key = $type.':'.$id;
        if (! array_key_exists($key, $cache)) $cache[$key] = match ($type) {
            'admin' => Admin::withTrashed()->find($id),
            'seller' => Seller::find($id),
            'seller_staff' => SellerStaff::find($id),
            default => null,
        };
        $request->attributes->set('console_actor_cache', $cache);
        $actor = $cache[$key];
        if (! $actor) return null;
        if ($viewer instanceof Seller && ($type === 'admin' || (int) ($type === 'seller' ? $actor->id : $actor->seller_id) !== (int) $viewer->id)) return null;
        return ['id' => $actor->id, 'name' => $type === 'seller' ? $actor->seller_name : $actor->name, 'role' => $type === 'admin' ? $actor->role : $type];
    }
}
