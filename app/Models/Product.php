<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Product extends Model
{
    protected $appends = [
        'image_variants',
    ];

    protected $fillable = [
        'seller_id',
        'owner_unassigned',
        'created_by_admin_id',
        'created_by_type',
        'created_by_id',
        'category_id',
        'brand_id',
        'name',
        'slug',
        'sku',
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
        'videos',
        'default_buying_price',
        'default_selling_price',
        'compare_at_price', 'discount_kind', 'discount_value', 'option_groups', 'size_chart_id', 'audience', 'color', 'bundles_only',
        'weight_kg',
        'shipping_options',
        'homepage_trending', 'homepage_new_arrival', 'homepage_featured', 'homepage_sort_order',
    ];

    public function scopeAvailableForSale(\Illuminate\Database\Eloquent\Builder $query): \Illuminate\Database\Eloquent\Builder
    {
        return $query->whereIn('products.status', ['active', 'unlisted'])->where('products.owner_unassigned', false)
            ->where(fn($owner) => $owner->whereNull('products.seller_id')->orWhereHas('seller', fn($seller) => $seller->where('status', 'approved')->where('is_active', true)));
    }

    protected function casts(): array
    {
        return [
            'owner_unassigned' => 'boolean',
            'bundles_only' => 'boolean',
            'gallery' => 'array',
            'main_photos' => 'array',
            'main_videos' => 'array',
            'specifications' => 'array',
            'specification_tables' => 'array',
            'videos' => 'array',
            'weight_kg' => 'decimal:2',
            'option_groups' => 'array',
            'shipping_options' => 'array',
            'compare_at_price' => 'decimal:2',
            'discount_value' => 'decimal:2',
            'homepage_trending' => 'boolean',
            'homepage_new_arrival' => 'boolean',
            'homepage_featured' => 'boolean',
            'homepage_sort_order' => 'integer',
        ];
    }

    protected function imageVariants(): Attribute
    {
        return Attribute::get(function () {
            $uploads = app(\App\Services\MediaUploadService::class);
            $urls = array_values(array_filter([$this->thumbnail, ...($this->gallery ?? [])]));

            // The frontend only receives transformation metadata when every
            // image is a direct R2 original. Legacy and transformed URLs must
            // remain untouched by its image loader.
            if (!$urls || collect($urls)->contains(fn ($url) => !$uploads->isR2Original($url))) return null;

            return [
                'thumbnail' => $this->variantsForUrl($this->thumbnail),
                'gallery' => array_map(fn (string $url) => $this->variantsForUrl($url), $this->gallery ?? []),
            ];
        });
    }

    private function variantsForUrl(?string $url): ?array
    {
        $uploads = app(\App\Services\MediaUploadService::class);
        return [
            'preview' => $url,
            'card' => $uploads->imageVariant($url, 'card'),
            'pdp_defaults' => $uploads->imageVariant($url, 'pdp_defaults'),
            'pdp_zoom' => $uploads->imageVariant($url, 'pdp_zoom'),
            'thumb' => $uploads->imageVariant($url, 'thumb'),
        ];
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }

    public function category(): BelongsTo
    {
        return $this->belongsTo(ProductCategory::class, 'category_id');
    }

    public function brand(): BelongsTo { return $this->belongsTo(Brand::class)->withTrashed(); }
    public function tags(): BelongsToMany { return $this->belongsToMany(Tag::class)->withTrashed(); }
    public function collections(): BelongsToMany { return $this->belongsToMany(ProductCollection::class, 'collection_product'); }

    public function variations(): HasMany
    {
        return $this->hasMany(ProductVariation::class);
    }

    public function categoryPlacements(): HasMany
    {
        return $this->hasMany(ProductCategoryPlacement::class)->orderBy('id');
    }

    public function bundles(): HasMany
    {
        return $this->hasMany(ProductBundle::class)->orderBy('sort_order')->orderBy('id');
    }

    public function lots(): HasMany
    {
        return $this->hasMany(ProductLot::class);
    }

    public function orderItems(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function reviews(): HasMany { return $this->hasMany(Review::class); }
    public function questions(): HasMany { return $this->hasMany(ProductQuestion::class); }
    public function sizeChart(): BelongsTo { return $this->belongsTo(SizeChart::class); }
}
