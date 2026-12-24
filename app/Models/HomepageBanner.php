<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class HomepageBanner extends Model
{

    protected $appends = ['original_image'];

    public function getOriginalImageAttribute(): ?string
    {
        return $this->attributes['image'] ?? null;
    }
    protected $fillable = ['banner_set_id', 'placement', 'image', 'wide_image', 'href', 'title', 'emphasis', 'subtitle', 'eyebrow', 'eyebrow_pill', 'text_alignment', 'line_alignment', 'text_sizes', 'text_styles', 'text_offsets', 'custom_text', 'cta', 'theme', 'is_active', 'sort_order'];
    protected function casts(): array { return ['banner_set_id' => 'integer', 'is_active' => 'boolean', 'eyebrow_pill' => 'boolean', 'text_sizes' => 'array', 'text_styles' => 'array', 'text_offsets' => 'array', 'custom_text' => 'array', 'sort_order' => 'integer']; }
}
