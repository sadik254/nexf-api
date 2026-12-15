<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class OrderMarketingAttribution extends Model
{
    protected $fillable = ['order_id', 'marketing_group_id', 'marketing_group_name', 'pixel_id', 'event_id', 'value', 'currency', 'contents', 'browser_context', 'status', 'attempts', 'next_attempt_at', 'sent_at', 'last_error'];

    protected function casts(): array
    {
        return ['value' => 'decimal:2', 'contents' => 'array', 'browser_context' => 'array', 'next_attempt_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function marketingGroup(): BelongsTo
    {
        return $this->belongsTo(MarketingGroup::class);
    }

    public function deliveries(): HasMany
    {
        return $this->hasMany(OrderMarketingDelivery::class);
    }
}
