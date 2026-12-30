<?php

namespace App\Services;

use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Customer;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariation;
use App\Models\ShippingMethod;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CheckoutService
{
    public function __construct(
        private InventoryService $inventory,
        private StoreShippingService $storeShipping,
        private FraudGuardService $fraudGuard,
        private ProductBundleService $bundles,
    ) {}

    public function preview(?Customer $customer, array $data): array
    {
        $paymentMethod = PaymentMethod::query()->active()->find($data['payment_method_id']);
        $shippingMethod = $this->shippingMethodForAddress($data);
        if (!$paymentMethod || !$shippingMethod) {
            throw ValidationException::withMessages(['checkout' => ['Selected payment or delivery method is unavailable.']]);
        }

        $items = [];
        $subtotal = 0.0;
        foreach ($data['items'] as $index => $itemData) {
            $product = Product::query()->with(['seller', 'collections:id', 'categoryPlacements:id,product_id,category_id'])->availableForSale()->find($itemData['product_id']);
            if (!$product || ($product->seller_id && (!$product->seller || $product->seller->status !== 'approved' || !$product->seller->is_active))) {
                throw ValidationException::withMessages(['items' => ['One or more products are unavailable.']]);
            }
            $quantity = (int) $itemData['quantity'];
            $stockRequest = !empty($data['stock_request']);
            if (empty($data['staff_order']) && $product->bundles_only && empty($itemData['bundle_id']) && $product->bundles()->exists()) {
                throw ValidationException::withMessages(["items.{$index}" => ['This product is sold only as a combo. Remove it and pick a combo.']]);
            }
            $resolvedBundle = $this->bundles->resolve($product, $itemData, false, "items.{$index}");
            if ($resolvedBundle) {
                $variation = null;
                $available = PHP_INT_MAX;
                $cost = 0.0;
                foreach ($resolvedBundle['components'] as $component) {
                    $pieceQuantity = $component['quantity'] * $quantity;
                    $pieceQuote = $component['variation']
                        ? $this->inventory->previewVariation($component['variation'], $pieceQuantity, $stockRequest)
                        : $this->inventory->previewProduct($product, $pieceQuantity, $stockRequest);
                    $available = min($available, intdiv((int) $pieceQuote['available_quantity'], max(1, $component['quantity'])));
                    $cost = round($cost + (float) $pieceQuote['cost'], 2);
                }
                $quote = ['available_quantity' => $available === PHP_INT_MAX ? 0 : $available, 'cost' => $cost, 'subtotal' => round((float) $resolvedBundle['unitPrice'] * $quantity, 2)];
            } else {
                $variationId = $itemData['variation_id'] ?? null;
                if ($product->product_type === 'variable' && !$variationId) throw ValidationException::withMessages(['items' => ["A variation must be selected for {$product->name}."]]);
                if ($product->product_type === 'simple' && $variationId) throw ValidationException::withMessages(['items' => ["{$product->name} does not have purchasable variations."]]);
                $variation = $variationId ? ProductVariation::query()->where('product_id', $product->id)->where('is_active', true)->find($variationId) : null;
                if ($variationId && !$variation) throw ValidationException::withMessages(['items' => ["Selected variation for {$product->name} is unavailable."]]);
                $quote = $variation ? $this->inventory->previewVariation($variation, $quantity, $stockRequest) : $this->inventory->previewProduct($product, $quantity, $stockRequest);
            }
            $subtotal = round($subtotal + $quote['subtotal'], 2);
            $items[] = ['product' => $product, 'variation' => $variation, 'quantity' => $quantity, 'quote' => $quote, 'bundle' => $resolvedBundle['bundle'] ?? null, 'bundle_components' => $resolvedBundle['components'] ?? [], 'bundle_label' => $resolvedBundle['label'] ?? null, 'bundle_unit_price' => $resolvedBundle['unitPrice'] ?? null];
        }

        $shipping = $this->storeShipping->quote(array_map(fn ($item, $index) => [
            'product' => $item['product'],
            'subtotal' => $item['quote']['subtotal'],
            'index' => $index,
        ], $items, array_keys($items)), $shippingMethod, $data['store_shipping_methods'] ?? [], $data['store_delivery_options'] ?? []);
        $coupons = $this->resolveCoupons($data['coupon_code'] ?? null, $subtotal, $customer, $items, isset($data['exclude_order_id']) ? (int) $data['exclude_order_id'] : null, $data['shipping_phone'] ?? null, $shipping['groups']);
        $shippingDiscounts = $this->applyShippingDiscounts($coupons->all(), $items, $shipping);
        $appliedDiscounts = [];
        $remaining = $subtotal + (float) $shipping['total'];
        foreach ($coupons as $coupon) {
            if ($this->isShippingCoupon($coupon)) {
                $amount = $shippingDiscounts[$coupon->id] ?? 0.0;
                if ($amount > 0) $appliedDiscounts[] = ['coupon' => $coupon, 'amount' => $amount, 'shipping' => true];
                continue;
            }
            $amount = min($remaining, $this->discountForCart($coupon, $items, $subtotal, (float) $shipping['total']));
            if ($amount <= 0) continue;
            $appliedDiscounts[] = ['coupon' => $coupon, 'amount' => $amount, 'shipping' => false];
            $remaining = round($remaining - $amount, 2);
        }
        $discount = round(array_sum(array_map(fn (array $discount) => !empty($discount['shipping']) ? 0.0 : $discount['amount'], $appliedDiscounts)), 2);
        $total = round($subtotal + $shipping['total'] - $discount, 2);
        $walletAmount = 0.0;
        $walletRewardAmount = 0.0;
        $walletWithdrawableAmount = 0.0;
        $previousBalance = $customer && ! empty($data['collect_previous_balance'])
            ? app(PreviousBalanceService::class)->availableToCollect($customer->id) : 0.0;
        if ($paymentMethod->code === 'wallet') {
            if (!$customer) throw ValidationException::withMessages(['payment_method_id' => ['NEXF Balance is available only to signed-in customers.']]);
            $buckets = app(WalletBalanceService::class)->buckets($customer->id);
            if ($buckets['total'] < $total) {
                throw ValidationException::withMessages(['payment_method_id' => ['NEXF Balance is not enough for this order.']]);
            }
            $walletAmount = $total;
            $walletRewardAmount = min($buckets['reward'], $walletAmount);
            $walletWithdrawableAmount = $walletAmount - $walletRewardAmount;
        } elseif (!empty($data['use_wallet'])) {
            if (!$customer) throw ValidationException::withMessages(['use_wallet' => ['NEXF Balance is available only to signed-in customers.']]);
            $buckets = app(WalletBalanceService::class)->buckets($customer->id);
            $walletAmount = min(max(0, $buckets['total']), $total);
            $walletRewardAmount = min($buckets['reward'], $walletAmount);
            $walletWithdrawableAmount = $walletAmount - $walletRewardAmount;
        }
        $this->fraudGuard->assertAllowed($customer, $data + ['payment_method_code' => $paymentMethod->code], $total);
        $storeItems = [];
        foreach ($items as $index => $item) {
            $seller = $item['product']->seller;
            if (! $seller) continue;
            $storeItems[$seller->id]['seller'] = $seller;
            $storeItems[$seller->id]['indexes'][] = $index;
        }
        $this->fraudGuard->assertStoresAllowed($customer, $data + ['payment_method_code' => $paymentMethod->code], $storeItems);

        return compact('paymentMethod', 'shippingMethod', 'items', 'subtotal') + [
            // Kept for compatibility with existing order persistence.
            'coupon' => $appliedDiscounts[0]['coupon'] ?? null,
            'coupons' => array_map(fn (array $discount) => $discount['coupon'], $appliedDiscounts),
            'applied_discounts' => $appliedDiscounts,
            'discount_total' => $discount,
            'shipping_groups' => $shipping['groups'],
            'shipping_charge' => $shipping['total'],
            'total' => $total,
            'wallet_amount' => round($walletAmount, 2),
            'wallet_reward_amount' => round($walletRewardAmount, 2),
            'wallet_withdrawable_amount' => round($walletWithdrawableAmount, 2),
            'previous_balance' => $previousBalance,
            'payable' => round(max(0, $total - $walletAmount) + $previousBalance, 2),
        ];
    }

    private function shippingMethodForAddress(array $data): ?ShippingMethod
    {
        $methods = ShippingMethod::query()->whereNull('seller_id')->where('is_store_option', false)->active();
        $district = mb_strtolower(trim((string) ($data['shipping_district'] ?? '')));
        if ($district !== '') {
            $area = mb_strtolower(trim((string) ($data['shipping_area'] ?? '')));
            $suburbAreas = [
                'ashulia', 'demra', 'dhamrai', 'dohar', 'hemayetpur',
                'keraniganj model', 'nawabganj', 'savar', 'south keraniganj',
            ];
            $code = in_array($district, ['gazipur', 'narayanganj'], true)
                || ($district === 'dhaka' && in_array($area, $suburbAreas, true))
                ? 'suburb_dhaka'
                : ($district === 'dhaka' ? 'inside_dhaka' : 'outside_dhaka');
            $districtMethod = (clone $methods)->where('code', $code)->first();
            if ($districtMethod) return $districtMethod;
        }

        return $methods->find($data['shipping_method_id']);
    }

    public function quoteCouponForCart(?Customer $customer, string $code, array $cartItems, float $shippingAmount = 0): array
    {
        $items = [];
        $subtotal = 0.0;
        foreach ($cartItems as $index => $item) {
            $product = Product::query()->with(['seller', 'collections:id', 'categoryPlacements:id,product_id,category_id'])->availableForSale()->find($item['product_id']);
            if (!$product || ($product->seller_id && (!$product->seller || !$product->seller->is_active || $product->seller->status !== 'approved'))) {
                throw ValidationException::withMessages(['items' => ['One or more products are unavailable.']]);
            }
            $quantity = (int) $item['quantity'];
            $resolvedBundle = $this->bundles->resolve($product, $item, false, "items.{$index}");
            if ($resolvedBundle) {
                $variation = null; $available = PHP_INT_MAX; $cost = 0.0;
                foreach ($resolvedBundle['components'] as $component) {
                    $pieceQuote = $component['variation']
                        ? $this->inventory->previewVariation($component['variation'], $component['quantity'] * $quantity)
                        : $this->inventory->previewProduct($product, $component['quantity'] * $quantity);
                    $available = min($available, intdiv((int) $pieceQuote['available_quantity'], max(1, $component['quantity'])));
                    $cost = round($cost + (float) $pieceQuote['cost'], 2);
                }
                $quote = ['available_quantity' => $available === PHP_INT_MAX ? 0 : $available, 'cost' => $cost, 'subtotal' => round((float) $resolvedBundle['unitPrice'] * $quantity, 2)];
            } else {
                $variationId = $item['variation_id'] ?? null;
                if ($product->product_type === 'variable' && !$variationId) throw ValidationException::withMessages(['items' => ["Select a variation for {$product->name}."]]);
                if ($product->product_type === 'simple' && $variationId) throw ValidationException::withMessages(['items' => ["{$product->name} does not have variations."]]);
                $variation = $variationId ? ProductVariation::query()->where('product_id', $product->id)->where('is_active', true)->find($variationId) : null;
                if ($variationId && !$variation) throw ValidationException::withMessages(['items' => ['A selected variation is unavailable.']]);
                $quote = $variation ? $this->inventory->previewVariation($variation, $quantity) : $this->inventory->previewProduct($product, $quantity);
            }
            $subtotal = round($subtotal + $quote['subtotal'], 2);
            $items[] = compact('product', 'variation', 'quantity', 'quote') + ['bundle' => $resolvedBundle['bundle'] ?? null, 'bundle_components' => $resolvedBundle['components'] ?? [], 'bundle_label' => $resolvedBundle['label'] ?? null, 'bundle_unit_price' => $resolvedBundle['unitPrice'] ?? null];
        }
        // Coupon validation may be called before checkout has an address. It
        // still derives the true parcel membership, so a targeted free-shipping
        // code is rejected only if it cannot waive any parcel at all. The exact
        // waived delivery amount comes from checkout preview's chosen rates.
        $parcelIndexes = $this->storeShipping->parcelLineIndexes(array_map(fn ($item, $index) => ['product' => $item['product'], 'index' => $index], $items, array_keys($items)));
        $shippingGroups = array_map(fn (array $indexes) => ['_item_indexes' => $indexes], $parcelIndexes);
        $coupon = $this->resolveCoupon($code, $subtotal, $customer, $items, null, null, $shippingGroups);
        $discount = $this->isShippingCoupon($coupon)
            ? $shippingAmount
            : $this->discountForCart($coupon, $items, $subtotal, $shippingAmount);
        return [
            'coupon' => $coupon,
            'subtotal' => $subtotal,
            'shipping_amount' => $shippingAmount,
            'discount_amount' => $discount,
        ];
    }

    private function resolveCoupon(?string $couponCode, float $subtotal, ?Customer $customer, array $items, ?int $excludeOrderId = null, ?string $shippingPhone = null, ?array $shippingGroups = null): ?Coupon
    {
        return $this->resolveCoupons($couponCode, $subtotal, $customer, $items, $excludeOrderId, $shippingPhone, $shippingGroups)->first();
    }

    /** @return \Illuminate\Support\Collection<int, Coupon> */
    private function resolveCoupons(?string $couponCode, float $subtotal, ?Customer $customer, array $items, ?int $excludeOrderId = null, ?string $shippingPhone = null, ?array $shippingGroups = null): \Illuminate\Support\Collection
    {
        $coupons = collect();
        if ($couponCode) {
            $coupon = Coupon::where('code', preg_replace('/[^A-Z0-9_-]/', '', Str::upper($couponCode)))->first();
            if (!$coupon) throw ValidationException::withMessages(['coupon_code' => ['Coupon code was not found.']]);
            $this->assertCouponApplies($coupon, $subtotal, $customer, $items, $excludeOrderId, 'coupon_code', $shippingPhone, $shippingGroups);
            $coupons->push($coupon);
        }

        // Every eligible automatic discount is shown and included in the quote.
        Coupon::query()->where('is_automatic', true)->orderBy('id')->get()->each(function (Coupon $coupon) use ($subtotal, $customer, $items, $excludeOrderId, $shippingPhone, $shippingGroups, $coupons): void {
            $scopedSubtotal = $this->couponScopeSubtotal($coupon, $items);
            if ($coupon->unusableReason() || (!$this->isShippingCoupon($coupon) && $coupon->minimum_order_amount !== null && $scopedSubtotal < (float) $coupon->minimum_order_amount)) return;
            if (app(CouponUsageLimitService::class)->reached($coupon, $customer, $shippingPhone, $excludeOrderId)) return;
            $matches = $this->isShippingCoupon($coupon)
                ? $shippingGroups !== null && $this->shippingCouponGroupIndexes($coupon, $items, $shippingGroups) !== []
                : $this->couponMatches($coupon, $items);
            if ($matches && !$coupons->contains('id', $coupon->id)) $coupons->push($coupon);
        });

        return $coupons;
    }

    private function assertCouponApplies(Coupon $coupon, float $subtotal, ?Customer $customer, array $items, ?int $excludeOrderId, string $field, ?string $shippingPhone = null, ?array $shippingGroups = null): void
    {
        if ($reason = $coupon->unusableReason()) throw ValidationException::withMessages([$field => [$reason]]);
        if (!$this->isShippingCoupon($coupon) && $coupon->minimum_order_amount !== null && $this->couponScopeSubtotal($coupon, $items) < (float) $coupon->minimum_order_amount) throw ValidationException::withMessages([$field => ['Minimum order amount not reached for this coupon.']]);
        if (app(CouponUsageLimitService::class)->reached($coupon, $customer, $shippingPhone, $excludeOrderId)) throw ValidationException::withMessages([$field => ['Coupon usage limit reached for this customer.']]);
        if ($this->isShippingCoupon($coupon)) {
            if ($shippingGroups === null || $this->shippingCouponGroupIndexes($coupon, $items, $shippingGroups) === []) {
                throw ValidationException::withMessages([$field => ['Nothing in your cart qualifies for free delivery.']]);
            }
            return;
        }
        if (!$this->couponMatches($coupon, $items)) throw ValidationException::withMessages([$field => ['This discount does not apply to the items in your cart.']]);
    }

    private function couponMatches(Coupon $coupon, array $items): bool
    {
        $items = $this->couponScopeItems($coupon, $items);
        if ($items === []) return false;
        $quantity = array_sum(array_map(fn ($item) => $item['quantity'], $items));
        if (!$this->isShippingCoupon($coupon) && $coupon->minimum_quantity !== null && $quantity < $coupon->minimum_quantity) return false;
        if ($this->isShippingCoupon($coupon)) return true;
        if ($coupon->discount_kind === 'bxgy') {
            return $this->bxgyDiscount($coupon, $items) > 0;
        }
        if (in_array($coupon->discount_kind, ['products', 'order'], true) || $coupon->applies_to === 'product') return count($this->selectedItems($items, $coupon->eligible_product_ids, $coupon->eligible_category_ids, $coupon->eligible_collection_ids)) > 0;
        return true;
    }

    private function discountForCart(Coupon $coupon, array $items, float $subtotal, float $shipping): float
    {
        if ($this->isShippingCoupon($coupon)) return 0.0;
        $items = $this->couponScopeItems($coupon, $items);
        $subtotal = $this->couponScopeSubtotal($coupon, $items);
        if ($items === []) return 0.0;
        if ($coupon->discount_kind === 'bxgy') {
            return min($subtotal, $this->bxgyDiscount($coupon, $items));
        }
        $base = $coupon->discount_kind === 'products' || $coupon->applies_to === 'product' ? array_sum(array_map(fn ($item) => $item['quote']['subtotal'], $this->selectedItems($items, $coupon->eligible_product_ids, $coupon->eligible_category_ids, $coupon->eligible_collection_ids))) : $subtotal;
        return $coupon->discountForSubtotal((float) $base);
    }

    private function selectedItems(array $items, ?array $productIds, ?array $categoryIds, ?array $collectionIds): array
    {
        if (!$productIds && !$categoryIds && !$collectionIds) return $items;
        $categoryIds = $this->categoryAndDescendantIds($categoryIds);
        return array_values(array_filter($items, function ($item) use ($productIds, $categoryIds, $collectionIds) {
            $product = $item['product'];
            $productCategoryIds = [(int) $product->category_id, ...$product->categoryPlacements->pluck('category_id')->map(fn ($id) => (int) $id)->all()];
            return ($productIds && in_array($product->id, $productIds, true)) || ($categoryIds && array_intersect($productCategoryIds, $categoryIds) !== []) || ($collectionIds && $product->collections->contains(fn ($collection) => in_array($collection->id, $collectionIds, true)));
        }));
    }

    private function isShippingCoupon(Coupon $coupon): bool
    {
        return $coupon->discount_kind === 'shipping' || $coupon->applies_to === 'shipping';
    }

    /**
     * Return indexes of parcels that can ship free. One eligible line waives
     * its whole parcel; a seller coupon considers only its store's own lines.
     *
     * @return array<int, int>
     */
    private function shippingCouponGroupIndexes(Coupon $coupon, array $items, array $groups): array
    {
        $qualified = [];
        $qualifyingItems = [];
        foreach ($groups as $groupIndex => $group) {
            $indexes = $group['_item_indexes'] ?? [];
            $groupItems = array_values(array_filter($items, fn ($item, $index) => in_array($index, $indexes, true), ARRAY_FILTER_USE_BOTH));
            if (!$groupItems) continue;
            $candidateItems = $this->couponScopeItems($coupon, $groupItems);
            $selected = $this->selectedItems($candidateItems, $coupon->eligible_product_ids, $coupon->eligible_category_ids, $coupon->eligible_collection_ids);
            if ($selected !== []) {
                $qualified[] = $groupIndex;
                array_push($qualifyingItems, ...$selected);
            }
        }

        $qualifiedSubtotal = array_sum(array_map(fn ($item) => (float) $item['quote']['subtotal'], $qualifyingItems));
        $qualifiedQuantity = array_sum(array_map(fn ($item) => (int) $item['quantity'], $qualifyingItems));
        if ($coupon->minimum_order_amount !== null && $qualifiedSubtotal < (float) $coupon->minimum_order_amount) return [];
        if ($coupon->minimum_quantity !== null && $qualifiedQuantity < (int) $coupon->minimum_quantity) return [];

        return $qualified;
    }

    /** Limit a marketplace coupon to its store, or an NEXF-only coupon to house products. */
    private function couponScopeItems(Coupon $coupon, array $items): array
    {
        if ($coupon->seller_id !== null) {
            return array_values(array_filter($items, fn ($item) => (int) $item['product']->seller_id === (int) $coupon->seller_id));
        }

        if ($coupon->house_only) {
            return array_values(array_filter($items, fn ($item) => $item['product']->seller_id === null));
        }

        return $items;
    }

    private function couponScopeSubtotal(Coupon $coupon, array $items): float
    {
        return round(array_sum(array_map(fn ($item) => (float) $item['quote']['subtotal'], $this->couponScopeItems($coupon, $items))), 2);
    }

    /** Apply each shipping coupon to its eligible parcels and return its waiver. */
    public function applyShippingDiscounts(array $coupons, array $items, array &$shipping): array
    {
        $amounts = [];
        foreach ($coupons as $coupon) {
            if (!$coupon instanceof Coupon || !$this->isShippingCoupon($coupon)) continue;
            $amount = 0.0;
            foreach ($this->shippingCouponGroupIndexes($coupon, $items, $shipping['groups']) as $index) {
                $amount = round($amount + (float) $shipping['groups'][$index]['shipping_charge'], 2);
                $shipping['groups'][$index]['shipping_charge'] = 0.0;
            }
            if ($amount > 0) $amounts[$coupon->id] = $amount;
        }
        $shipping['total'] = round(array_sum(array_map(fn (array $group) => (float) $group['shipping_charge'], $shipping['groups'])), 2);

        return $amounts;
    }

    /** A category discount includes every nested category beneath the chosen parent. */
    private function categoryAndDescendantIds(?array $categoryIds): ?array
    {
        if (!$categoryIds) return $categoryIds;
        $all = collect($categoryIds)->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        $frontier = $all;
        while ($frontier !== []) {
            $children = ProductCategory::query()->whereIn('parent_id', $frontier)->pluck('id')->map(fn ($id) => (int) $id)->all();
            $frontier = array_values(array_diff($children, $all));
            $all = array_values(array_unique([...$all, ...$frontier]));
        }
        return $all;
    }

    /** Match the console's Buy X Get Y rules without using one cart unit twice. */
    private function bxgyDiscount(Coupon $coupon, array $items): float
    {
        $buyIds = array_fill_keys(array_map(fn ($item) => (string) $item['product']->id, $this->selectedItems($items, $coupon->buy_product_ids, $coupon->buy_category_ids, $coupon->buy_collection_ids)), true);
        $getIds = array_fill_keys(array_map(fn ($item) => (string) $item['product']->id, $this->selectedItems($items, $coupon->eligible_product_ids, $coupon->eligible_category_ids, $coupon->eligible_collection_ids)), true);
        $units = [];
        foreach ($items as $item) {
            $quantity = max(0, (int) $item['quantity']);
            if ($quantity === 0) continue;
            $productId = (string) $item['product']->id;
            $price = (float) $item['quote']['subtotal'] / $quantity;
            for ($i = 0; $i < $quantity; $i++) {
                $units[] = ['price' => $price, 'buy' => isset($buyIds[$productId]), 'get' => isset($getIds[$productId]), 'used' => false];
            }
        }

        $buyQuantity = max(1, (int) ($coupon->buy_quantity ?? 1));
        $getQuantity = max(1, (int) ($coupon->get_quantity ?? 1));
        $limit = $coupon->uses_per_order === null ? PHP_INT_MAX : max(1, (int) $coupon->uses_per_order);
        $discount = 0.0;
        $uses = 0;

        while ($uses < $limit) {
            $buyIndexes = array_keys(array_filter($units, fn ($unit) => $unit['buy'] && !$unit['used']));
            usort($buyIndexes, fn ($a, $b) => $units[$b]['price'] <=> $units[$a]['price']);
            $buyIndexes = array_slice($buyIndexes, 0, $buyQuantity);
            if (count($buyIndexes) < $buyQuantity) break;
            foreach ($buyIndexes as $index) $units[$index]['used'] = true;

            $getIndexes = array_keys(array_filter($units, fn ($unit) => $unit['get'] && !$unit['used']));
            usort($getIndexes, fn ($a, $b) => $units[$a]['price'] <=> $units[$b]['price']);
            $getIndexes = array_slice($getIndexes, 0, $getQuantity);
            if ($getIndexes === []) break;
            foreach ($getIndexes as $index) {
                $units[$index]['used'] = true;
                $price = $units[$index]['price'];
                $discount += match ($coupon->reward_type) {
                    'free' => $price,
                    'fixed' => min($price, (float) $coupon->discount_value),
                    default => min($price, $price * ((float) $coupon->discount_value / 100)),
                };
            }
            $uses++;
        }

        return round($discount, 2);
    }
}
