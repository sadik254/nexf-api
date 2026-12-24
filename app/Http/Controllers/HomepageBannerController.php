<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\HomepageBanner;
use App\Models\HomepageBannerSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class HomepageBannerController extends Controller
{
    public function index(): JsonResponse
    {
        // Only the sets the home layout shows; each has its slider and the side banners its type shows.
        $rows = HomepageBanner::query()->where(fn ($q) => $q->whereNull('banner_set_id')->orWhereIn('banner_set_id', HomepageBannerSet::usedIds()))
            ->whereNotNull('image')->orderBy('sort_order')->orderBy('id')->get();
        $sides = HomepageBannerSet::query()->get()->mapWithKeys(fn ($set) => [$set->id => $set->sideBanners()]);
        $hero = $rows->filter(fn ($b) => $b->placement === 'hero' && $b->is_active);
        $side = $rows->filter(fn ($b) => $b->placement !== 'hero')->groupBy(fn ($b) => (int) $b->banner_set_id)->flatMap(fn ($set, $id) => $set->take($sides[$id] ?? 2));
        return response()->json($hero->concat($side)->values());
    }

    public function indexAdmin(): JsonResponse
    {
        return response()->json(HomepageBanner::query()->orderBy('sort_order')->orderBy('id')->get());
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $this->validated($request, true);
        foreach (['image', 'wide_image'] as $field) if ($request->hasFile($field)) $data[$field] = $this->upload($request->file($field));
        // A caller that names no set adds to the first one.
        $data['banner_set_id'] ??= HomepageBannerSet::query()->orderBy('id')->value('id');
        if ($data['placement'] !== 'hero' && HomepageBannerSet::find($data['banner_set_id'])?->sideBanners() === 0) {
            throw ValidationException::withMessages(['placement' => 'A 1 banner set has no side banners.']);
        }
        $banner = HomepageBanner::create($data);
        return response()->json(['message' => 'Homepage banner created.', 'banner' => $banner], 201);
    }

    public function update(Request $request, HomepageBanner $homepageBanner): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $this->validated($request, false);
        $this->assertHeroRemainsVisible($homepageBanner, $data, false);
        if (($data['placement'] ?? $homepageBanner->placement) !== 'hero' && HomepageBannerSet::find($homepageBanner->banner_set_id)?->sideBanners() === 0) {
            throw ValidationException::withMessages(['placement' => 'A 1 banner set has no side banners.']);
        }
        $needed = HomepageBannerSet::find($homepageBanner->banner_set_id)?->sideBanners() ?? 2;
        if ($homepageBanner->placement !== 'hero' && ($data['placement'] ?? $homepageBanner->placement) === 'hero' && $this->inUse($homepageBanner)
            && HomepageBanner::where('banner_set_id', $homepageBanner->banner_set_id)->where('placement', '!=', 'hero')->count() <= $needed) {
            throw ValidationException::withMessages(['placement' => 'This banner set needs its side banners.']);
        }
        foreach (['image', 'wide_image'] as $field) if ($request->hasFile($field)) $data[$field] = $this->upload($request->file($field));
        $homepageBanner->fill($data)->save();
        return response()->json(['message' => 'Homepage banner updated.', 'banner' => $homepageBanner]);
    }

    public function destroy(Request $request, HomepageBanner $homepageBanner): JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->assertHeroRemainsVisible($homepageBanner, [], true);
        $needed = HomepageBannerSet::find($homepageBanner->banner_set_id)?->sideBanners() ?? 2;
        if ($homepageBanner->placement !== 'hero' && $this->inUse($homepageBanner) && HomepageBanner::where('banner_set_id', $homepageBanner->banner_set_id)->where('placement', '!=', 'hero')->count() <= $needed) {
            throw ValidationException::withMessages(['banner' => $needed === 1 ? 'The homepage needs a side banner.' : 'The homepage needs two side banners.']);
        }
        $homepageBanner->delete();
        return response()->json(['message' => 'Homepage banner deleted.']);
    }

    public function reorder(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);
        $data = $request->validate(['group' => ['required', 'in:hero,side'], 'ids' => ['required', 'array'], 'ids.*' => ['required', 'integer', 'distinct']]);
        $rows = \Illuminate\Support\Facades\DB::transaction(function () use ($data) {
            $first = HomepageBanner::query()->whereKey($data['ids'][0])->lockForUpdate()->first();
            if (! $first) throw ValidationException::withMessages(['ids' => 'The banner list has changed. Reload and try again.']);
            $rows = HomepageBanner::query()->where('banner_set_id', $first->banner_set_id)->where('placement', $data['group'] === 'hero' ? '=' : '!=', 'hero')->lockForUpdate()->get();
            $expected = $rows->pluck('id')->sort()->values()->all();
            $supplied = collect($data['ids'])->map(fn ($id) => (int) $id)->sort()->values()->all();
            if ($expected !== $supplied) throw ValidationException::withMessages(['ids' => 'The banner list has changed. Reload and try again.']);
            foreach ($data['ids'] as $position => $id) $rows->firstWhere('id', $id)->update(['sort_order' => $position]);
            return $rows->sortBy('sort_order')->values();
        });
        return response()->json($rows);
    }

    private function validated(Request $request, bool $creating): array
    {
        $data = $request->validate([
            ...($creating ? ['banner_set_id' => ['sometimes', 'nullable', 'integer', 'exists:homepage_banner_sets,id']] : []),
            'placement' => [$creating ? 'required' : 'sometimes', 'in:hero,side_top,side_bottom'],
            'image' => [$creating ? 'required' : 'sometimes'],
            'wide_image' => ['sometimes', 'nullable'],
            'cta' => ['sometimes', 'nullable', 'string', 'max:100'],
            'theme' => ['sometimes', 'nullable', \Illuminate\Validation\Rule::in(['slate','gray','zinc','neutral','white','red','orange','amber','yellow','lime','green','emerald','teal','cyan','sky','blue','indigo','violet','purple','fuchsia','pink','rose'])],
            'href' => ['sometimes', 'string', 'max:2048'],
            'title' => ['sometimes', 'nullable', 'string', 'max:100'],
            'eyebrow' => ['sometimes', 'nullable', 'string', 'max:100'],
            'eyebrow_pill' => ['sometimes', 'boolean'],
            'text_alignment' => ['sometimes', 'nullable', 'in:left,center,right,top,bottom'],
            'line_alignment' => ['sometimes', 'nullable', 'in:left,center,right'],
            'text_sizes' => ['sometimes', 'nullable', 'json'],
            'text_styles' => ['sometimes', 'nullable', 'json'],
            'text_offsets' => ['sometimes', 'nullable', 'json'],
            'custom_text' => ['sometimes', 'nullable', 'json', 'max:20000'],
            'emphasis' => ['sometimes', 'nullable', 'string', 'max:100'],
            'subtitle' => ['sometimes', 'nullable', 'string', 'max:160'],
            'is_active' => ['sometimes', 'boolean'],
            'sort_order' => ['sometimes', 'integer', 'min:0'],
        ]);
        foreach (['text_sizes' => 'textSizes', 'text_styles' => 'textStyles', 'text_offsets' => 'textOffsets', 'custom_text' => 'customText'] as $field => $method) {
            if (array_key_exists($field, $data)) $data[$field] = $this->{$method}($data[$field]);
        }
        foreach (['image', 'wide_image'] as $field) {
            if ($request->hasFile($field)) {
                $request->validate([$field => ['file', 'image', 'max:5120']]);
            } elseif (isset($data[$field])) {
                $request->validate([$field => ['string', 'url', $field === 'wide_image' ? 'max:1000' : 'max:2048', 'regex:/^https:\/\//']]);
                $existing = $request->route('homepageBanner');
                $actor = $request->user();
                $imageInLibrary = \App\Models\MediaAsset::query()
                    ->where('url', $data[$field])->whereIn('owner_type', ['admin', 'seller'])->where('mime_type', 'like', 'image/%')
                    ->when($actor instanceof Admin && $actor->isHouseStaff(), fn ($query) => $query->whereHas('storeLibraries', fn ($libraries) => $libraries->where('library_key', 'house')))
                    ->exists();
                if (!$imageInLibrary && (!$existing || $existing->{$field} !== $data[$field])) {
                    throw ValidationException::withMessages([$field => 'Choose an image from your media library.']);
                }
            }
        }
        if (isset($data['href']) && !(str_starts_with($data['href'], '/') && !str_starts_with($data['href'], '//')) && !preg_match('~^https?://[^\s]+$~i', $data['href'])) {
            throw ValidationException::withMessages(['href' => 'Use an internal path or HTTP/HTTPS link.']);
        }
        return $data;
    }

    /** Each text's size in percent (the form sends them as JSON), without the ones at their usual size. */
    private function textSizes(?string $json): ?array
    {
        $sizes = json_decode($json ?? '', true) ?? [];
        $fields = ['eyebrow', 'title', 'emphasis', 'subtitle', 'cta'];
        $valid = is_array($sizes) && ! array_diff(array_keys($sizes), $fields)
            && collect($sizes)->every(fn ($size) => is_int($size) && $size >= 50 && $size <= 200);
        if (! $valid) throw ValidationException::withMessages(['text_sizes' => 'Text sizes go from 50% to 200%.']);

        return array_filter($sizes, fn ($size) => $size !== 100) ?: null;
    }

    /** Bold and italic of the title and emphasis (JSON), without the ones at their usual look. */
    private function textStyles(?string $json): ?array
    {
        $styles = json_decode($json ?? '', true) ?? [];
        $usual = ['title' => ['bold' => true, 'italic' => true], 'emphasis' => ['bold' => true, 'italic' => false]];
        $valid = is_array($styles) && ! array_diff_key($styles, $usual)
            && collect($styles)->every(fn ($style, $field) => is_array($style) && ! array_diff_key($style, $usual[$field]) && collect($style)->every(fn ($on) => is_bool($on)));
        if (! $valid) throw ValidationException::withMessages(['text_styles' => 'The title and emphasis can be bold or italic.']);
        foreach ($styles as $field => $style) $styles[$field] = array_diff_assoc($style, $usual[$field]);

        return array_filter($styles) ?: null;
    }

    /** How far the text starts from its side, in percent of the picture's width (JSON); a screen left out keeps its usual distance. */
    private function textOffsets(?string $json): ?array
    {
        $offsets = json_decode($json ?? '', true) ?? [];
        $max = ['desktop' => 60, 'phone' => 40];
        $valid = is_array($offsets) && ! array_diff_key($offsets, $max)
            && collect($offsets)->every(fn ($offset, $screen) => is_int($offset) && $offset >= 0 && $offset <= $max[$screen]);
        if (! $valid) throw ValidationException::withMessages(['text_offsets' => 'Distance from side goes up to 60% on desktop and 40% on mobile.']);

        return $offsets ?: null;
    }

    /**
     * The Custom tab's text (JSON): lines of styled pieces, and whether it shows in place of the usual texts.
     * Rebuilt from known fields only, so nothing else gets stored.
     */
    private function customText(?string $json): ?array
    {
        $custom = json_decode($json ?? '', true);
        if ($custom === null || $custom === []) return null;
        $rules = \Illuminate\Support\Facades\Validator::make(['c' => $custom], [
            'c' => ['array:active,lines'],
            'c.active' => ['required', 'boolean:strict'],
            'c.lines' => ['present', 'list', 'max:12'],
            'c.lines.*' => ['present', 'list', 'max:60'],
            'c.lines.*.*' => ['array:text,size,font,bold,italic,underline,spaced,pill,tracking,leading'],
            'c.lines.*.*.text' => ['present', 'string'],
            'c.lines.*.*.size' => ['required', 'integer', 'between:10,120'],
            'c.lines.*.*.font' => ['required', 'in:display,dmserif,abril,bodoni,fraunces,yeseva,gloock,rozha,notoserif,baskerville,lora,cinzel,vidaloka,playfairsc,librebodoni,chonburi,garamond,marcellus,instrument,sourceserif,sans,poppins,montserrat,raleway,jost,oswald,bebas,anton,archivo,spartan,outfit,syne,inter,dmsans,manrope,urbanist,grotesk,josefin,kanit,unbounded'],
            'c.lines.*.*.bold' => ['boolean:strict'],
            'c.lines.*.*.italic' => ['boolean:strict'],
            'c.lines.*.*.underline' => ['boolean:strict'],
            'c.lines.*.*.spaced' => ['boolean:strict'],
            'c.lines.*.*.pill' => ['boolean:strict'],
            // Letter spacing and line height in percent of the text's size.
            'c.lines.*.*.tracking' => ['integer', 'between:-10,50'],
            'c.lines.*.*.leading' => ['integer', 'between:80,250'],
        ]);
        if ($rules->fails()) throw ValidationException::withMessages(['custom_text' => 'The custom text is not valid. It takes up to 12 lines, sized 10 to 120.']);
        if (mb_strlen(collect($custom['lines'])->flatten(1)->implode('text', '')) > 400) throw ValidationException::withMessages(['custom_text' => 'Custom text takes up to 400 characters.']);

        return $custom;
    }

    private function authorizeAdmin(Request $request): void
    {
        abort_unless($request->user() instanceof Admin, 403, 'Forbidden.');
    }

    private function inUse(HomepageBanner $banner): bool
    {
        return $banner->banner_set_id === null || in_array((int) $banner->banner_set_id, HomepageBannerSet::usedIds(), true);
    }

    /** The storefront slider must always retain an active slide. */
    private function assertHeroRemainsVisible(HomepageBanner $banner, array $data, bool $deleting): void
    {
        if ($banner->placement !== 'hero' || !$banner->is_active || (!$deleting && ($data['is_active'] ?? true) && ($data['placement'] ?? $banner->placement) === 'hero')) return;
        if (!$this->inUse($banner)) return;
        $otherActive = HomepageBanner::query()->where('banner_set_id', $banner->banner_set_id)->where('placement', 'hero')->where('is_active', true)->whereKeyNot($banner->id)->exists();
        if (!$otherActive) throw ValidationException::withMessages(['is_active' => ['The hero slider needs at least one visible banner.']]);
    }

    private function upload($file): string
    {
        return app(\App\Services\MediaUploadService::class)->upload($file, 'banners');
    }
}
