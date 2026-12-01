<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\SellerStaff;
use Illuminate\Http\Request;

/** Keeps purchase cost and profit out of operational and shopper responses. */
class CostVisibilityService
{
    public function actor(Request $request): mixed
    {
        return $request->attributes->get('seller_staff') ?? $request->user();
    }

    public function mustHide(Request $request): bool
    {
        $actor = $this->actor($request);

        return $actor instanceof Customer
            || $actor instanceof SellerStaff
            || ($actor instanceof Admin && in_array($actor->role, ['staff', 'moderator'], true));
    }

    public function hideProductCosts(object $product): object
    {
        if (method_exists($product, 'makeHidden')) $product->makeHidden(['default_buying_price']);
        if (isset($product->variations)) {
            foreach ($product->variations as $variation) $variation->makeHidden(['default_buying_price']);
        }
        return $product;
    }

    public function hideOrderCosts(object $order): object
    {
        if (isset($order->items)) foreach ($order->items as $item) {
            $item->makeHidden(['unit_buying_price', 'line_cost', 'line_profit', 'lot_allocations']);
        }
        return $order;
    }
}
