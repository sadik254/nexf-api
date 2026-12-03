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
use App\Models\ShippingMethod;
use App\Models\SiteSetting;
use Illuminate\Http\Request;

class SettingsActivitySnapshotService
{
    public function capture(Request $request): ?array
    {
        $path = $request->path();
        if ($path === 'api/admin/homepage/layout') return ['label' => 'Homepage layout', 'value' => SiteSetting::find('home_layout')?->payload ?? []];
        if ($path === 'api/admin/site-info') return ['label' => 'Footer & info', 'value' => SiteSetting::find('footer')?->payload ?? []];
        if ($path === 'api/admin/wallet-rewards') return ['label' => 'Wallet rewards', 'value' => SiteSetting::find('wallet_rewards')?->payload ?? []];
        if (in_array($path, ['api/admin/fraud-guard/settings', 'api/seller/fraud-guard/settings'], true)) {
            $sellerId = $path === 'api/seller/fraud-guard/settings' ? $request->user()?->id : null;
            return ['label' => 'Fraud guard settings', 'value' => FraudGuardSetting::query()->where('seller_id', $sellerId)->first()?->only(['enabled','ip_block','device_block','phone_blacklist','fake_number_detection','repeat_order_block','repeat_order_minutes']) ?? []];
        }
        if ($path === 'api/admin/homepage/trust-badges') return ['label' => 'Trust badges', 'value' => $this->named(HomepageTrustBadge::query()->orderBy('sort_order')->get(), 'label')];
        if ($path === 'api/admin/homepage/category-cards') return ['label' => 'Category cards', 'value' => $this->named(HomepageCategoryCard::query()->orderBy('sort_order')->get(), 'name')];
        if ($path === 'api/admin/homepage/clients') return ['label' => 'Client logos', 'value' => $this->named(HomepageClient::query()->orderBy('sort_order')->get(), 'name')];
        if ($path === 'api/admin/homepage/banners/reorder') return ['label' => 'Homepage banners', 'value' => $this->named(HomepageBanner::query()->orderBy('sort_order')->get(), 'title')];
        if ($path === 'api/admin/homepage/notices/reorder') return ['label' => 'Homepage notices', 'value' => $this->named(HomepageNotice::query()->orderBy('sort_order')->get(), 'text')];
        if ($path === 'api/admin/product-categories/reorder') return ['label' => 'Category order', 'value' => $this->named(ProductCategory::query()->whereNull('parent_id')->orderBy('sort_order')->get(), 'name')];
        if (preg_match('~^api/admin/homepage/offer-sets/\d+/blocks/reorder$~', $path) && ($set = $request->route('offerSet')) instanceof HomepageOfferSet) return ['label' => 'Offer block order', 'value' => $this->named($set->blocks()->orderBy('slot')->get(), 'title')];
        if (str_ends_with($path, '/delivery-rates') || $path === 'api/admin/platform-delivery-rates') {
            $sellerId = $request->route('seller')?->id ?? ($path === 'api/seller/delivery-rates' ? $request->user()?->id : null);
            $methods = ShippingMethod::query()->where('is_store_option', true)->where('seller_id', $sellerId)->orderBy('sort_order')->get();
            if ($methods->isEmpty() && $sellerId !== null) $methods = SellerShippingRate::query()->where('seller_id', $sellerId)->with('shippingMethod:id,name')->get()->map(fn ($rate) => (object) ['id'=>$rate->shipping_method_id, 'name'=>$rate->shippingMethod?->name, 'charge'=>$rate->charge]);
            return ['label' => 'Delivery options', 'value' => $methods->mapWithKeys(fn ($row) => [(string)$row->id => trim(($row->name ?? 'Delivery').' — ৳'.number_format((float)($row->charge ?? 0), 2))])->all()];
        }
        return null;
    }

    private function named($rows, string $field): array { return $rows->mapWithKeys(fn ($row) => ['id:'.$row->id => (string)$row->{$field}])->all(); }
}
