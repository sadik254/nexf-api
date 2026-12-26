<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\ProductLotMovement;
use App\Services\RestockAlertService;
use App\Models\Seller;
use App\Models\SellerStaff;
use App\Models\SizeChart;
use App\Services\SizeChartAccessService;
use App\Models\MediaAsset;
use App\Services\ProductHtmlSanitizer;
use App\Services\MediaUploadService;
use App\Services\ProductBundleService;
use App\Services\ProductVideoThumbnailService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ProductController extends Controller
{
    public function __construct(private readonly ProductVideoThumbnailService $videoThumbnailService)
    {
    }

    public function indexAdminStore(Request $request): JsonResponse
    {
        $actor = $request->user();
        $perPage = (int) $request->query('per_page', 25);
        $perPage = max(1, min($perPage, 100));

        if (!$actor instanceof Admin) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $query = Product::query()
            ->with(['category', 'brand', 'tags', 'seller', 'variations', 'bundles.items', 'categoryPlacements.category.parent'])
            ->latest();

        // The product list can show the whole marketplace. Other callers keep
        // the existing admin-store default unless they explicitly opt in.
        if ($actor->isHouseStaff()) {
            $sellerIds = $this->houseDeliveryGroupSellerIds();
            $query->where(fn ($products) => $products->whereNull('seller_id')->orWhereIn('seller_id', $sellerIds));
        } elseif ($request->query('scope') === 'all' && in_array($actor->role, ['super_admin', 'admin'], true)) {
            if ($request->query('seller_id') === 'house') $query->whereNull('seller_id');
            elseif ($request->filled('seller_id')) $query->where('seller_id', (int) $request->query('seller_id'));
        } else {
            $query->whereNull('seller_id');
        }
        $this->withListMetrics($query);

        return response()->json($this->paginateProductList($query, $request, $perPage));
    }

    public function indexSellerProductsForAdmin(Seller $seller, Request $request): JsonResponse
    {
        $actor = $request->user();
        $perPage = (int) $request->query('per_page', 25);
        $perPage = max(1, min($perPage, 100));

        if (!$actor instanceof Admin) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        abort_if($actor->isHouseStaff(), 404);

        $query = Product::query()
            ->with(['category', 'brand', 'tags', 'seller', 'variations', 'bundles.items', 'categoryPlacements.category.parent'])
            ->where('seller_id', $seller->id)
            ->latest();
        $this->withListMetrics($query);

        return response()->json($this->paginateProductList($query, $request, $perPage));
    }

    public function indexSellerSelf(Request $request): JsonResponse
    {
        $actor = $request->user();
        $perPage = (int) $request->query('per_page', 25);
        $perPage = max(1, min($perPage, 100));

        if (!$actor instanceof Seller) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        $sellerIds = app(\App\Services\SharedDeliveryAccessService::class)->productSellerIds($actor);
        $query = Product::query()
            ->with(['category', 'brand', 'tags', 'seller', 'variations', 'bundles.items', 'categoryPlacements.category.parent'])
            ->whereIn('seller_id', $sellerIds)
            ->latest();
        $this->withListMetrics($query);

        return response()->json($this->paginateProductList($query, $request, $perPage));
    }

    public function show(Product $product, Request $request): JsonResponse
    {
        $this->authorizeProductRead($product, $request->user());
        return response()->json($this->redactProductPayload($this->productForEditor($product, $request->user()), $request));
    }

    public function showSellerProductForAdmin(Seller $seller, Product $product, Request $request): JsonResponse
    {
        $actor = $request->user();
        if (!$actor instanceof Admin) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }
        abort_if($actor->isHouseStaff(), 404);

        if ((int) $product->seller_id !== (int) $seller->id) {
            return response()->json(['message' => 'Product does not belong to seller.'], 422);
        }

        return response()->json($this->redactProductPayload($this->productForEditor($product, $request->user()), $request));
    }

    private function productForEditor(Product $product, $viewer): array
    {
        $product->load(['category', 'brand', 'tags', 'seller', 'variations', 'bundles.items', 'categoryPlacements.category.parent']);
        $videoThumbnails = $this->videoThumbnailService->forProducts([$product]);
        $costLot = ProductLot::query()
            ->when($product->product_type === 'variable',
                fn ($query) => $query->whereIn('variation_id', $product->variations->pluck('id')),
                fn ($query) => $query->where('product_id', $product->id)->whereNull('variation_id'))
            ->where('quantity_remaining', '>', 0)->orderByRaw('received_at is null')->orderBy('received_at')->orderBy('id')->first();
        $this->attachCreators(collect([$product]), $viewer);

        return array_merge($product->toArray(), [
            'video_thumbnails' => $this->videoThumbnailsFor($product, $videoThumbnails),
            'current_buying_price' => $costLot?->buying_price,
            'available_quantity' => (int) ProductLot::query()
                ->when($product->product_type === 'variable',
                    fn ($query) => $query->whereIn('variation_id', $product->variations->pluck('id')),
                    fn ($query) => $query->where('product_id', $product->id)->whereNull('variation_id'))
                ->sum('quantity_remaining'),
        ]);
    }

    public function updateSellerProductForSuperAdmin(Seller $seller, Product $product, Request $request): JsonResponse
    {
        $actor = $request->user();
        if (!$actor instanceof Admin) return response()->json(['message' => 'Forbidden.'], 403);
        abort_if($actor->isHouseStaff(), 404);
        if ((int) $product->seller_id !== (int) $seller->id) return response()->json(['message' => 'Product does not belong to seller.'], 422);
        return $this->update($request, $product, true);
    }

    public function destroySellerProductForSuperAdmin(Seller $seller, Product $product, Request $request): JsonResponse
    {
        $actor = $request->user();
        if (!$actor instanceof Admin) return response()->json(['message' => 'Forbidden.'], 403);
        abort_if($actor->isHouseStaff(), 404);
        if ((int) $product->seller_id !== (int) $seller->id) return response()->json(['message' => 'Product does not belong to seller.'], 422);
        if ($product->orderItems()->exists()) return response()->json(['message' => 'Products referenced by orders cannot be deleted. Mark inactive instead.'], 422);
        $product->delete();
        return response()->json(['message' => 'Seller product deleted successfully.']);
    }

    public function store(Request $request): JsonResponse
    {
        $actor = $request->user();

        $data = $request->validate([
            'seller_id' => ['nullable', 'integer', 'exists:sellers,id'],
            'category_id' => ['required', 'integer', 'exists:product_categories,id'],
            'brand_id' => ['nullable', 'integer', 'exists:brands,id'],
            'tag_ids' => ['nullable', 'array'],
            'tag_ids.*' => ['integer', 'distinct', 'exists:tags,id'],
            'clear_tags' => ['sometimes', 'boolean'],
            'name' => ['required', 'string', 'max:255'],
            'slug' => ['nullable', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('products', 'slug')],
            'sku' => ['nullable', 'string', 'max:100', Rule::unique('products', 'sku')],
            'seo_title' => ['nullable', 'string', 'max:70'],
            'seo_description' => ['nullable', 'string', 'max:170'],
            'description' => ['nullable', 'string'],
            'specifications' => ['nullable', 'array'],
            'specification_tables' => ['nullable', 'array'],
            'specifications.*' => ['array'],
            'specification_tables.*' => ['array'],
            'specification_tables.*.rows.*' => ['array'],
            'specification_tables.*.title' => ['nullable', 'string', 'max:120'],
            'specification_tables.*.rows' => ['required', 'array', 'max:100'],
            'specification_tables.*.rows.*.label' => ['nullable', 'string', 'max:120'],
            'specification_tables.*.rows.*.value' => ['nullable', 'string', 'max:500'],
            'specifications.*.label' => ['nullable', 'string', 'max:120'],
            'specifications.*.value' => ['nullable', 'string', 'max:500'],
            'product_type' => ['required', 'in:simple,variable'],
            'option_groups' => ['nullable', 'array', 'max:6'],
            'option_groups.*.key' => ['required', 'string', 'max:60'],
            'option_groups.*.label' => ['required', 'string', 'max:60'],
            'option_groups.*.display_type' => ['required', 'in:swatch,button,image'],
            'option_groups.*.size_kind' => ['nullable', Rule::in(['clothing', 'waist', 'shoes', 'kids', 'free'])],
            'option_groups.*.values' => ['required', 'array', 'min:1', 'max:50'],
            'option_groups.*.values.*.value' => ['required', 'string', 'max:100'],
            'option_groups.*.values.*.label' => ['required', 'string', 'max:100'],
            'option_groups.*.values.*.swatch' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'option_groups.*.values.*.image_url' => ['nullable', 'url', 'starts_with:https://'],
            'status' => ['nullable', 'in:draft,active,unlisted,inactive'],
            'thumbnail' => ['nullable', 'file', 'image', 'max:5120'],
            'thumbnail_media_id' => ['nullable', 'integer', 'exists:media_assets,id'],
            'gallery' => ['nullable', 'array'],
            'gallery.*' => ['file', 'image', 'max:5120'],
            'gallery_media_ids' => ['nullable', 'array', 'max:30'],
            'gallery_media_ids.*' => ['integer', 'distinct', 'exists:media_assets,id'],
            'gallery_order' => ['sometimes', 'array', 'max:30'],
            'gallery_order.*.media_id' => ['nullable', 'integer', 'exists:media_assets,id'],
            'main_photos' => ['sometimes', 'array', 'max:31'],
            'main_photos.*' => ['required', 'integer', 'min:0', 'distinct'],
            'clear_main_photos' => ['sometimes', 'boolean'],
            'main_videos' => ['sometimes', 'array', 'max:20'],
            'main_videos.*' => ['required', 'integer', 'min:0', 'distinct'],
            'clear_main_videos' => ['sometimes', 'boolean'],
            'category_placements' => ['sometimes', 'array', 'max:30'],
            'category_placements.*.category_id' => ['required', 'integer', 'distinct', 'exists:product_categories,id'],
            'category_placements.*.photos' => ['sometimes', 'array', 'max:31'],
            'category_placements.*.photos.*' => ['required', 'integer', 'min:0'],
            'category_placements.*.videos' => ['sometimes', 'array', 'max:20'],
            'category_placements.*.videos.*' => ['required', 'integer', 'min:0'],
            'clear_category_placements' => ['sometimes', 'boolean'],
            'videos' => ['nullable', 'array', 'max:20'],
            'videos.*' => ['required', 'url', 'starts_with:https://'],
            'default_buying_price' => ['nullable', 'numeric', 'min:0'],
            'default_selling_price' => ['nullable', 'numeric', 'min:0'],
            'initial_quantity' => ['sometimes', 'integer', 'min:1'],
            'initial_buying_price' => ['nullable', 'required_with:initial_quantity', 'numeric', 'min:0'],
            'compare_at_price' => ['nullable', 'numeric', 'min:0'],
            'discount_kind' => ['nullable', 'in:flat,percent'],
            'discount_value' => ['nullable', 'numeric', 'min:0'],
            'shipping_options' => ['nullable', 'array', 'max:20'],
            'shipping_options.*.label' => ['required', 'string', 'max:100'],
            'shipping_options.*.price' => ['required', 'numeric', 'min:0', 'max:999999'],
            'weight_kg' => ['nullable', 'numeric', 'min:0.1', 'max:999999'],
            'size_chart_id' => ['nullable', 'integer', 'exists:size_charts,id'],
            'audience' => ['nullable', Rule::in(['men', 'women', 'kids', 'unisex'])],
            'color' => ['nullable', Rule::in(['black', 'white', 'gray', 'beige', 'blue', 'green', 'red', 'pink', 'brown', 'yellow', 'orange', 'purple', 'multi'])],
            'homepage_trending' => ['nullable', 'boolean'],
            'homepage_new_arrival' => ['nullable', 'boolean'],
            'homepage_featured' => ['nullable', 'boolean'],
            'homepage_sort_order' => ['nullable', 'integer', 'min:0'],
            'bundles' => ['sometimes', 'array', 'max:50'],
            'bundles.*.id' => ['nullable', 'integer'],
            'bundles.*.label' => ['required_with:bundles', 'string', 'max:60'],
            'bundles.*.mode' => ['required_with:bundles', 'in:pick,fixed'],
            'bundles.*.size' => ['required_with:bundles', 'integer', 'min:1'],
            'bundles.*.price' => ['required_with:bundles', 'numeric', 'gt:0'],
            'bundles.*.compare_at_price' => ['nullable', 'numeric', 'gt:0'],
            'bundles.*.items' => ['nullable', 'array', 'max:100'],
            'bundles.*.items.*.attributes' => ['nullable', 'array'],
            'bundles.*.items.*.quantity' => ['required_with:bundles.*.items', 'integer', 'min:1'],
            'clear_bundles' => ['sometimes', 'boolean'],
            'bundles_only' => ['sometimes', 'boolean'],
        ]);

        $data = $this->normalizeSpecifications($data);
        if (app(\App\Services\CostVisibilityService::class)->mustHide($request)) {
            unset($data['default_buying_price']);
            if (isset($data['initial_quantity'])) $data['initial_buying_price'] = 0;
        }
        if (($data['product_type'] ?? null) !== 'simple' && isset($data['initial_quantity'])) {
            throw ValidationException::withMessages(['initial_quantity' => ['Initial stock can only be supplied for a simple product.']]);
        }
        if (!isset($data['initial_quantity']) && array_key_exists('initial_buying_price', $data) && $data['initial_buying_price'] !== null) {
            throw ValidationException::withMessages(['initial_buying_price' => ['Initial quantity is required when setting an opening buying price.']]);
        }
        if (array_key_exists('option_groups', $data)) $this->validateOptionGroups($data['option_groups'] ?? []);
        if ($this->hasColorOptionGroup($data['option_groups'] ?? [])) $data['color'] = null;
        if (array_key_exists('description', $data)) $data['description'] = app(ProductHtmlSanitizer::class)->clean($data['description']);

        if ($actor instanceof Seller) {
            unset($data['homepage_trending'], $data['homepage_new_arrival'], $data['homepage_featured'], $data['homepage_sort_order']);
        }
        if ($actor instanceof Admin && array_key_exists('seller_id', $data) && ! $this->mayAssignProductOwner($actor, $data['seller_id'])) {
            abort(403, 'Only admins can assign product ownership.');
        }

        $slug = $data['slug'] ?? $this->uniqueSlug($data['name']);

        $uploads = app(MediaUploadService::class);

        $thumbnailUrl = null;
        if ($request->hasFile('thumbnail')) {
            $thumbnailUrl = $uploads->upload($request->file('thumbnail'), 'products');
        }
        if (!empty($data['thumbnail_media_id'])) {
            $thumbnailUrl = $this->imageMediaUrl((int) $data['thumbnail_media_id'], $actor instanceof Seller ? $actor->id : null, $actor instanceof Admin);
        }

        $galleryUrls = null;
        if ($request->hasFile('gallery')) {
            $galleryUrls = [];
            foreach ($request->file('gallery') as $image) {
                $galleryUrls[] = $uploads->upload($image, 'products');
            }
        }
        if (!empty($data['gallery_media_ids'])) {
            $galleryUrls = array_merge($galleryUrls ?? [], array_map(
                fn ($id) => $this->imageMediaUrl((int) $id, $actor instanceof Seller ? $actor->id : null, $actor instanceof Admin),
                $data['gallery_media_ids'],
            ));
        }
        if (array_key_exists('gallery_order', $data)) $galleryUrls = $this->galleryOrderUrls($data['gallery_order'], null, $actor instanceof Seller ? $actor->id : null, $actor instanceof Admin);

        $this->authorizeSizeChart($data['size_chart_id'] ?? null, $actor, $actor instanceof Seller ? $actor->id : ($data['seller_id'] ?? null));

        $auditActor = $request->attributes->get('seller_staff') ?? $actor;
        $mainPhotos = $this->photoPositions(!empty($data['clear_main_photos']) ? [] : ($data['main_photos'] ?? []), $thumbnailUrl, $galleryUrls);
        $videoUrls = $data['videos'] ?? [];
        $mainVideos = $this->videoPositions(!empty($data['clear_main_videos']) ? [] : ($data['main_videos'] ?? []), $videoUrls);
        $placements = $this->normalizeCategoryPlacements(!empty($data['clear_category_placements']) ? [] : ($data['category_placements'] ?? []), (int) $data['category_id'], $thumbnailUrl, $galleryUrls, $videoUrls);

        $product = DB::transaction(function () use ($actor, $auditActor, $data, $slug, $thumbnailUrl, $galleryUrls, $mainPhotos, $mainVideos, $placements): Product {
            $product = Product::create([
                'seller_id' => $actor instanceof Seller ? $actor->id : ($data['seller_id'] ?? null),
                'created_by_admin_id' => $actor instanceof Admin ? $actor->id : null,
                'created_by_type' => $auditActor instanceof Admin ? 'admin' : ($auditActor instanceof SellerStaff ? 'seller_staff' : 'seller'),
                'created_by_id' => $auditActor->id,
                'category_id' => $data['category_id'],
                'brand_id' => $data['brand_id'] ?? null,
                'name' => $data['name'],
                'slug' => $slug,
                'sku' => isset($data['sku']) ? trim($data['sku']) : null,
                'seo_title' => $data['seo_title'] ?? null,
                'seo_description' => $data['seo_description'] ?? null,
                'description' => $data['description'] ?? null,
                'specifications' => $data['specifications'] ?? null,
                'specification_tables' => $data['specification_tables'] ?? null,
                'product_type' => $data['product_type'],
                'bundles_only' => $data['bundles_only'] ?? false,
                'option_groups' => $data['option_groups'] ?? null,
                'status' => $data['status'] ?? 'draft',
                'thumbnail' => $thumbnailUrl,
                'gallery' => $galleryUrls,
                'main_photos' => $mainPhotos,
                'main_videos' => $mainVideos,
                'videos' => $data['videos'] ?? null,
                'default_buying_price' => $data['default_buying_price'] ?? null,
                'default_selling_price' => $data['default_selling_price'] ?? null,
                'compare_at_price' => $data['compare_at_price'] ?? null,
                'discount_kind' => $data['discount_kind'] ?? null,
                'discount_value' => $data['discount_value'] ?? null,
                'shipping_options' => $data['shipping_options'] ?? null,
                'weight_kg' => $data['weight_kg'] ?? 0.5,
                'size_chart_id' => $data['size_chart_id'] ?? null,
                'audience' => $data['audience'] ?? null,
                'color' => $data['color'] ?? null,
                'homepage_trending' => (bool) ($data['homepage_trending'] ?? false),
                'homepage_new_arrival' => (bool) ($data['homepage_new_arrival'] ?? false),
                'homepage_featured' => (bool) ($data['homepage_featured'] ?? false),
                'homepage_sort_order' => $data['homepage_sort_order'] ?? 0,
            ]);

            if (isset($data['initial_quantity'])) {
                $lot = ProductLot::create([
                    'product_id' => $product->id,
                    'variation_id' => null,
                    'lot_number' => 'INITIAL-' . $product->id,
                    'buying_price' => $data['initial_buying_price'],
                    'selling_price' => $product->default_selling_price ?? 0,
                    'quantity' => $data['initial_quantity'],
                    'quantity_remaining' => $data['initial_quantity'],
                    'received_at' => now(),
                ]);
                ProductLotMovement::create([
                    'product_lot_id' => $lot->id,
                    'quantity_change' => $data['initial_quantity'],
                    'reason' => 'received',
                    'actor_type' => $auditActor::class,
                    'actor_id' => $auditActor->id,
                    'meta' => ['lot_number' => $lot->lot_number, 'source' => 'product_create', 'actor_name' => $auditActor->name ?? $auditActor->seller_name ?? null],
                ]);
                app(RestockAlertService::class)->notify($product->id);
            }

            if (array_key_exists('bundles', $data) || !empty($data['clear_bundles'])) {
                app(ProductBundleService::class)->replace($product, !empty($data['clear_bundles']) ? [] : ($data['bundles'] ?? []));
            }
            $this->replaceCategoryPlacements($product, $placements);
            return $product;
        });

        if (!empty($data['tag_ids'])) $product->tags()->sync($data['tag_ids']);

        $product->load(['bundles.items', 'categoryPlacements.category.parent']);
        $this->attachCreators(collect([$product]), $actor);

        return response()->json([
            'message' => 'Product created successfully.',
            'product' => $product,
        ], 201);
    }

    public function update(Request $request, Product $product, bool $authorizedSellerProduct = false): JsonResponse
    {
        if (!$authorizedSellerProduct) $this->authorizeProductWrite($product, $request->user());

        $data = $request->validate([
            'seller_id' => ['sometimes', 'nullable', 'integer', 'exists:sellers,id'],
            'category_id' => ['sometimes', 'integer', 'exists:product_categories,id'],
            'brand_id' => ['sometimes', 'nullable', 'integer', 'exists:brands,id'],
            'tag_ids' => ['sometimes', 'array'],
            'tag_ids.*' => ['integer', 'distinct', 'exists:tags,id'],
            'clear_tags' => ['sometimes', 'boolean'],
            'name' => ['sometimes', 'string', 'max:255'],
            'slug' => ['sometimes', 'string', 'max:255', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::unique('products', 'slug')->ignore($product->id)],
            'sku' => ['sometimes', 'nullable', 'string', 'max:100', Rule::unique('products', 'sku')->ignore($product->id)],
            'seo_title' => ['sometimes', 'nullable', 'string', 'max:70'],
            'seo_description' => ['sometimes', 'nullable', 'string', 'max:170'],
            'description' => ['sometimes', 'string'],
            'specifications' => ['sometimes', 'nullable', 'array'],
            'specification_tables' => ['sometimes', 'nullable', 'array'],
            'specifications.*' => ['array'],
            'specification_tables.*' => ['array'],
            'specification_tables.*.rows.*' => ['array'],
            'specification_tables.*.title' => ['nullable', 'string', 'max:120'],
            'specification_tables.*.rows' => ['required', 'array', 'max:100'],
            'specification_tables.*.rows.*.label' => ['nullable', 'string', 'max:120'],
            'specification_tables.*.rows.*.value' => ['nullable', 'string', 'max:500'],
            'clear_specifications' => ['sometimes', 'boolean'],
            'specifications.*.label' => ['nullable', 'string', 'max:120'],
            'specifications.*.value' => ['nullable', 'string', 'max:500'],
            'product_type' => ['sometimes', 'in:simple,variable'],
            'option_groups' => ['sometimes', 'nullable', 'array', 'max:6'],
            'clear_option_groups' => ['sometimes', 'boolean'],
            'option_groups.*.key' => ['required', 'string', 'max:60'],
            'option_groups.*.label' => ['required', 'string', 'max:60'],
            'option_groups.*.display_type' => ['required', 'in:swatch,button,image'],
            'option_groups.*.size_kind' => ['nullable', Rule::in(['clothing', 'waist', 'shoes', 'kids', 'free'])],
            'option_groups.*.values' => ['required', 'array', 'min:1', 'max:50'],
            'option_groups.*.values.*.value' => ['required', 'string', 'max:100'],
            'option_groups.*.values.*.label' => ['required', 'string', 'max:100'],
            'option_groups.*.values.*.swatch' => ['nullable', 'regex:/^#[0-9a-fA-F]{6}$/'],
            'option_groups.*.values.*.image_url' => ['nullable', 'url', 'starts_with:https://'],
            'status' => ['sometimes', 'in:draft,active,unlisted,inactive'],
            'thumbnail' => ['sometimes', 'file', 'image', 'max:5120'],
            'thumbnail_media_id' => ['sometimes', 'nullable', 'integer', 'exists:media_assets,id'],
            'gallery' => ['sometimes', 'array'],
            'gallery.*' => ['file', 'image', 'max:5120'],
            'gallery_media_ids' => ['sometimes', 'array', 'max:30'],
            'gallery_media_ids.*' => ['integer', 'distinct', 'exists:media_assets,id'],
            'gallery_order' => ['sometimes', 'array', 'max:30'],
            'gallery_order.*.url' => ['nullable', 'url', 'starts_with:https://'],
            'gallery_order.*.media_id' => ['nullable', 'integer', 'exists:media_assets,id'],
            'clear_gallery' => ['sometimes', 'boolean'],
            'main_photos' => ['sometimes', 'array', 'max:31'],
            'main_photos.*' => ['required', 'integer', 'min:0', 'distinct'],
            'clear_main_photos' => ['sometimes', 'boolean'],
            'main_videos' => ['sometimes', 'array', 'max:20'],
            'main_videos.*' => ['required', 'integer', 'min:0', 'distinct'],
            'clear_main_videos' => ['sometimes', 'boolean'],
            'category_placements' => ['sometimes', 'array', 'max:30'],
            'category_placements.*.category_id' => ['required', 'integer', 'distinct', 'exists:product_categories,id'],
            'category_placements.*.photos' => ['sometimes', 'array', 'max:31'],
            'category_placements.*.photos.*' => ['required', 'integer', 'min:0'],
            'category_placements.*.videos' => ['sometimes', 'array', 'max:20'],
            'category_placements.*.videos.*' => ['required', 'integer', 'min:0'],
            'clear_category_placements' => ['sometimes', 'boolean'],
            'thumbnail_url' => ['sometimes', 'url', 'starts_with:https://'],
            'clear_thumbnail' => ['sometimes', 'boolean'],
            'videos' => ['sometimes', 'array', 'max:20'],
            'videos.*' => ['required', 'url', 'starts_with:https://'],
            'clear_videos' => ['sometimes', 'boolean'],
            'default_buying_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'default_selling_price' => ['sometimes', 'numeric', 'min:0'],
            'compare_at_price' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'discount_kind' => ['sometimes', 'nullable', 'in:flat,percent'],
            'discount_value' => ['sometimes', 'nullable', 'numeric', 'min:0'],
            'shipping_options' => ['sometimes', 'nullable', 'array', 'max:20'],
            'shipping_options.*.label' => ['required', 'string', 'max:100'],
            'shipping_options.*.price' => ['required', 'numeric', 'min:0', 'max:999999'],
            'clear_shipping_options' => ['sometimes', 'boolean'],
            'weight_kg' => ['sometimes', 'nullable', 'numeric', 'min:0.1', 'max:999999'],
            'size_chart_id' => ['sometimes', 'nullable', 'integer', 'exists:size_charts,id'],
            'audience' => ['sometimes', 'nullable', Rule::in(['men', 'women', 'kids', 'unisex'])],
            'color' => ['sometimes', 'nullable', Rule::in(['black', 'white', 'gray', 'beige', 'blue', 'green', 'red', 'pink', 'brown', 'yellow', 'orange', 'purple', 'multi'])],
            'homepage_trending' => ['sometimes', 'boolean'],
            'homepage_new_arrival' => ['sometimes', 'boolean'],
            'homepage_featured' => ['sometimes', 'boolean'],
            'homepage_sort_order' => ['sometimes', 'integer', 'min:0'],
            'bundles' => ['sometimes', 'array', 'max:50'],
            'bundles.*.id' => ['nullable', 'integer'],
            'bundles.*.label' => ['required_with:bundles', 'string', 'max:60'],
            'bundles.*.mode' => ['required_with:bundles', 'in:pick,fixed'],
            'bundles.*.size' => ['required_with:bundles', 'integer', 'min:1'],
            'bundles.*.price' => ['required_with:bundles', 'numeric', 'gt:0'],
            'bundles.*.compare_at_price' => ['nullable', 'numeric', 'gt:0'],
            'bundles.*.items' => ['nullable', 'array', 'max:100'],
            'bundles.*.items.*.attributes' => ['nullable', 'array'],
            'bundles.*.items.*.quantity' => ['required_with:bundles.*.items', 'integer', 'min:1'],
            'clear_bundles' => ['sometimes', 'boolean'],
            'bundles_only' => ['sometimes', 'boolean'],
        ]);

        if (array_key_exists('seller_id', $data) && (!$request->user() instanceof Admin || ! $this->mayAssignProductOwner($request->user(), $data['seller_id']))) {
            abort(403, 'Only admins can change product ownership.');
        }

        $data = $this->normalizeSpecifications($data);
        if (app(\App\Services\CostVisibilityService::class)->mustHide($request)) unset($data['default_buying_price']);
        if (array_key_exists('option_groups', $data)) $this->validateOptionGroups($data['option_groups'] ?? []);
        if ($this->hasColorOptionGroup($data['option_groups'] ?? $product->option_groups ?? [])) $data['color'] = null;
        if (array_key_exists('description', $data)) $data['description'] = app(ProductHtmlSanitizer::class)->clean($data['description']);
        if (($data['product_type'] ?? null) === 'simple' && $product->product_type === 'variable' && $product->variations()->where('is_active', true)->exists()) {
            throw ValidationException::withMessages(['product_type' => ['Deactivate active variations before removing all product options.']]);
        }

        if ($request->user() instanceof Seller) {
            unset($data['homepage_trending'], $data['homepage_new_arrival'], $data['homepage_featured'], $data['homepage_sort_order']);
        }

        $tagIds = array_key_exists('tag_ids', $data) || !empty($data['clear_tags']) ? ($data['tag_ids'] ?? []) : null;
        unset($data['tag_ids'], $data['clear_tags']);
        if (!empty($data['clear_specifications'])) { $data['specifications'] = []; $data['specification_tables'] = []; }
        unset($data['clear_specifications']);
        if (!empty($data['clear_option_groups'])) $data['option_groups'] = [];
        unset($data['clear_option_groups']);
        if (!empty($data['clear_videos'])) $data['videos'] = [];
        unset($data['clear_videos']);
        if (!empty($data['clear_shipping_options'])) $data['shipping_options'] = [];
        unset($data['clear_shipping_options']);
        $bundleRows = array_key_exists('bundles', $data) || !empty($data['clear_bundles']) ? (!empty($data['clear_bundles']) ? [] : $data['bundles']) : null;
        unset($data['bundles'], $data['clear_bundles']);
        $mainPhotosProvided = array_key_exists('main_photos', $data) || !empty($data['clear_main_photos']);
        $mainVideosProvided = array_key_exists('main_videos', $data) || !empty($data['clear_main_videos']);
        $placementRowsProvided = array_key_exists('category_placements', $data) || !empty($data['clear_category_placements']);
        $requestedMainPhotos = !empty($data['clear_main_photos']) ? [] : ($data['main_photos'] ?? null);
        $requestedMainVideos = !empty($data['clear_main_videos']) ? [] : ($data['main_videos'] ?? null);
        $requestedPlacementRows = !empty($data['clear_category_placements']) ? [] : ($data['category_placements'] ?? null);
        unset($data['main_photos'], $data['clear_main_photos'], $data['main_videos'], $data['clear_main_videos'], $data['category_placements'], $data['clear_category_placements']);

        if (array_key_exists('slug', $data)) {
            $product->slug = $data['slug'];
        } elseif (array_key_exists('name', $data)) {
            $product->slug = $this->uniqueSlug($data['name'], $product->id);
        }

        if (array_key_exists('size_chart_id', $data)) {
            $this->authorizeSizeChart($data['size_chart_id'], $request->user(), $data['seller_id'] ?? $product->seller_id);
        }

        $uploads = app(MediaUploadService::class);

        $thumbnailUrl = $product->thumbnail;
        if ($request->hasFile('thumbnail')) {
            $thumbnailUrl = $uploads->upload($request->file('thumbnail'), 'products');
        }
        if (!empty($data['thumbnail_media_id'])) {
            $thumbnailUrl = $this->imageMediaUrl((int) $data['thumbnail_media_id'], $product->seller_id, $request->user() instanceof Admin);
        }
        if (!empty($data['thumbnail_url'])) {
            if (!in_array($data['thumbnail_url'], array_filter([$product->thumbnail, ...($product->gallery ?? [])]), true)) throw ValidationException::withMessages(['thumbnail_url' => ['Image must already belong to this product.']]);
            $thumbnailUrl = $data['thumbnail_url'];
        }
        if (!empty($data['clear_thumbnail'])) $thumbnailUrl = null;

        $galleryUrls = $product->gallery;
        if ($request->hasFile('gallery')) {
            $galleryUrls = [];
            foreach ($request->file('gallery') as $image) {
                $galleryUrls[] = $uploads->upload($image, 'products');
            }
        }
        if (array_key_exists('gallery_media_ids', $data)) {
            $galleryUrls = array_merge($request->hasFile('gallery') ? ($galleryUrls ?? []) : [], array_map(
                fn ($id) => $this->imageMediaUrl((int) $id, $product->seller_id, $request->user() instanceof Admin),
                $data['gallery_media_ids'],
            ));
        }
        if (array_key_exists('gallery_order', $data)) $galleryUrls = $this->galleryOrderUrls($data['gallery_order'], $product, $product->seller_id, $request->user() instanceof Admin);
        if (!empty($data['clear_gallery'])) $galleryUrls = [];

        $finalCategoryId = (int) ($data['category_id'] ?? $product->category_id);
        $mainPhotos = $this->photoPositions($mainPhotosProvided ? ($requestedMainPhotos ?? []) : ($product->main_photos ?? []), $thumbnailUrl, $galleryUrls);
        $oldVideos = $product->videos ?? [];
        $videoUrls = array_key_exists('videos', $data) ? ($data['videos'] ?? []) : $oldVideos;
        $mainVideos = $mainVideosProvided
            ? $this->videoPositions($requestedMainVideos ?? [], $videoUrls)
            : $this->remapVideoPositions($product->main_videos ?? [], $oldVideos, $videoUrls);
        $placements = $placementRowsProvided
            ? $this->normalizeCategoryPlacements($requestedPlacementRows ?? [], $finalCategoryId, $thumbnailUrl, $galleryUrls, $videoUrls)
            : null;

        DB::transaction(function () use ($product, $data, $thumbnailUrl, $galleryUrls, $mainPhotos, $mainVideos, $tagIds, $bundleRows, $placements, $finalCategoryId, $oldVideos, $videoUrls): void {
        $product->fill([
            'seller_id' => array_key_exists('seller_id', $data) ? $data['seller_id'] : $product->seller_id,
            'category_id' => $finalCategoryId,
            'brand_id' => array_key_exists('brand_id', $data) ? $data['brand_id'] : $product->brand_id,
            'name' => $data['name'] ?? $product->name,
            'sku' => array_key_exists('sku', $data) ? (filled($data['sku']) ? trim($data['sku']) : null) : $product->sku,
            'seo_title' => array_key_exists('seo_title', $data) ? $data['seo_title'] : $product->seo_title,
            'seo_description' => array_key_exists('seo_description', $data) ? $data['seo_description'] : $product->seo_description,
            'description' => $data['description'] ?? $product->description,
            'specifications' => array_key_exists('specifications', $data) ? $data['specifications'] : $product->specifications,
            'specification_tables' => array_key_exists('specification_tables', $data) ? $data['specification_tables'] : $product->specification_tables,
            'product_type' => $data['product_type'] ?? $product->product_type,
            'bundles_only' => $data['bundles_only'] ?? $product->bundles_only,
            'option_groups' => array_key_exists('option_groups', $data) ? $data['option_groups'] : $product->option_groups,
            'status' => $data['status'] ?? $product->status,
            'thumbnail' => $thumbnailUrl,
            'gallery' => $galleryUrls,
            'main_photos' => $mainPhotos,
            'main_videos' => $mainVideos,
            'videos' => array_key_exists('videos', $data) ? $data['videos'] : $product->videos,
            'default_buying_price' => array_key_exists('default_buying_price', $data) ? $data['default_buying_price'] : $product->default_buying_price,
            'default_selling_price' => $data['default_selling_price'] ?? $product->default_selling_price,
            'compare_at_price' => array_key_exists('compare_at_price', $data) ? $data['compare_at_price'] : $product->compare_at_price,
            'discount_kind' => array_key_exists('discount_kind', $data) ? $data['discount_kind'] : $product->discount_kind,
            'discount_value' => array_key_exists('discount_value', $data) ? $data['discount_value'] : $product->discount_value,
            'shipping_options' => array_key_exists('shipping_options', $data) ? $data['shipping_options'] : $product->shipping_options,
            'weight_kg' => array_key_exists('weight_kg', $data) ? $data['weight_kg'] : $product->weight_kg,
            'size_chart_id' => array_key_exists('size_chart_id', $data) ? $data['size_chart_id'] : $product->size_chart_id,
            'audience' => array_key_exists('audience', $data) ? $data['audience'] : $product->audience,
            'color' => array_key_exists('color', $data) ? $data['color'] : $product->color,
            'homepage_trending' => $data['homepage_trending'] ?? $product->homepage_trending,
            'homepage_new_arrival' => $data['homepage_new_arrival'] ?? $product->homepage_new_arrival,
            'homepage_featured' => $data['homepage_featured'] ?? $product->homepage_featured,
            'homepage_sort_order' => $data['homepage_sort_order'] ?? $product->homepage_sort_order,
        ])->save();

        if ($tagIds !== null) $product->tags()->sync($tagIds);
        if ($bundleRows !== null) app(ProductBundleService::class)->replace($product, $bundleRows);
        $this->syncCategoryPlacements($product, $placements, $finalCategoryId, $thumbnailUrl, $galleryUrls, $oldVideos, $videoUrls);
        });

        $product->load(['brand', 'tags', 'bundles.items', 'categoryPlacements.category.parent']);
        $this->attachCreators(collect([$product]), $request->user());

        return response()->json([
            'message' => 'Product updated successfully.',
            'product' => $this->redactProductPayload($product->toArray(), $request),
        ]);
    }

    public function destroy(Product $product, Request $request): JsonResponse
    {
        $this->authorizeProductWrite($product, $request->user());

        // A shared-delivery main store may operate a member's catalogue and
        // stock, but ownership (and therefore deletion) stays with the store
        // that created the product.
        if ($request->user() instanceof Seller && (int) $product->seller_id !== (int) $request->user()->id) {
            abort(404);
        }

        if ($product->orderItems()->exists()) {
            return response()->json([
                'message' => 'Products referenced by orders cannot be deleted. Mark the product inactive instead.',
            ], 422);
        }

        $product->delete();

        return response()->json(['message' => 'Product deleted successfully.']);
    }

    /** Admin access is unchanged; store owners and NEXF staff may use their delivery group's charts. */
    private function authorizeSizeChart(?int $sizeChartId, $actor, ?int $sellerId = null): void
    {
        if ($sizeChartId === null) return;

        $chart = SizeChart::findOrFail($sizeChartId);
        if ($actor instanceof Admin && ($chart->seller_id === null || (in_array($actor->role, ['super_admin', 'admin'], true) && $sellerId !== null && (int) $chart->seller_id === $sellerId))) return;
        if ($actor instanceof Admin && $actor->role === 'staff') {
            $sellerIds = $this->houseDeliveryGroupSellerIds();
            if (($sellerId === null || in_array((int) $sellerId, $sellerIds, true))
                && ($chart->seller_id === null || in_array((int) $chart->seller_id, $sellerIds, true))) return;
        }
        if ($actor instanceof Seller && app(SizeChartAccessService::class)->sellerMayUseChart($sellerId ?? $actor->id, $chart->seller_id)) return;

        abort(403, 'You cannot use this size chart.');
    }

    /** Preserve one-sided spec rows and skip fully empty rows, as the editor does. */
    private function normalizeSpecifications(array $data): array
    {
        $rows = fn (array $rows) => array_values(array_filter(array_map(
            fn (array $row) => ['label' => trim($row['label'] ?? ''), 'value' => trim($row['value'] ?? '')],
            $rows
        ), fn (array $row) => $row['label'] !== '' || $row['value'] !== ''));
        if (array_key_exists('specifications', $data)) $data['specifications'] = $rows($data['specifications'] ?? []);
        if (array_key_exists('specification_tables', $data)) {
            $data['specification_tables'] = array_values(array_filter(array_map(
                fn (array $table) => ['title' => $table['title'] ?? null, 'rows' => $rows($table['rows'])],
                $data['specification_tables'] ?? []
            ), fn (array $table) => count($table['rows']) > 0));
        }
        return $data;
    }

    private function authorizeProductRead(Product $product, $actor): void
    {
        if ($actor instanceof Seller && !app(\App\Services\SharedDeliveryAccessService::class)->canOperateProduct($actor, $product->seller_id)) {
            abort(403, 'Forbidden.');
        }
        if ($actor instanceof Admin && $actor->isHouseStaff() && $product->seller_id !== null
            && ! in_array((int) $product->seller_id, $this->houseDeliveryGroupSellerIds(), true)) {
            abort(404);
        }
    }

    /** Product access for NEXF staff and moderators includes NEXF shared groups. */
    private function houseDeliveryGroupSellerIds(): array
    {
        return app(\App\Services\SharedDeliveryAccessService::class)->houseProductSellerIds();
    }

    private function mayAssignProductOwner(Admin $actor, ?int $sellerId): bool
    {
        if (in_array($actor->role, ['admin', 'super_admin'], true)) return true;

        return $actor->role === 'staff'
            && ($sellerId === null || in_array((int) $sellerId, $this->houseDeliveryGroupSellerIds(), true));
    }

    private function authorizeProductWrite(Product $product, $actor): void
    {
        if ($actor instanceof Seller && !app(\App\Services\SharedDeliveryAccessService::class)->canOperateProduct($actor, $product->seller_id)) {
            abort(403, 'Forbidden.');
        }
        if ($actor instanceof Admin && $actor->role === 'staff' && $product->seller_id !== null
            && ! in_array((int) $product->seller_id, $this->houseDeliveryGroupSellerIds(), true)) {
            abort(404);
        }
        if ($actor instanceof Admin && $actor->isHouseStaff() && $actor->role !== 'staff' && $product->seller_id !== null) {
            abort(404);
        }

    }

    /**
     * Photo positions are deliberately snapshots of the product's current
     * thumbnail/gallery order. When the gallery changes, stale positions are
     * harmlessly removed instead of pointing at another image.
     */
    private function photoPositions(array $positions, ?string $thumbnail, ?array $gallery): array
    {
        $imageCount = count(array_values(array_filter([$thumbnail, ...($gallery ?? [])])));

        return collect($positions)
            ->map(fn ($position) => (int) $position)
            ->filter(fn (int $position) => $position >= 0 && $position < $imageCount)
            ->unique()
            ->values()
            ->all();
    }

    private function videoPositions(array $positions, ?array $videos): array
    {
        $videoCount = count($videos ?? []);

        return collect($positions)
            ->map(fn ($position) => (int) $position)
            ->filter(fn (int $position) => $position >= 0 && $position < $videoCount)
            ->unique()
            ->values()
            ->all();
    }

    private function remapVideoPositions(array $positions, array $oldVideos, array $newVideos): array
    {
        $selectedUrls = collect($positions)->map(fn ($position) => $oldVideos[(int) $position] ?? null)->filter()->all();

        return collect($selectedUrls)->map(fn (string $url) => array_search($url, $newVideos, true))
            ->filter(fn ($position) => $position !== false)
            ->map(fn ($position) => (int) $position)
            ->unique()
            ->values()
            ->all();
    }

    /** @return array<int, array{category_id:int, photos:array, videos:array}> */
    private function normalizeCategoryPlacements(array $placements, int $primaryCategoryId, ?string $thumbnail, ?array $gallery, ?array $videos): array
    {
        if (!$placements) return [];

        $categories = ProductCategory::query()->whereIn('id', collect($placements)->pluck('category_id')->all())
            ->get(['id', 'parent_id'])->keyBy('id');

        return collect($placements)->values()->map(function (array $placement, int $index) use ($categories, $primaryCategoryId, $thumbnail, $gallery, $videos) {
            $categoryId = (int) $placement['category_id'];
            $category = $categories->get($categoryId);

            if (!$category || $category->parent_id === null) {
                throw ValidationException::withMessages(["category_placements.{$index}.category_id" => ['Choose a sub-category.']]);
            }
            if ($categoryId === $primaryCategoryId) {
                throw ValidationException::withMessages(["category_placements.{$index}.category_id" => ['The main category is already shown.']]);
            }

            return [
                'category_id' => $categoryId,
                'photos' => $this->photoPositions($placement['photos'] ?? [], $thumbnail, $gallery),
                'videos' => $this->videoPositions($placement['videos'] ?? [], $videos),
            ];
        })->all();
    }

    private function replaceCategoryPlacements(Product $product, array $placements): void
    {
        $product->categoryPlacements()->delete();
        if ($placements) $product->categoryPlacements()->createMany($placements);
    }

    /**
     * Older clients do not send placement fields. Preserve those placements
     * on their unrelated edits, while still pruning photos removed from the
     * gallery and dropping a placement that became the primary category.
     */
    private function syncCategoryPlacements(Product $product, ?array $placements, int $primaryCategoryId, ?string $thumbnail, ?array $gallery, array $oldVideos, array $newVideos): void
    {
        if ($placements !== null) {
            $this->replaceCategoryPlacements($product, $placements);
            return;
        }

        $product->categoryPlacements()->get()->each(function ($placement) use ($primaryCategoryId, $thumbnail, $gallery, $oldVideos, $newVideos) {
            if ((int) $placement->category_id === $primaryCategoryId) {
                $placement->delete();
                return;
            }
            $placement->update([
                'photos' => $this->photoPositions($placement->photos ?? [], $thumbnail, $gallery),
                'videos' => $this->remapVideoPositions($placement->videos ?? [], $oldVideos, $newVideos),
            ]);
        });
    }

    private function paginateProductList($query, Request $request, int $perPage): array
    {
        $request->validate([
            'status' => ['sometimes', 'in:draft,active,unlisted,inactive'],
            'scope' => ['sometimes', 'in:all'],
            'seller_id' => ['sometimes', 'regex:/^(house|[1-9][0-9]*)$/'],
            'stock' => ['sometimes', 'in:ok,low,out'],
            'search' => ['sometimes', 'string', 'max:100'],
            'category_id' => ['sometimes', 'integer', 'min:1'],
            'product_type' => ['sometimes', 'in:simple,variable'],
        ]);
        $stockCounts = [];
        foreach (['ok', 'low', 'out'] as $level) {
            $stockCounts[$level] = (clone $query)->reorder()->whereRaw($this->stockFilterSql($level))->count('products.id');
        }
        $this->applyListFilters($query, $request, false);
        $counts = (clone $query)->reorder()->select('products.status')->selectRaw('count(*) as count')
            ->groupBy('products.status')->pluck('count', 'status')->map(fn ($count) => (int) $count)->all();
        if ($request->filled('status')) $query->where('status', $request->query('status'));
        if ($request->filled('stock')) $query->whereRaw($this->stockFilterSql((string) $request->query('stock')));
        $page = $query->paginate($perPage);
        $this->attachCreators($page->getCollection(), $request->user());
        $page->getCollection()->each(fn (Product $product) => $product->setAttribute('available_quantity', $product->product_type === 'simple'
            ? (int) ($product->direct_stock ?? 0)
            : (int) $product->variations->sum('stock')));
        $videoThumbnails = $this->videoThumbnailService->forProducts($page->getCollection());
        $page->getCollection()->each(fn (Product $product) => $product->setAttribute('video_thumbnails', $this->videoThumbnailsFor($product, $videoThumbnails)));
        if (app(\App\Services\CostVisibilityService::class)->mustHide($request)) {
            $page->getCollection()->each(function (Product $product): void {
                app(\App\Services\CostVisibilityService::class)->hideProductCosts($product);
                $product->makeHidden(['profit_total']);
            });
        }
        return array_merge($page->toArray(), ['status_counts' => $counts, 'stock_counts' => $stockCounts]);
    }

    private function redactProductPayload(array $product, Request $request): array
    {
        if (! app(\App\Services\CostVisibilityService::class)->mustHide($request)) return $product;
        unset($product['default_buying_price'], $product['current_buying_price'], $product['profit_total']);
        foreach ($product['variations'] ?? [] as $key => $variation) unset($product['variations'][$key]['default_buying_price'], $product['variations'][$key]['buying_price']);
        return $product;
    }

    /** Add a safely scoped creator shape without leaking another store's staff. */
    private function attachCreators($products, $viewer): void
    {
        $products = collect($products);
        $references = $products->map(function (Product $product): array {
            $type = $product->created_by_type;
            $id = $product->created_by_id;
            if (! $type && $product->created_by_admin_id) {
                $type = 'admin';
                $id = $product->created_by_admin_id;
            }
            return ['type' => $type, 'id' => $id];
        });

        $idsFor = fn (string $type) => $references->where('type', $type)->pluck('id')->filter()->unique()->values();
        $creators = [
            'admin' => Admin::query()->whereIn('id', $idsFor('admin'))->get(['id', 'name', 'role'])->keyBy('id'),
            'seller' => Seller::query()->whereIn('id', $idsFor('seller'))->get(['id', 'seller_name'])->keyBy('id'),
            'seller_staff' => SellerStaff::query()->whereIn('id', $idsFor('seller_staff'))->get(['id', 'seller_id', 'name'])->keyBy('id'),
        ];

        $products->each(function (Product $product) use ($viewer, $creators): void {
            $type = $product->created_by_type;
            $id = $product->created_by_id;
            if (! $type && $product->created_by_admin_id) {
                $type = 'admin';
                $id = $product->created_by_admin_id;
            }
            if (! $type || ! $id) {
                $product->setAttribute('created_by', null);
                return;
            }

            if ($viewer instanceof Seller) {
                if ($type === 'admin') {
                    $product->setAttribute('created_by', ['id' => null, 'name' => 'NEXF', 'role' => 'admin']);
                    return;
                }
                if ($type === 'seller' && (int) $id === (int) $viewer->id) {
                    $creator = $creators['seller']->get($id);
                    $product->setAttribute('created_by', $creator ? ['id' => $creator->id, 'name' => $creator->seller_name, 'role' => 'seller'] : null);
                    return;
                }
                if ($type === 'seller_staff') {
                    $creator = $creators['seller_staff']->get($id);
                    $product->setAttribute('created_by', $creator && (int) $creator->seller_id === (int) $viewer->id ? ['id' => $creator->id, 'name' => $creator->name, 'role' => 'seller_staff'] : null);
                    return;
                }
                $product->setAttribute('created_by', null);
                return;
            }

            $creator = $creators[$type]->get($id) ?? null;
            $product->setAttribute('created_by', match ($type) {
                'admin' => $creator ? ['id' => $creator->id, 'name' => $creator->name, 'role' => $creator->role] : null,
                'seller' => $creator ? ['id' => $creator->id, 'name' => $creator->seller_name, 'role' => 'seller'] : null,
                'seller_staff' => $creator ? ['id' => $creator->id, 'name' => $creator->name, 'role' => 'seller_staff'] : null,
                default => null,
            });
        });
    }

    /** @param array<string, float> $videoThumbnails */
    private function videoThumbnailsFor(Product $product, array $videoThumbnails): array
    {
        return collect($product->videos ?? [])
            ->filter(fn ($url) => isset($videoThumbnails[$url]))
            ->mapWithKeys(fn ($url) => [$url => $videoThumbnails[$url]])
            ->all();
    }

    private function stockFilterSql(string $level): string
    {
        $stock = "CASE WHEN products.product_type = 'simple' THEN "
            . '(SELECT COALESCE(SUM(pl.quantity_remaining), 0) FROM product_lots pl WHERE pl.product_id = products.id AND pl.variation_id IS NULL) '
            . 'ELSE (SELECT COALESCE(SUM(pl.quantity_remaining), 0) FROM product_lots pl '
            . 'JOIN product_variations pv ON pv.id = pl.variation_id WHERE pv.product_id = products.id) END';
        return match ($level) {
            'ok' => "($stock) > 20",
            'low' => "($stock) BETWEEN 1 AND 20",
            default => "($stock) <= 0",
        };
    }

    private function withListMetrics($query): void
    {
        $query->with(['variations' => fn ($variations) => $variations->withSum('lots as stock', 'quantity_remaining')])
            ->withSum(['lots as direct_stock' => fn ($lots) => $lots->whereNull('variation_id')], 'quantity_remaining')
            ->withSum(['orderItems as sold_count' => fn ($items) => $items->whereHas('order', fn ($orders) => $orders->where('status', '!=', 'cancelled'))], 'quantity')
            ->withSum(['orderItems as profit_total' => fn ($items) => $items->whereHas('order', fn ($orders) => $orders->where('status', '!=', 'cancelled'))], 'line_profit')
            ->withAvg(['reviews as average_rating' => fn ($reviews) => $reviews->where('status', 'approved')], 'rating')
            ->withCount(['reviews as review_count' => fn ($reviews) => $reviews->where('status', 'approved')]);
    }

    private function applyListFilters($query, Request $request, bool $includeStatus = true): void
    {
        $search = (string) $request->query('search', '');
        $categoryId = $request->query('category_id');
        $status = $request->query('status');
        $productType = $request->query('product_type');

        if ($search !== '') {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('slug', 'like', "%{$search}%")
                    ->orWhereHas('brand', fn ($brands) => $brands->where('name', 'like', "%{$search}%"))
                    ->orWhereHas('seller', fn ($sellers) => $sellers->where('store_name', 'like', "%{$search}%"));
            });
        }

        if ($categoryId !== null && (string) $categoryId !== '') {
            $query->where('category_id', (int) $categoryId);
        }
        if ($includeStatus && $status !== null && (string) $status !== '') {
            $query->where('status', (string) $status);
        }
        if ($productType !== null && (string) $productType !== '') {
            $query->where('product_type', (string) $productType);
        }
    }

    private function uniqueSlug(string $name, ?int $ignoreId = null): string
    {
        $base = Str::slug($name);
        $slug = $base !== '' ? $base : Str::random(8);
        $counter = 1;

        $query = Product::query();
        if ($ignoreId) {
            $query->where('id', '!=', $ignoreId);
        }

        while ((clone $query)->where('slug', $slug)->exists()) {
            $slug = $base . '-' . $counter;
            $counter++;
        }

        return $slug;
    }

    private function imageMediaUrl(int $assetId, ?int $sellerId, bool $adminActor = false): string
    {
        $asset = MediaAsset::findOrFail($assetId);
        abort_unless($asset->mime_type && str_starts_with($asset->mime_type, 'image/'), 422, 'Selected media must be an image.');
        $allowed = $adminActor || ($sellerId === null
            ? $asset->isInHouseLibrary()
            : $asset->isInSellerLibrary($sellerId));
        abort_unless($allowed, 403, 'You cannot use this media asset.');
        return $asset->url;
    }

    private function galleryOrderUrls(array $entries, ?Product $product, ?int $sellerId, bool $adminActor = false): array
    {
        $existing = $product ? array_filter([$product->thumbnail, ...($product->gallery ?? [])]) : [];
        $urls = [];
        foreach ($entries as $entry) {
            if (isset($entry['media_id'])) {
                $url = $this->imageMediaUrl((int) $entry['media_id'], $sellerId, $adminActor);
            } elseif (isset($entry['url']) && in_array($entry['url'], $existing, true)) {
                $url = $entry['url'];
            } else {
                throw ValidationException::withMessages(['gallery_order' => ['Select an image from this product or the media library.']]);
            }
            if (!in_array($url, $urls, true)) $urls[] = $url;
        }
        return $urls;
    }

    private function validateOptionGroups(array $groups): void
    {
        $keys = [];
        foreach ($groups as $group) {
            $key = mb_strtolower(trim($group['key']));
            if (in_array($key, $keys, true)) throw ValidationException::withMessages(['option_groups' => ['Option names must be unique.']]);
            $keys[] = $key;
            $values = [];
            foreach ($group['values'] as $value) {
                $name = mb_strtolower(trim($value['value']));
                if (in_array($name, $values, true)) throw ValidationException::withMessages(['option_groups' => ['Values within an option must be unique.']]);
                $values[] = $name;
            }
        }
    }

    /** A product with genuine colour variants filters by those variants, not a single product colour. */
    private function hasColorOptionGroup(array $groups): bool
    {
        return collect($groups)->contains(function (array $group): bool {
            return strtolower(trim((string) ($group['key'] ?? ''))) === 'color'
                || strtolower(trim((string) ($group['label'] ?? ''))) === 'color';
        });
    }
}
