<?php

namespace App\Services;

use App\Models\FraudGuardSetting;
use App\Models\HomepageCategoryCard;
use App\Models\HomepageClient;
use App\Models\HomepageBanner;
use App\Models\HomepageNotice;
use App\Models\HomepageOfferSet;
use App\Models\HomepageTrustBadge;
use App\Models\ProductCategory;
use App\Models\SellerShippingRate;
use App\Models\Seller;
use App\Models\ShippingMethod;
use App\Models\SiteSetting;
use App\Models\Store;
use App\Models\RolePermission;
use App\Models\PartnerPayoutAccount;
use App\Models\Product;
use App\Models\ProductLot;
use App\Models\ProductVariation;
use Illuminate\Http\Request;

class SettingsActivitySnapshotService
{
    public function handlesPath(string $path): bool
    {
        return in_array($path, [
            'api/admin/homepage/layout', 'api/admin/house-store', 'api/admin/site-info', 'api/admin/payment-accounts',
            'api/admin/popups', 'api/admin/roles', 'api/admin/product-categories/taxonomy', 'api/admin/wallet-rewards',
            'api/admin/homepage/trust-badges', 'api/admin/homepage/category-cards', 'api/admin/homepage/clients',
            'api/admin/homepage/banners/reorder', 'api/admin/homepage/notices/reorder', 'api/admin/product-categories/reorder',
            'api/admin/fraud-guard/settings', 'api/seller/fraud-guard/settings', 'api/admin/inventory/counts', 'api/seller/inventory/counts',
            'api/seller/store', 'api/seller/store-layout', 'api/seller/courier/steadfast', 'api/seller/courier/steadfast/delete',
        ], true) || str_ends_with($path, '/delivery-rates') || $path === 'api/admin/platform-delivery-rates'
            || str_starts_with($path, 'api/seller/payout-accounts')
            || (bool) preg_match('~^api/admin/homepage/offer-sets/\d+/blocks/reorder$~', $path);
    }

    public function capture(Request $request): ?array
    {
        $path = $request->path();
        // ActivityLogMiddleware runs before the route's auth middleware. Resolve
        // a seller token directly and otherwise leave authentication to the route.
        if (str_starts_with($path, 'api/seller/') && ! $this->seller($request)) return null;
        if ($path === 'api/admin/homepage/layout') return ['label' => 'Homepage layout', 'value' => SiteSetting::find('home_layout')?->payload ?? []];
        if ($path === 'api/admin/house-store') return ['label' => 'Store settings', 'value' => Store::primary()?->only(['name','sku_prefix','support_email','support_phone','address_line','address_area','address_district','logo']) ?? []];
        if ($path === 'api/admin/site-info') return ['label' => 'Footer & info', 'value' => SiteSetting::find('footer')?->payload ?? []];
        if ($path === 'api/admin/payment-accounts') return ['label' => 'Payment accounts', 'value' => SiteSetting::find('payment_accounts')?->payload ?? []];
        if ($path === 'api/admin/popups') return ['label' => 'Popups', 'value' => SiteSetting::find('popups')?->payload ?? []];
        if ($path === 'api/admin/roles') return ['label' => 'Roles', 'value' => RolePermission::query()->orderBy('role')->get()->mapWithKeys(fn (RolePermission $role) => ['id:'.$role->id => $role->role.' — '.implode(', ', $role->permissions ?? [])])->all()];
        if ($path === 'api/admin/product-categories/taxonomy') return ['label' => 'Categories', 'value' => $this->named(ProductCategory::query()->orderBy('parent_id')->orderBy('sort_order')->get(), 'name')];
        if ($path === 'api/admin/wallet-rewards') return ['label' => 'Wallet rewards', 'value' => SiteSetting::find('wallet_rewards')?->payload ?? []];
        if (in_array($path, ['api/admin/fraud-guard/settings', 'api/seller/fraud-guard/settings'], true)) {
            $sellerId = $path === 'api/seller/fraud-guard/settings' ? $request->user()?->id : null;
            return ['label' => 'Fraud guard settings', 'value' => FraudGuardSetting::query()->where('seller_id', $sellerId)->first()?->only(['enabled','ip_block','device_block','phone_blacklist','fake_number_detection','repeat_order_block','repeat_order_minutes']) ?? []];
        }
        if (in_array($path, ['api/admin/inventory/counts', 'api/seller/inventory/counts'], true)) return ['label' => 'Stock counts', 'value' => $this->stockCounts($request)];
        if ($path === 'api/admin/homepage/trust-badges') return ['label' => 'Trust badges', 'value' => $this->named(HomepageTrustBadge::query()->orderBy('sort_order')->get(), 'label')];
        if ($path === 'api/admin/homepage/category-cards') return ['label' => 'Category cards', 'value' => $this->named(HomepageCategoryCard::query()->orderBy('sort_order')->get(), 'name')];
        if ($path === 'api/admin/homepage/clients') return ['label' => 'Client logos', 'value' => $this->named(HomepageClient::query()->orderBy('sort_order')->get(), 'name')];
        if ($path === 'api/admin/homepage/banners/reorder') return ['label' => 'Homepage banners', 'value' => $this->named(HomepageBanner::query()->orderBy('sort_order')->get(), 'title')];
        if ($path === 'api/admin/homepage/notices/reorder') return ['label' => 'Homepage notices', 'value' => $this->named(HomepageNotice::query()->orderBy('sort_order')->get(), 'text')];
        if ($path === 'api/admin/product-categories/reorder') return ['label' => 'Category order', 'value' => $this->named(ProductCategory::query()->whereNull('parent_id')->orderBy('sort_order')->get(), 'name')];
        if (preg_match('~^api/admin/homepage/offer-sets/\d+/blocks/reorder$~', $path) && ($set = $request->route('offerSet')) instanceof HomepageOfferSet) return ['label' => 'Offer block order', 'value' => $this->named($set->blocks()->orderBy('slot')->get(), 'title')];
        if (str_ends_with($path, '/delivery-rates') || $path === 'api/admin/platform-delivery-rates') {
            $sellerId = $request->route('seller')?->id ?? ($path === 'api/seller/delivery-rates' ? $this->seller($request)?->id : null);
            $methods = ShippingMethod::query()->where('is_store_option', true)->where('seller_id', $sellerId)->orderBy('sort_order')->get();
            if ($methods->isEmpty() && $sellerId !== null) $methods = SellerShippingRate::query()->where('seller_id', $sellerId)->with('shippingMethod:id,name')->get()->map(fn ($rate) => (object) ['id'=>$rate->shipping_method_id, 'name'=>$rate->shippingMethod?->name, 'charge'=>$rate->charge]);
            return ['label' => 'Delivery options', 'value' => $methods->mapWithKeys(fn ($row) => [(string)$row->id => trim(($row->name ?? 'Delivery').' — ৳'.number_format((float)($row->charge ?? 0), 2))])->all()];
        }
        if ($path === 'api/seller/store') return ['label' => 'Store settings', 'value' => $this->seller($request)->only(['store_name','store_slug','support_email','support_phone','address_line','address_area','address_district','store_address','store_logo'])];
        if ($path === 'api/seller/store-layout') return ['label' => 'Store page layout', 'value' => $this->seller($request)->store_layout ?? []];
        if (in_array($path, ['api/seller/courier/steadfast', 'api/seller/courier/steadfast/delete'], true)) {
            $seller = $this->seller($request);
            return ['label' => 'Courier login', 'value' => ['connected' => $seller->steadfast_connected_at !== null, 'api_key_hint' => $seller->steadfast_api_key ? '••••'.substr((string) $seller->steadfast_api_key, -4) : null]];
        }
        if (str_starts_with($path, 'api/seller/payout-accounts')) return ['label' => 'Payout accounts', 'value' => $this->named(PartnerPayoutAccount::query()->where('seller_id', $this->seller($request)->id)->orderBy('id')->get(), 'account')];
        return null;
    }

    private function named($rows, string $field): array { return $rows->mapWithKeys(fn ($row) => ['id:'.$row->id => (string)$row->{$field}])->all(); }
    private function seller(Request $request): ?Seller
    {
        $user = $request->user() ?? $request->user('sanctum');
        if ($user instanceof Seller) return $user;
        return $user?->seller instanceof Seller ? $user->seller : null;
    }
    private function stockCounts(Request $request): array {
        $items = collect($request->input('items', []));
        $products = Product::query()->whereIn('id', $items->pluck('product_id')->filter()->unique())->get()->keyBy('id');
        $variations = ProductVariation::query()->whereIn('id', $items->pluck('variation_id')->filter()->unique())->get()->keyBy('id');

        return $items->mapWithKeys(function (array $item) use ($products, $variations) {
            $product = $products->get($item['product_id'] ?? null);
            $variationId = $item['variation_id'] ?? null;
            $variation = $variationId ? $variations->get($variationId) : null;
            $quantity = ProductLot::query()->when($variationId, fn ($q) => $q->where('variation_id', $variationId), fn ($q) => $q->where('product_id', $product?->id)->whereNull('variation_id'))->sum('quantity_remaining');
            $name = $product?->name ?? 'Product';
            if ($variation && (int) $variation->product_id === (int) ($product?->id) && ($label = $this->variationLabel($product, $variation)) !== '') $name .= " ({$label})";
            $key = 'id:'.($product?->id ?? 'unknown').':'.($variationId ?? 'simple');
            return [$key => $name.' — '.$quantity.' in stock'];
        })->all();
    }

    /** Match order-line labels and never expose raw internal vv-* option values. */
    private function variationLabel(Product $product, ProductVariation $variation): string {
        $groups = collect($product->option_groups ?? [])->keyBy(fn (array $group) => (string) ($group['key'] ?? ''));
        return collect($variation->attributes ?? [])->map(function ($value, $key) use ($groups): ?string {
            $raw = (string) $value;
            $group = $groups->get((string) $key);
            $label = collect($group['values'] ?? [])->firstWhere('value', $raw)['label'] ?? null;
            if ($label !== null && $label !== '') return (string) $label;
            return preg_match('/^vv-\d+$/i', $raw) ? null : ($raw !== '' ? $raw : null);
        })->filter()->implode(' / ');
    }
}
