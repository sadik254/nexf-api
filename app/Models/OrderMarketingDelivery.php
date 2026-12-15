<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class OrderMarketingDelivery extends Model
{
    protected $fillable = ['order_marketing_attribution_id', 'platform', 'status', 'attempts', 'next_attempt_at', 'sent_at', 'last_error'];

    protected function casts(): array
    {
        return ['next_attempt_at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function attribution(): BelongsTo
    {
        return $this->belongsTo(OrderMarketingAttribution::class, 'order_marketing_attribution_id');
    }
}
