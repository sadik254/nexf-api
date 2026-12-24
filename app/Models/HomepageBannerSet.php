<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A set of hero banners: "three" is a slider with two side banners, "two" a slider with one tall side banner, "one" a full-width slider. */
class HomepageBannerSet extends Model
{
    /** Each type and how many side banners it shows. */
    public const SIDE_BANNERS = ['three' => 2, 'two' => 1, 'one' => 0];

    protected $fillable = ['type', 'name'];

    public function sideBanners(): int
    {
        return self::SIDE_BANNERS[$this->type] ?? 0;
    }

    public function banners(): HasMany
    {
        return $this->hasMany(HomepageBanner::class, 'banner_set_id');
    }

    /** What the set still needs before the homepage can show it, or null when it's ready. */
    public function missing(): ?string
    {
        if (! $this->banners()->where('placement', 'hero')->where('is_active', true)->whereNotNull('image')->exists()) return 'a main banner that is switched on';
        if ($this->banners()->where('placement', '!=', 'hero')->whereNotNull('image')->count() < $this->sideBanners()) return $this->sideBanners() === 1 ? 'a side banner' : 'two side banners';

        return null;
    }

    /**
     * The home layout with each hero block's set filled in: its own pick, else
     * (no pick, or the set is gone) the first set.
     */
    public static function resolve(iterable $sections): array
    {
        $types = self::query()->orderBy('id')->pluck('type', 'id');

        return collect($sections)->map(function ($section) use ($types) {
            if (($section['type'] ?? null) !== 'hero' || $types->isEmpty()) return $section;
            $id = (int) ($section['banner_set_id'] ?? 0);
            if (! $types->has($id)) $id = $types->keys()->first();

            return [...$section, 'banner_set_id' => $id, 'bannerType' => $types[$id]];
        })->values()->all();
    }

    /** Ids of the sets the home layout's hero blocks show, switched on or off. */
    public static function usedIds(): array
    {
        $layout = SiteSetting::find('home_layout')?->payload ?? config('site-content.home_layout');

        return collect(self::resolve($layout))->where('type', 'hero')->pluck('banner_set_id')->filter()->unique()->values()->all();
    }
}
