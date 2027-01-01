<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use SoftDeletes;

    public function scopePlacedBetween($query, $from, $to)
    {
        return $query->whereRaw('COALESCE(orders.placed_at, orders.created_at) BETWEEN ? AND ?', [$from, $to]);
    }
    public const MANUAL_PAYMENT_CODES = ['bangla_qr', 'bkash', 'nagad', 'rocket', 'upay', 'bank'];
    protected $with = ['couponRedemptions.coupon'];
    protected $appends = ['applied_discounts', 'payable', 'credited_amount', 'refund_requires_manual'];
    protected $hidden = ['couponRedemptions', 'refund_ownership_verified', 'cashback_policy', 'refundParcels', 'cancelled_by_admin_id', 'refunded_by_admin_id', 'payment_received_by_admin_id'];

    public function toArray(): array
    {
        $result = parent::toArray();
        if (request()->is('api/admin/*') && (request()->attributes->get('order_actor') ?? request()->user()) instanceof Admin) {
            $actors = app(\App\Services\ConsoleActorService::class);
            $result['refunded_by'] = $actors->visible('admin', $this->refunded_by_admin_id, request());
            $result['payment_received_by'] = $actors->visible('admin', $this->payment_received_by_admin_id, request());
        }
        return $result;
    }

    public function getCreditedAmountAttribute($value): float
    {
        if (array_key_exists('credited_amount', $this->attributes)) return (float) $this->attributes['credited_amount'];
        if ($value !== null) return (float) $value;
        if (! $this->exists || ! array_key_exists('customer_id', $this->attributes)) return 0.0;
        $net = $this->walletTransactions()->whereIn('kind', ['cancellation_credit', 'cancellation_reversal'])
            ->selectRaw("COALESCE(SUM(CASE WHEN type = 'credit' THEN amount ELSE -amount END), 0) AS total")->value('total');
        return round(max(0, (float) $net), 2);
    }

    public function getRefundRequiresManualAttribute(): ?bool
    {
        if (! array_key_exists('refund_ownership_verified', $this->attributes)) return null;
        if (! $this->customer_id || $this->claimed_at !== null) return true;
        if ($this->refund_ownership_verified) return false;
        $customer = $this->relationLoaded('customer') && array_key_exists('email_verified_at', $this->customer?->getAttributes() ?? [])
            ? $this->customer : Customer::query()->find($this->customer_id, ['id', 'email_verified_at']);
        $placed = $this->placed_at ?? $this->created_at;
        return ! ($customer?->email_verified_at && $placed && $placed->gt($customer->email_verified_at));
    }
    protected $fillable = [
        'order_number',
        'customer_id',
        'claimed_at',
        'refund_ownership_verified',
        'refunded_at',
        'refunded_amount',
        'refunded_to',
        'refunded_method',
        'refunded_number',
        'refunded_reference',
        'previous_balance',
        'created_by_admin_id',
        'placed_in',
        'reseller_id',
        'payment_method_id',
        'shipping_method_id',
        'coupon_id',
        'status',
        'payment_status',
        'payment_method_code',
        'payment_method_name',
        'shipping_method_code',
        'shipping_method_name',
        'shipping_charge',
        'shipping_currency',
        'coupon_code',
        'subtotal',
        'discount_total',
        'manual_discount_kind',
        'manual_discount_value',
        'total',
        'paid_amount',
        'wallet_amount',
        'wallet_reward_amount',
        'wallet_withdrawable_amount',
        'payment_reference',
        'payment_sender',
        'payment_amount',
        'payment_submitted_at',
        'payment_received_at',
        'payment_rejected_at',
        'shipping_name',
        'shipping_phone',
        'shipping_email',
        'ip_address',
        'shipping_address',
        'shipping_area',
        'shipping_district',
        'device_id',
        'notes',
        'internal_note',
        'is_guest',
        'staff_order',
        'manual_ship',
        'stock_request',
        'exchange_for',
        'placed_at',
        'packed_at',
        'payment_paid_at',
        'cancelled_at',
        'cancelled_by',
        'cancelled_by_admin_id',
        'reseller_commission_rate',
        'reseller_monthly_target',
    ];

    protected function casts(): array
    {
        return [
            'shipping_charge' => 'decimal:2',
            'subtotal' => 'decimal:2',
            'discount_total' => 'decimal:2',
            'manual_discount_value' => 'decimal:2',
            'total' => 'decimal:2',
            'paid_amount' => 'decimal:2',
            'wallet_amount' => 'decimal:2',
            'wallet_reward_amount' => 'decimal:2',
            'wallet_withdrawable_amount' => 'decimal:2',
            'payment_amount' => 'decimal:2',
            'is_guest' => 'boolean',
            'claimed_at' => 'datetime',
            'refund_ownership_verified' => 'boolean',
            'cashback_policy' => 'array',
            'refunded_at' => 'datetime',
            'refunded_amount' => 'decimal:2',
            'previous_balance' => 'decimal:2',
            'staff_order' => 'boolean',
            'manual_ship' => 'boolean',
            'stock_request' => 'boolean',
            'placed_at' => 'datetime',
            'packed_at' => 'datetime',
            'payment_paid_at' => 'datetime',
            'payment_submitted_at' => 'datetime',
            'payment_received_at' => 'datetime',
            'payment_rejected_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'reseller_commission_rate' => 'decimal:4',
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (Order $order): void {
            if (($order->isDirty('cancelled_by') && $order->cancelled_by !== 'admin') || ($order->isDirty('cancelled_at') && $order->cancelled_at === null)) {
                $order->cancelled_by_admin_id = null;
            }
            if ($order->isDirty('payment_status') && $order->payment_status === 'paid' && !$order->payment_paid_at) {
                $order->payment_paid_at = now();
            }
            if ($order->isDirty('paid_amount') && in_array($order->payment_method_code, self::MANUAL_PAYMENT_CODES, true)) {
                $order->payment_received_at = (float) $order->paid_amount > 0 ? ($order->payment_received_at ?? now()) : null;
                $actor = request()->attributes->get('order_actor') ?? request()->user();
                $order->payment_received_by_admin_id = $order->payment_received_at && $actor instanceof Admin ? $actor->id : null;
            }
        });
        // Money in or out changes what each unshipped parcel collects on delivery.
        static::saved(function (Order $order): void {
            if ($order->wasChanged(['paid_amount', 'payment_status', 'wallet_amount'])) app(\App\Services\SubOrderService::class)->allocate($order);
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }
    public function createdBy(): BelongsTo { return $this->belongsTo(Admin::class, 'created_by_admin_id'); }
    public function cancelledByAdmin(): BelongsTo { return $this->belongsTo(Admin::class, 'cancelled_by_admin_id')->withTrashed(); }
    /** Website orders have no console actor; legacy console orders keep the creator fallback. */
    protected function placedIn(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn ($value) => $value ?: ($this->created_by_admin_id ? 'console' : 'web'));
    }
    public function reseller(): BelongsTo { return $this->belongsTo(Reseller::class); }

    public function items(): HasMany
    {
        return $this->hasMany(OrderItem::class);
    }

    public function walletTransactions(): HasMany
    {
        return $this->hasMany(CustomerWalletTransaction::class);
    }

    /** Manual transfers stay private to NEXF until payment is received. */
    public function scopeVisibleToSeller($query)
    {
        return $query->where(function ($orders): void {
            $orders->whereNotIn('payment_method_code', self::MANUAL_PAYMENT_CODES)
                ->orWhere('paid_amount', '>', 0)
                ->orWhereHas('items', fn ($items) => $items->whereIn('fulfillment_status', ['confirmed', 'packed', 'shipped', 'delivered', 'return_pending', 'returned']));
        });
    }

    public function isHeldFromSeller(): bool
    {
        return in_array($this->payment_method_code, self::MANUAL_PAYMENT_CODES, true)
            && (float) ($this->paid_amount ?? 0) <= 0
            && ! $this->items()->whereIn('fulfillment_status', ['confirmed', 'packed', 'shipped', 'delivered', 'return_pending', 'returned'])->exists();
    }

    public function refundParcels(): HasMany { return $this->hasMany(OrderRefundParcel::class); }

    public function storeGroups(): HasMany
    {
        return $this->hasMany(OrderStoreGroup::class);
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function shippingMethod(): BelongsTo
    {
        return $this->belongsTo(ShippingMethod::class);
    }

    public function coupon(): BelongsTo
    {
        return $this->belongsTo(Coupon::class);
    }

    public function couponRedemptions(): HasMany
    {
        return $this->hasMany(CouponRedemption::class);
    }

    protected function appliedDiscounts(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn () => $this->couponRedemptions->map(fn (CouponRedemption $redemption) => [
            'name' => $redemption->coupon_name ?: $redemption->coupon_code,
            'code' => $redemption->coupon_code,
            'kind' => $redemption->is_automatic ? 'automatic' : 'coupon',
            'amount' => (float) $redemption->discount_amount,
            'shipping' => $redemption->coupon
                ? ($redemption->coupon->discount_kind === 'shipping' || $redemption->coupon->applies_to === 'shipping')
                : null,
        ])->values()->all());
    }

    /** @return list<array{label: string, amount: float}> */
    public function discountLines(): array
    {
        $left = round((float) $this->discount_total, 2);
        if ($left <= 0) return [];

        $discounts = $this->applied_discounts;
        if ($discounts === [] && $this->coupon_code && ! $this->coupon?->is_automatic && ! str_starts_with(strtoupper($this->coupon_code), 'AUTO-')) {
            return [['label' => "Coupon ({$this->coupon_code})", 'amount' => $left]];
        }

        $lines = [];
        foreach ($discounts as $discount) {
            $automatic = $discount['kind'] === 'automatic';
            if ($discount['shipping'] || ($automatic && $discount['shipping'] === null)) continue;
            if ($automatic && (! $discount['name'] || $discount['name'] === $discount['code'])) continue;
            $amount = round(min($left, $discount['amount']), 2);
            if ($amount <= 0) continue;
            $label = $automatic ? $discount['name'] : (! empty($discount['code']) ? "Coupon ({$discount['code']})" : 'Discount');
            $lines[] = ['label' => $label, 'amount' => $amount];
            $left = round($left - $amount, 2);
        }
        if ($left > 0) $lines[] = ['label' => 'Discount', 'amount' => $left];

        return $lines;
    }

    protected function payable(): \Illuminate\Database\Eloquent\Casts\Attribute
    {
        return \Illuminate\Database\Eloquent\Casts\Attribute::get(fn () => round(max(0, (float) $this->total - (float) ($this->wallet_amount ?? 0)) + (float) ($this->previous_balance ?? 0), 2));
    }
}
