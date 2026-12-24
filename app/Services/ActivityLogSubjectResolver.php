<?php

namespace App\Services;

use App\Models\Admin;
use App\Models\Brand;
use App\Models\Coupon;
use App\Models\Customer;
use App\Models\DeliveryGroup;
use App\Models\FraudGuardBlock;
use App\Models\FraudGuardRule;
use App\Models\HomepageBanner;
use App\Models\HomepageBannerSet;
use App\Models\HomepageNotice;
use App\Models\HomepageOfferBlock;
use App\Models\HomepageOfferSet;
use App\Models\MarketingGroup;
use App\Models\LandingPage;
use App\Models\MediaAsset;
use App\Models\Order;
use App\Models\PartnerWithdrawal;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductCollection;
use App\Models\ProductLot;
use App\Models\ProductVariation;
use App\Models\Reseller;
use App\Models\Seller;
use App\Models\SellerPromotion;
use App\Models\SellerStaff;
use App\Models\ShippingMethod;
use App\Models\SizeChart;
use App\Models\SupportTicket;
use App\Models\Tag;
use Illuminate\Database\Eloquent\Model;
use Symfony\Component\HttpFoundation\Response;

/** Finds a freshly-created model from the successful API response for audit logging. */
class ActivityLogSubjectResolver
{
    /** @var array<string, class-string<Model>> */
    private const MODELS = [
        'admins' => Admin::class, 'brands' => Brand::class, 'product-brands' => Brand::class, 'customers' => Customer::class,
        'collections' => ProductCollection::class, 'coupons' => Coupon::class, 'delivery-groups' => DeliveryGroup::class,
        'fraud-guard/blocks' => FraudGuardBlock::class, 'fraud-guard/rules' => FraudGuardRule::class,
        'homepage/banners' => HomepageBanner::class, 'homepage/banner-sets' => HomepageBannerSet::class, 'homepage/notices' => HomepageNotice::class,
        'homepage/offer-sets' => HomepageOfferSet::class, 'marketing-groups' => MarketingGroup::class, 'landing-pages' => LandingPage::class,
        'media' => MediaAsset::class, 'orders' => Order::class, 'payouts/withdraw' => PartnerWithdrawal::class, 'payment-methods' => PaymentMethod::class,
        'product-categories' => ProductCategory::class, 'product-category-options' => ProductCategory::class,
        'products/variations' => ProductVariation::class, 'products/lots' => ProductLot::class,
        'products' => Product::class, 'promotions' => SellerPromotion::class, 'resellers' => Reseller::class, 'seller-promotions' => SellerPromotion::class,
        'seller-staff' => SellerStaff::class, 'staff' => SellerStaff::class, 'sellers' => Seller::class, 'shipping-methods' => ShippingMethod::class,
        'size-charts' => SizeChart::class, 'support-tickets' => SupportTicket::class, 'tags' => Tag::class, 'product-tags' => Tag::class,
    ];

    public function fromResponse(string $path, Response $response): ?Model
    {
        if ($response->getStatusCode() < 200 || $response->getStatusCode() >= 300) return null;
        $class = $this->modelFor($path);
        if (! $class) return null;
        $decoded = json_decode($response->getContent(), true);
        if (! is_array($decoded)) return null;
        $id = $this->findId($decoded);
        return $id ? $class::query()->find($id) : null;
    }

    public function supportsPath(string $path): bool
    {
        if (str_ends_with($path, 'media/trash/empty')) return false;
        return $this->modelFor($path) !== null;
    }

    /** @return class-string<Model>|null */
    private function modelFor(string $path): ?string
    {
        $path = preg_replace('~^api/(?:admin|seller)/~', '', $path) ?? $path;
        $prefixes = array_keys(self::MODELS);
        usort($prefixes, fn (string $left, string $right) => strlen($right) <=> strlen($left));
        foreach ($prefixes as $prefix) {
            $model = self::MODELS[$prefix];
            if ($path === $prefix || str_starts_with($path, $prefix.'/')) return $model;
        }
        return null;
    }

    private function findId(array $payload): ?int
    {
        foreach (['product', 'order', 'coupon', 'collection', 'admin', 'seller', 'staff', 'asset', 'media', 'size_chart', 'ticket', 'promotion', 'delivery_group', 'marketing_group', 'payment_method', 'shipping_method', 'brand', 'tag', 'category', 'data'] as $key) {
            if (isset($payload[$key]['id']) && is_numeric($payload[$key]['id'])) return (int) $payload[$key]['id'];
        }
        return isset($payload['id']) && is_numeric($payload['id']) ? (int) $payload['id'] : null;
    }
}
