<?php

namespace App\Services;

use App\Models\DeliveryGroup;
use App\Models\Seller;

/** Resolves the one store that operates a shared-delivery parcel. */
class SharedDeliveryAccessService
{
    /** @return array<int, int> */
    public function productSellerIds(Seller $seller): array
    {
        $group = $this->mainGroup($seller);
        return $group ? array_values(array_unique(array_map('intval', $group->seller_ids ?? []))) : [$seller->id];
    }

    public function mainGroup(Seller $seller): ?DeliveryGroup
    {
        return DeliveryGroup::query()->get()->first(fn (DeliveryGroup $group) =>
            (int) $group->ships_from_seller_id === (int) $seller->id
            && in_array($seller->id, array_map('intval', $group->seller_ids ?? []), true)
        );
    }

    public function canOperateProduct(Seller $seller, ?int $productSellerId): bool
    {
        return in_array((int) $productSellerId, $this->productSellerIds($seller), true);
    }

    public function canOperateParcel(Seller $seller, ?int $shippingSellerId): bool
    {
        return (int) $shippingSellerId === (int) $seller->id;
    }

    /** @return array<int, int> Sellers operated by NEXF when it ships a shared group. */
    public function houseProductSellerIds(): array
    {
        return DeliveryGroup::query()->where('includes_house', true)->whereNull('ships_from_seller_id')
            ->get()->flatMap(fn (DeliveryGroup $group) => $group->seller_ids ?? [])
            ->map(fn ($id) => (int) $id)->unique()->values()->all();
    }
}
