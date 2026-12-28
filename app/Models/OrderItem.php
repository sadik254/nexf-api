<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class OrderItem extends Model
{
    /**
     * Order rows preserve the purchase-time handle, but links must follow a
     * product rename. Keeping this relation eager-loaded avoids an N+1 query
     * on order, return and review payloads.
     *
     * @var array<int, string>
     */
    protected $with = ['product:id,slug'];
    protected $hidden = ['courier_cancelled'];

    protected $fillable = [
        'order_id',
        'store_group_id',
        'product_id',
        'variation_id',
        'seller_id',
        'product_name',
        'product_slug',
        'product_thumbnail',
        'product_gallery',
        'product_image_variants',
        'sku',
        'variation_attributes',
        'variation_labels',
        'variation_image',
        'line_image',
        'bundle_label',
        'bundle_source_id',
        'bundle_source_label',
        'bundle_source_size',
        'bundle_source_price',
        'bundle_items',
        'quantity',
        'unit_selling_price',
        'unit_buying_price',
        'line_subtotal',
        'line_cost',
        'line_profit',
        'commission_rate',
        'lot_allocations',
        'awaiting_stock',
        'fulfillment_status',
        'tracking_number',
        'courier_tracking_url',
        'courier_provider',
        'courier_consignment_id',
        'courier_invoice',
        'courier_status',
        'courier_created_at',
        'courier_updated_at',
        'courier_error',
        'courier_tracking_message',
        'confirmed_at',
        'shipped_at',
        'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'variation_attributes' => 'array',
            'variation_labels' => 'array',
            'bundle_items' => 'array',
            'bundle_source_size' => 'integer',
            'bundle_source_price' => 'decimal:2',
            'product_gallery' => 'array',
            'product_image_variants' => 'array',
            'quantity' => 'integer',
            'unit_selling_price' => 'decimal:2',
            'unit_buying_price' => 'decimal:2',
            'line_subtotal' => 'decimal:2',
            'line_cost' => 'decimal:2',
            'line_profit' => 'decimal:2',
            'commission_rate' => 'decimal:4',
            'lot_allocations' => 'array',
            'awaiting_stock' => 'boolean',
            'confirmed_at' => 'datetime',
            'shipped_at' => 'datetime',
            'delivered_at' => 'datetime',
            'courier_created_at' => 'datetime',
            'courier_updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (OrderItem $item): void {
            if ($item->isDirty('fulfillment_status') && $item->fulfillment_status === 'confirmed' && !$item->confirmed_at) {
                $item->confirmed_at = now();
            }
        });
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function storeGroup(): BelongsTo
    {
        return $this->belongsTo(OrderStoreGroup::class, 'store_group_id');
    }

    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /** Use the live product handle, falling back to the order snapshot if gone. */
    public function getProductSlugAttribute(?string $value): ?string
    {
        return $this->relationLoaded('product')
            ? ($this->product?->slug ?? $value)
            : $value;
    }

    public function variation(): BelongsTo
    {
        return $this->belongsTo(ProductVariation::class, 'variation_id');
    }

    public function seller(): BelongsTo
    {
        return $this->belongsTo(Seller::class);
    }

    public function review(): HasOne
    {
        return $this->hasOne(Review::class);
    }
}
