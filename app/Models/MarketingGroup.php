<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketingGroup extends Model
{
    protected $fillable = ['name', 'pixel_id', 'capi_access_token', 'tiktok_pixel_id', 'tiktok_access_token', 'google_ads_id', 'google_purchase_label', 'main_seller_id', 'is_active', 'includes_house'];

    protected $hidden = ['capi_access_token', 'tiktok_access_token'];

    protected function casts(): array
    {
        return ['capi_access_token' => 'encrypted', 'tiktok_access_token' => 'encrypted', 'is_active' => 'boolean', 'includes_house' => 'boolean'];
    }

    public function activityLabel(): string
    {
        return 'Ad pixel group: '.$this->name;
    }

    public function sellers(): BelongsToMany
    {
        return $this->belongsToMany(Seller::class, 'marketing_group_seller');
    }

    public function mainSeller(): BelongsTo
    {
        return $this->belongsTo(Seller::class, 'main_seller_id');
    }

    public function attributions(): HasMany
    {
        return $this->hasMany(OrderMarketingAttribution::class);
    }
}
