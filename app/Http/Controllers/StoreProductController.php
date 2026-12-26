<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductCollection;
use App\Models\Review;
use App\Models\Seller;
use App\Models\SiteSetting;
use App\Models\Store;
use App\Services\FreeDeliveryProductService;
use App\Services\ProductHtmlSanitizer;
use App\Services\ProductVideoThumbnailService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class StoreProductController extends Controller
{
    /** @var array<string, float> */
    private array $videoThumbnails = [];

    public function __construct(
        private readonly FreeDeliveryProductService $freeDelivery,
        private readonly ProductVideoThumbnailService $videoThumbnailService,
    )
    {
    }

    public function indexAll(Request $request): JsonResponse
    {
        $query = $this->baseStoreQuery();
        $this->applySearchFilters($query, $request);
        $this->applyHomepageFilter($query, $request);
        if ($request->filled('collection')) {
            $value = (string) $request->query('collection');
            $id = ctype_digit($value) ? (int) $value : ProductCollection::where('slug', $value)->value('id');
            $query->whereIn('products.id', DB::table('collection_product')->select('product_id')
                ->where('product_collection_id', $id ?? -1));
        }

        return $this->paginateProducts($query, $request);
    }

    public function stores(): JsonResponse
    {
        $sellers = Seller::where('status', 'approved')->where('is_active', true)
            ->withCount(['products as products_count' => fn ($products) => $products->where('status', 'active')])
            ->orderByDesc('is_featured')->orderBy('store_name')->get()
            ->map(fn ($seller) => $this->transformSellerStore($seller));

        return response()->json($sellers->prepend($this->transformHouseStore())->values());
    }

    public function storeProfile(string $slug): JsonResponse
    {
        if ($slug === 'admin') {
            return response()->json($this->transformHouseStore());
        }
        $seller = Seller::where('store_slug', $slug)->where('status', 'approved')->where('is_active', true)
            ->withCount(['products as products_count' => fn ($products) => $products->where('status', 'active')])
            ->firstOrFail();

        return response()->json($this->transformSellerStore($seller));
    }

    private function transformHouseStore(): array
    {
        $reviews = Review::query()->where('status', 'approved')->whereHas('product', fn ($products) => $products->whereNull('seller_id')->where('owner_unassigned', false)->where('status', 'active'));
        $reviewCount = (clone $reviews)->count();
        $positiveCount = (clone $reviews)->where('rating', '>=', 4)->count();
        $store = Store::primary();

        return [
            'type' => 'admin', 'name' => $store?->name ?? config('app.name'), 'slug' => 'admin',
            'logo' => $store?->logo, 'image' => null, 'location' => $store?->store_address, 'joined_at' => $store?->created_at?->toDateString(),
            'products_count' => Product::query()->whereNull('seller_id')->where('owner_unassigned', false)->where('status', 'active')->count(),
            'rating_summary' => [
                'average' => $reviewCount ? round((float) (clone $reviews)->avg('rating'), 2) : null,
                'review_count' => $reviewCount,
                'sold_count' => (int) OrderItem::query()->whereNull('seller_id')->where('fulfillment_status', 'delivered')
                    ->whereHas('order', fn ($orders) => $orders->whereIn('status', ['delivered', 'completed']))->sum('quantity'),
            ],
            'performance' => [
                'positive_rating_percentage' => $reviewCount ? round($positiveCount / $reviewCount * 100, 1) : null,
                'on_time_shipping_percentage' => $this->onTimeShippingPercentage(null),
                'chat_response_percentage' => null,
            ],
        ];
    }

    private function transformSellerStore(Seller $seller): array
    {
        $reviews = Review::where('status', 'approved')->whereHas('product', fn ($products) => $products->where('seller_id', $seller->id)->where('status', 'active'));
        $count = (clone $reviews)->count();
        $positiveCount = (clone $reviews)->where('rating', '>=', 4)->count();
        $customerChats = $seller->storeChats()->whereHas('messages', fn ($messages) => $messages->where('author_type', 'customer'));
        $chatCount = (clone $customerChats)->count();
        $repliedChats = (clone $customerChats)->whereHas('messages', fn ($messages) => $messages->whereIn('author_type', ['seller', 'seller_staff']))->count();

        return [
            'type' => 'seller', 'id' => $seller->id, 'name' => $seller->store_name,
            'slug' => $seller->store_slug, 'logo' => $seller->store_logo, 'image' => $seller->store_image,
            'is_featured' => (bool) $seller->is_featured,
            'location' => $seller->city ? trim($seller->city.($seller->country ? ', '.$seller->country : '')) : null,
            'joined_at' => $seller->created_at?->toDateString(),
            'products_count' => (int) ($seller->products_count ?? $seller->products()->where('status', 'active')->count()),
            'rating_summary' => ['average' => $count ? round((float) (clone $reviews)->avg('rating'), 2) : null, 'review_count' => $count,
                'sold_count' => (int) $seller->orderItems()->where('fulfillment_status', 'delivered')->whereHas('order', fn ($orders) => $orders->whereIn('status', ['delivered', 'completed']))->sum('quantity')],
            'performance' => ['positive_rating_percentage' => $count ? round($positiveCount / $count * 100, 1) : null,
                'on_time_shipping_percentage' => $this->onTimeShippingPercentage($seller->id),
                'chat_response_percentage' => $chatCount ? round($repliedChats / $chatCount * 100, 1) : null],
        ];
    }

    private function onTimeShippingPercentage(?int $sellerId): ?float
    {
        $items = OrderItem::query()->where('seller_id', $sellerId)->where('fulfillment_status', 'delivered')->whereNotNull('shipped_at')->whereNotNull('delivered_at')->get(['shipped_at', 'delivered_at']);
        if ($items->isEmpty()) {
            return null;
        }

        return round($items->filter(fn ($item) => $item->delivered_at->lessThanOrEqualTo($item->shipped_at->copy()->addDays(3)))->count() / $items->count() * 100, 1);
    }

    public function marketplaceStats(): JsonResponse
    {
        return response()->json([
            'sellers' => Seller::where('status', 'approved')->where('is_active', true)->count(),
            'products' => $this->baseStoreQuery()->count(),
            'customers' => Customer::count(),
            // The order schema only retains free-form addresses; coverage cannot be inferred reliably.
            'districts' => null,
        ]);
    }

    public function homepageProducts(Request $request, string $section): JsonResponse
    {
        $sections = SiteSetting::find('home_layout')?->payload ?? config('site-content.home_layout');
        $settings = collect($sections)->firstWhere('id', $section);
        abort_unless($settings && $settings['enabled'], 404);
        $tab = $request->validate(['tab' => ['sometimes', 'in:top,new']])['tab'] ?? ($settings['type'] === 'newArrivals' ? 'new' : 'top');

        return $this->resolveHomepageProducts($settings, $tab);
    }

    public function previewHomepageProducts(Request $request): JsonResponse
    {
        abort_unless($request->user() instanceof Admin, 403);
        $data = $request->validate([
            'type' => ['required', 'in:trending,newArrivals,collection,featured'],
            'tab' => ['sometimes', 'in:top,new'], 'topSource' => ['sometimes', 'in:auto,picked'], 'newSource' => ['sometimes', 'in:auto,picked'],
            'showNewArrivals' => ['sometimes', 'boolean'], 'showTrending' => ['sometimes', 'boolean'], 'source' => ['sometimes', 'in:products,collection,category,tag'],
            'sourceValue' => ['sometimes', 'nullable', 'string', 'max:255'], 'collection_id' => ['sometimes', 'nullable', 'integer'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
            'productIds' => ['sometimes', 'array', 'max:100'], 'productIds.*' => ['integer'],
            'topProductIds' => ['sometimes', 'array', 'max:100'], 'topProductIds.*' => ['integer'],
            'newProductIds' => ['sometimes', 'array', 'max:100'], 'newProductIds.*' => ['integer'],
        ]);

        return $this->resolveHomepageProducts($data, $data['tab'] ?? ($data['type'] === 'newArrivals' ? 'new' : 'top'));
    }

    private function resolveHomepageProducts(array $settings, string $tab): JsonResponse
    {
        $query = $this->baseStoreQuery();
        $ids = null;
        if (in_array($settings['type'], ['trending', 'newArrivals'], true)) {
            if ($tab === 'new' && ($settings['showNewArrivals'] ?? true) === false) {
                return response()->json([]);
            }
            if ($tab === 'top' && $settings['type'] === 'newArrivals' && ($settings['showTrending'] ?? true) === false) {
                return response()->json([]);
            }
            $source = $tab === 'new' ? ($settings['newSource'] ?? 'auto') : ($settings['topSource'] ?? 'auto');
            if ($source === 'picked') {
                $ids = $settings[$tab === 'new' ? 'newProductIds' : 'topProductIds'] ?? [];
            } elseif ($tab === 'top') {
                $query->withSum(['orderItems as homepage_sales' => fn ($items) => $items->where('fulfillment_status', 'delivered')->whereHas('order', fn ($orders) => $orders->whereIn('status', ['delivered', 'completed']))], 'quantity')->orderByDesc('homepage_sales');
            }
        } elseif ($settings['type'] === 'featured') {
            $ids = $settings['productIds'] ?? [];
        } elseif ($settings['type'] === 'collection') {
            $source = $settings['source'] ?? 'collection';
            $value = $settings['sourceValue'] ?? $settings['collection_id'] ?? null;
            if ($source === 'products') {
                $ids = $settings['productIds'] ?? [];
            } elseif ($source === 'category') {
                $query->whereHas('category', fn ($category) => $category->where('slug', $value)->orWhereHas('parent', fn ($parent) => $parent->where('slug', $value)));
            } elseif ($source === 'tag') {
                $query->whereHas('tags', fn ($tags) => $tags->where('slug', $value));
            } else {
                $query->whereIn('products.id', DB::table('collection_product')->select('product_id')->where('product_collection_id', $value));
            }
        } else {
            abort(422, 'This block does not contain products.');
        }
        if ($ids !== null) {
            $query->whereIn('products.id', $ids);
            if ($ids) {
                $cases = collect($ids)->map(fn ($id, $position) => 'WHEN '.(int) $id.' THEN '.(int) $position)->join(' ');
                $query->orderByRaw('CASE products.id '.$cases.' END');
            }
        } else {
            $query->latest('products.created_at');
        }

        $products = $query->limit($settings['limit'] ?? (in_array($settings['type'], ['trending', 'newArrivals'], true) ? 10 : 12))->get();
        $this->primeVideoThumbnails($products);

        return response()->json($products->map(fn ($product) => $this->transformProduct($product)));
    }

    public function testimonials(Request $request): JsonResponse
    {
        $request->validate(['ids' => ['sometimes', 'string', 'max:1000', 'regex:/^\d+(,\d+)*$/']]);
        $ids = $request->filled('ids') ? array_values(array_unique(array_map('intval', explode(',', $request->query('ids'))))) : null;
        $query = Review::query()->where('status', 'approved')->whereNotNull('comment')
            ->whereHas('product', fn ($q) => $q->where('status', 'active')->availableForSale()->where(fn ($visible) => $visible->whereNull('seller_id')->orWhereHas('seller', fn ($seller) => $seller->where('status', 'approved')->where('is_active', true))))
            ->with(['customer:id,name,profile_picture', 'product:id,name,slug']);
        if ($ids !== null) {
            $cases = collect($ids)->map(fn ($id, $position) => 'WHEN '.$id.' THEN '.$position)->join(' ');
            $query->whereIn('id', $ids)->orderByRaw('CASE reviews.id '.$cases.' END');
        } else {
            $query->latest()->limit(12);
        }
        $reviews = $query->get();

        return response()->json($reviews->map(fn ($review) => [
            'id' => $review->id, 'rating' => $review->rating, 'body' => $review->comment,
            'author' => $review->customer?->name ?? 'Customer', 'avatar' => $review->customer?->profile_picture,
            'purchased' => $review->product?->name, 'product_slug' => $review->product?->slug, 'verified' => $review->order_item_id !== null,
        ]));
    }

    public function show(string $product): JsonResponse
    {
        $product = $this->baseStoreQuery(true)
            ->where('slug', $product)
            ->firstOrFail();
        $this->primeVideoThumbnails([$product]);

        return response()->json($this->transformProduct($product));
    }

    public function reviews(string $product, Request $request): JsonResponse
    {
        $product = Product::where('slug', $product)->whereIn('status', ['active', 'unlisted'])->firstOrFail();
        $perPage = max(1, min((int) $request->query('per_page', 10), 50));

        return response()->json($product->reviews()->where('status', 'approved')->with(['customer:id,name,profile_picture', 'orderItem:id,order_id,product_id,product_slug,variation_attributes,variation_labels,variation_image,line_image,bundle_label,bundle_source_label,bundle_source_size,bundle_items,product_name,product_thumbnail', 'orderItem.order:id', 'orderItem.order.items:id,order_id,product_id,product_slug,variation_attributes,variation_labels,variation_image,line_image,bundle_label,bundle_source_label,bundle_source_size,bundle_items,quantity'])->withCount(['likes', 'responseLikes'])->latest()->paginate($perPage)->through(fn ($review) => ['id' => $review->id, 'rating' => $review->rating, 'comment' => $review->comment, 'customer_name' => $review->customer?->name, 'avatar' => $review->customer?->profile_picture, 'images' => $review->images ?? [], 'videos' => $review->videos ?? [], 'likes' => $review->likes_count, 'verified' => $review->order_item_id !== null, 'purchased_variant' => $review->orderItem?->variation_attributes, 'purchased_variant_labels' => $review->orderItem?->variation_labels, 'purchased_variants' => $review->orderItem?->order?->items->where('product_id', $review->product_id)->sortBy('id')->map(fn ($item) => ['order_item_id' => $item->id, 'variation_attributes' => $item->variation_attributes, 'variation_labels' => $item->variation_labels, 'variation_image' => $item->variation_image, 'line_image' => $item->line_image, 'bundle_label' => $item->bundle_label, 'bundle_source_label' => $item->bundle_source_label, 'bundle_source_size' => $item->bundle_source_size, 'bundle_items' => $item->bundle_items, 'quantity' => $item->quantity])->values()->all() ?? [], 'media_details' => $review->media_details, 'seller_response_likes' => $review->response_likes_count, 'seller_response' => $review->seller_response, 'seller_responded_at' => $review->seller_responded_at?->toDateString(), 'created_at' => $review->created_at?->toDateString()]));
    }

    public function indexByCategory(ProductCategory $category, Request $request): JsonResponse
    {
        $categoryIds = $category->children()->pluck('id')->prepend($category->id);
        $query = $this->baseStoreQuery()
            ->where(function (Builder $products) use ($categoryIds) {
                $products->whereIn('products.category_id', $categoryIds)
                    ->orWhereHas('categoryPlacements', fn (Builder $placements) => $placements->whereIn('category_id', $categoryIds));
            });

        return $this->paginateProducts($query, $request);
    }

    public function indexBySeller(Seller $seller, Request $request): JsonResponse
    {
        $query = Product::query()
            ->where('status', 'active')
            ->where('seller_id', $seller->id)
            ->whereHas('seller', function (Builder $q) {
                $q->where('status', 'approved')->where('is_active', true);
            });
        if ($request->filled('exclude')) {
            $query->where('slug', '!=', $request->query('exclude'));
        }
        if ($request->filled('limit')) {
            $request->merge(['per_page' => min((int) $request->query('limit'), 100)]);
        }

        $this->applyCommonEagerLoads($query);
        $this->applySearchFilters($query, $request);
        $this->applyPriceStockSubselects($query);

        return $this->paginateProducts($query, $request);
    }

    public function indexAdminStore(Request $request): JsonResponse
    {
        $query = Product::query()
            ->where('status', 'active')
            ->whereNull('seller_id');
        if ($request->filled('exclude')) {
            $query->where('slug', '!=', $request->query('exclude'));
        }
        if ($request->filled('limit')) {
            $request->merge(['per_page' => min((int) $request->query('limit'), 100)]);
        }

        $this->applyCommonEagerLoads($query);
        $this->applySearchFilters($query, $request);
        $this->applyPriceStockSubselects($query);

        return $this->paginateProducts($query, $request);
    }

    private function baseStoreQuery(bool $directLink = false): Builder
    {
        $query = Product::query()
            ->whereIn('status', $directLink ? ['active', 'unlisted'] : ['active'])->availableForSale()
            ->where(function (Builder $q) {
                $q->whereNull('seller_id')
                    ->orWhereHas('seller', function (Builder $sq) {
                        $sq->where('status', 'approved')->where('is_active', true);
                    });
            });

        $this->applyCommonEagerLoads($query);
        $this->applyPriceStockSubselects($query);

        return $query;
    }

    private function paginateProducts(Builder $query, Request $request): JsonResponse
    {
        $perPage = (int) $request->query('per_page', 20);
        $perPage = max(1, min($perPage, 100));

        $products = $request->filled('homepage')
            ? $query->orderBy('homepage_sort_order')->latest()->paginate($perPage)
            : $query->latest()->paginate($perPage);

        $this->primeVideoThumbnails($products->getCollection());
        $products->getCollection()->transform(function (Product $product) {
            return $this->transformProduct($product);
        });

        return response()->json($products);
    }

    private function transformProduct(Product $product): array
    {
        $platformStore = Store::primary();
        $store = $product->seller_id === null
            ? [
                'type' => 'admin',
                'name' => $platformStore?->name ?? config('app.name'),
                'slug' => 'admin',
                'logo' => $platformStore?->logo,
                'image' => null,
            ]
            : $this->transformSellerStore($product->seller);

        $availableQuantity = (int) ($product->available_quantity ?? 0);
        $currentPrice = $product->default_selling_price !== null ? (string) $product->default_selling_price : null;
        $compareAt = $product->compare_at_price !== null ? (string) $product->compare_at_price : null;
        $approvedReviews = $product->reviews()->where('status', 'approved');
        $ratingCount = (int) (clone $approvedReviews)->count();
        $averageRating = $ratingCount ? round((float) (clone $approvedReviews)->avg('rating'), 2) : null;
        $soldCount = (int) $product->orderItems()->where('fulfillment_status', 'delivered')->whereHas('order', fn ($q) => $q->whereIn('status', ['delivered', 'completed']))->sum('quantity');

        $variations = [];
        $priceFrom = null;
        $priceTo = null;

        if ($product->product_type === 'variable') {
            $variations = $product->variations->map(function ($v) use ($product) {
                return [
                    'id' => $v->id,
                    'sku' => $v->sku,
                    'attributes' => $v->attributes,
                    'current_selling_price' => $v->default_selling_price !== null ? (string) $v->default_selling_price : ($product->default_selling_price !== null ? (string) $product->default_selling_price : null),
                    'available_quantity' => (int) ($v->available_quantity ?? 0),
                    'in_stock' => ((int) ($v->available_quantity ?? 0)) > 0,
                    'image_url' => $v->image_url,
                ];
            })->values()->all();

            $prices = collect($variations)
                ->filter(fn ($v) => $v['current_selling_price'] !== null)
                ->map(fn ($v) => (float) $v['current_selling_price'])
                ->values();

            if ($prices->isNotEmpty()) {
                $priceFrom = (string) $prices->min();
                $priceTo = (string) $prices->max();
            }

            $availableQuantity = (int) collect($variations)->sum('available_quantity');
            $currentPrice = $priceFrom;
        }

        $discountAmount = $compareAt !== null && $currentPrice !== null && (float) $compareAt > (float) $currentPrice ? number_format((float) $compareAt - (float) $currentPrice, 2, '.', '') : null;
        $discount = $discountAmount === null ? null : ['amount' => $discountAmount, 'percentage' => (int) round(((float) $discountAmount / (float) $compareAt) * 100)];

        return [
            'id' => $product->id,
            'name' => $product->name,
            'slug' => $product->slug,
            'seo_title' => $product->seo_title,
            'seo_description' => $product->seo_description,
            'description' => app(ProductHtmlSanitizer::class)->clean($product->description),
            'specifications' => $product->specifications ?? [],
            'specification_tables' => $product->specification_tables ?? [],
            'product_type' => $product->product_type,
            'audience' => $product->audience,
            'color' => $product->color,
            'status' => $product->status,
            'thumbnail' => $product->thumbnail,
            'gallery' => $product->gallery,
            'main_photos' => $product->main_photos ?? [],
            'main_videos' => $product->main_videos ?? [],
            'category_placements' => $product->categoryPlacements->map(fn ($placement) => [
                'category_id' => $placement->category_id,
                'category' => $placement->category ? [
                    'id' => $placement->category->id,
                    'name' => $placement->category->name,
                    'slug' => $placement->category->slug,
                    'parent_id' => $placement->category->parent_id,
                    'parent' => $placement->category->parent ? ['slug' => $placement->category->parent->slug] : null,
                ] : null,
                'photos' => $placement->photos ?? [],
                'videos' => $placement->videos ?? [],
            ])->values()->all(),
            'videos' => $product->videos ?? [],
            'video_thumbnails' => collect($product->videos ?? [])
                ->filter(fn ($url) => isset($this->videoThumbnails[$url]))
                ->mapWithKeys(fn ($url) => [$url => $this->videoThumbnails[$url]])
                ->all(),
            'weight_kg' => $product->weight_kg,
            'image_variants' => $product->image_variants,
            'category' => $product->category ? [
                'id' => $product->category->id,
                'name' => $product->category->name,
                'slug' => $product->category->slug,
            ] : null,
            'brand' => $product->brand?->name,
            'tags' => $product->tags->pluck('slug')->values()->all(),
            'store' => $store,
            'compare_at_price' => $compareAt,
            'discount' => $discount,
            'free_delivery' => $this->freeDelivery->appliesTo($product),
            'rating_summary' => ['average' => $averageRating, 'review_count' => $ratingCount, 'sold_count' => $soldCount],
            'option_groups' => $this->optionGroups($product),
            'size_chart' => $product->sizeChart ? $product->sizeChart->only(['id', 'name', 'url', 'unit', 'audience', 'category_slug', 'subcategory_slug', 'columns', 'rows', 'note']) : null,
            'current_selling_price' => $currentPrice,
            'price_from' => $priceFrom,
            'price_to' => $priceTo,
            'available_quantity' => $availableQuantity,
            'in_stock' => $availableQuantity > 0,
            'variations' => $variations,
            'bundles_only' => (bool) $product->bundles_only,
            'bundles' => $product->bundles->map(fn ($bundle) => [
                'id' => $bundle->id,
                'label' => $bundle->label,
                'mode' => $bundle->mode,
                'size' => $bundle->size,
                'price' => $bundle->price,
                'compare_at_price' => $bundle->compare_at_price,
                'items' => $bundle->items->map(fn ($item) => ['attributes' => $item->attributes, 'quantity' => $item->quantity])->values(),
            ])->values(),
        ];
    }

    private function optionGroups(Product $product): array
    {
        if ($product->option_groups) {
            return $product->option_groups;
        }
        $values = [];
        foreach ($product->variations as $variation) {
            foreach (($variation->attributes ?? []) as $key => $value) {
                $values[$key][(string) $value] = ['value' => (string) $value, 'label' => (string) $value] + (strtolower($key) === 'color' ? ['swatch' => null] : []);
            }
        }

        return collect($values)->map(fn ($items, $key) => ['key' => $key, 'label' => ucwords(str_replace('_', ' ', $key)), 'display_type' => strtolower($key) === 'color' ? 'swatch' : 'button', 'values' => array_values($items)])->values()->all();
    }

    /** @param iterable<Product> $products */
    private function primeVideoThumbnails(iterable $products): void
    {
        $this->videoThumbnails = $this->videoThumbnailService->forProducts($products);
    }

    private function applyCommonEagerLoads(Builder $query): void
    {
        $query->with([
            'category:id,name,slug',
            'categoryPlacements.category.parent:id,slug',
            'collections:id',
            'brand:id,name,slug',
            'tags:id,name,slug',
            'seller:id,store_name,store_slug,store_logo,store_image,city,country,created_at,positive_rating_percentage,on_time_shipping_percentage,chat_response_percentage',
            'sizeChart',
            'variations' => function ($q) {
                $q->select(['id', 'product_id', 'sku', 'attributes', 'image_url', 'default_selling_price'])
                    ->selectSub($this->variationAvailableQtySubquery(), 'available_quantity');
            },
            'bundles.items',
        ]);
    }

    private function applySearchFilters(Builder $query, Request $request): void
    {
        $request->validate(['brand' => ['sometimes', 'string', 'max:255'], 'tag' => ['sometimes', 'string', 'max:255']]);
        if ($request->filled('brand')) {
            $query->whereHas('brand', fn (Builder $brand) => $brand->where('slug', $request->query('brand')));
        }
        if ($request->filled('tag')) {
            $query->whereHas('tags', fn (Builder $tag) => $tag->where('slug', $request->query('tag')));
        }
        $search = (string) $request->query('search', '');
        if ($search !== '') {
            $query->where(function (Builder $q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%")
                    ->orWhereHas('brand', fn (Builder $brand) => $brand->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('tags', fn (Builder $tag) => $tag->where('name', 'like', "%{$search}%"));
            });
        }
    }

    private function applyHomepageFilter(Builder $query, Request $request): void
    {
        $column = match ($request->query('homepage')) {
            'trending' => 'homepage_trending',
            'new_arrival' => 'homepage_new_arrival',
            'featured' => 'homepage_featured',
            default => null,
        };
        if ($column) {
            $query->where($column, true);
        }
    }

    private function applyPriceStockSubselects(Builder $query): void
    {
        $query->select([
            'id',
            'seller_id',
            'category_id',
            'brand_id',
            'name',
            'slug',
            'seo_title',
            'seo_description',
            'description',
            'specifications',
            'specification_tables',
            'product_type',
            'status',
            'thumbnail',
            'gallery',
            'main_photos',
            'main_videos',
            'compare_at_price', 'option_groups', 'size_chart_id', 'audience', 'color', 'bundles_only', 'videos', 'weight_kg',
            'default_selling_price',
            'homepage_trending', 'homepage_new_arrival', 'homepage_featured', 'homepage_sort_order',
        ])->selectSub($this->productAvailableQtySubquery(), 'available_quantity');
    }

    private function productAvailableQtySubquery(): QueryBuilder
    {
        return DB::table('product_lots')
            ->selectRaw('coalesce(sum(quantity_remaining), 0)')
            ->whereColumn('product_lots.product_id', 'products.id');
    }

    private function variationAvailableQtySubquery(): QueryBuilder
    {
        return DB::table('product_lots')
            ->selectRaw('coalesce(sum(quantity_remaining), 0)')
            ->whereColumn('product_lots.variation_id', 'product_variations.id');
    }
}
