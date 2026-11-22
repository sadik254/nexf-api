<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;

class MarketingGroup extends Model
{
    protected $fillable = ['name', 'pixel_id', 'capi_access_token', 'is_active', 'includes_house'];

    protected $hidden = ['capi_access_token'];

    protected function casts(): array
    {
        return ['capi_access_token' => 'encrypted', 'is_active' => 'boolean', 'includes_house' => 'boolean'];
    }

    public function sellers(): BelongsToMany
    {
        return $this->belongsToMany(Seller::class, 'marketing_group_seller');
    }

    public function attributions(): HasMany
    {
        return $this->hasMany(OrderMarketingAttribution::class);
    }
}
