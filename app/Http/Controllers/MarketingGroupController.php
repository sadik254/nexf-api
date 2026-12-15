<?php

namespace App\Http\Controllers;

use App\Models\MarketingGroup;
use App\Models\Seller;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MarketingGroupController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(MarketingGroup::query()->with(['sellers:id,store_name', 'mainSeller:id,store_name'])->orderBy('name')->get()->map(fn ($g) => $this->adminShape($g)));
    }

    public function publicIndex(): JsonResponse
    {
        return response()->json(MarketingGroup::query()->with('sellers:id')->where('is_active', true)
            ->where(fn ($query) => $query->whereNotNull('pixel_id')->orWhereNotNull('tiktok_pixel_id')->orWhereNotNull('google_ads_id'))
            ->get()->map(fn ($g) => [
                'id' => $g->id,
                'pixel_id' => $g->pixel_id,
                'tiktok_pixel_id' => $g->tiktok_pixel_id,
                'google_ads_id' => $g->google_ads_id,
                'google_purchase_label' => $g->google_purchase_label,
                'includes_house' => $g->includes_house,
                'seller_ids' => $g->sellers->pluck('id')->map(fn ($id) => (int) $id)->values(),
            ]));
    }

    public function store(Request $request): JsonResponse
    {
        return response()->json($this->save($request), 201);
    }

    public function update(Request $request, MarketingGroup $marketingGroup): JsonResponse
    {
        return response()->json($this->save($request, $marketingGroup));
    }

    public function destroy(MarketingGroup $marketingGroup): JsonResponse
    {
        $marketingGroup->delete();

        return response()->json(['message' => 'Marketing group deleted.']);
    }

    private function save(Request $request, ?MarketingGroup $group = null): array
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'pixel_id' => ['nullable', 'string', 'max:64', 'regex:/^[0-9]+$/'],
            'capi_access_token' => ['nullable', 'string', 'max:1000'],
            'clear_capi_access_token' => ['sometimes', 'boolean'],
            'tiktok_pixel_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9]+$/'],
            'tiktok_access_token' => ['nullable', 'string', 'max:2000'],
            'clear_tiktok_access_token' => ['sometimes', 'boolean'],
            'google_ads_id' => ['nullable', 'string', 'max:32', 'regex:/^AW-[0-9]+$/'],
            'google_purchase_label' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9_-]+$/'],
            'main_seller_id' => ['nullable', 'integer', 'exists:sellers,id'],
            'is_active' => ['required', 'boolean'],
            'includes_house' => ['required', 'boolean'],
            'seller_ids' => ['present', 'array', 'max:100'],
            'seller_ids.*' => ['integer', 'distinct', 'exists:sellers,id'],
        ]);
        $sellerIds = array_map('intval', $data['seller_ids']);
        if (! $data['includes_house'] && ! $sellerIds) {
            throw ValidationException::withMessages(['seller_ids' => ['A marketing group needs NEXF or at least one store.']]);
        }
        if (blank($data['pixel_id'] ?? null) && blank($data['tiktok_pixel_id'] ?? null) && blank($data['google_ads_id'] ?? null)) {
            throw ValidationException::withMessages(['pixel_id' => ['Add a Meta Pixel, TikTok Pixel, or Google Ads tag.']]);
        }
        if (filled($data['google_ads_id'] ?? null) && blank($data['google_purchase_label'] ?? null)) {
            throw ValidationException::withMessages(['google_purchase_label' => ['A Google purchase label is required with a Google Ads tag.']]);
        }
        if (blank($data['google_ads_id'] ?? null) && filled($data['google_purchase_label'] ?? null)) {
            throw ValidationException::withMessages(['google_purchase_label' => ['A Google purchase label needs a Google Ads tag.']]);
        }
        if (filled($data['main_seller_id'] ?? null) && ! in_array((int) $data['main_seller_id'], $sellerIds, true)) {
            throw ValidationException::withMessages(['main_seller_id' => ['The main store must belong to this marketing group.']]);
        }
        $saved = DB::transaction(function () use ($data, $sellerIds, $group) {
            $others = MarketingGroup::query()->when($group, fn ($q) => $q->whereKeyNot($group->id))->lockForUpdate()->with('sellers:id')->get();
            if ($data['includes_house'] && $others->contains(fn ($g) => $g->includes_house)) {
                throw ValidationException::withMessages(['includes_house' => ['NEXF can belong to only one marketing group.']]);
            }
            $taken = $others->flatMap(fn ($g) => $g->sellers->pluck('id'))->map(fn ($id) => (int) $id)->all();
            if (array_intersect($sellerIds, $taken)) {
                throw ValidationException::withMessages(['seller_ids' => ['A store can belong to only one marketing group.']]);
            }
            $record = $group ? MarketingGroup::query()->lockForUpdate()->findOrFail($group->id) : new MarketingGroup;
            $record->fill(collect($data)->only(['name', 'pixel_id', 'tiktok_pixel_id', 'google_ads_id', 'google_purchase_label', 'main_seller_id', 'is_active', 'includes_house'])->all());
            if ($record->main_seller_id !== null && ! in_array((int) $record->main_seller_id, $sellerIds, true)) {
                $record->main_seller_id = null;
            }
            if ($data['clear_capi_access_token'] ?? false) {
                $record->capi_access_token = null;
            } elseif (array_key_exists('capi_access_token', $data) && $data['capi_access_token'] !== null) {
                $record->capi_access_token = $data['capi_access_token'];
            }
            if ($data['clear_tiktok_access_token'] ?? false) {
                $record->tiktok_access_token = null;
            } elseif (array_key_exists('tiktok_access_token', $data) && $data['tiktok_access_token'] !== null) {
                $record->tiktok_access_token = $data['tiktok_access_token'];
            }
            $record->save();
            $record->sellers()->sync($sellerIds);

            return $record->fresh(['sellers:id,store_name', 'mainSeller:id,store_name']);
        });

        return $this->adminShape($saved);
    }

    private function adminShape(MarketingGroup $g): array
    {
        return [
            'id' => $g->id,
            'name' => $g->name,
            'pixel_id' => $g->pixel_id,
            'has_capi_access_token' => (bool) $g->capi_access_token,
            'tiktok_pixel_id' => $g->tiktok_pixel_id,
            'has_tiktok_access_token' => (bool) $g->tiktok_access_token,
            'google_ads_id' => $g->google_ads_id,
            'google_purchase_label' => $g->google_purchase_label,
            'main_seller_id' => $g->main_seller_id,
            'is_active' => $g->is_active,
            'includes_house' => $g->includes_house,
            'seller_ids' => $g->sellers->pluck('id')->map(fn ($id) => (int) $id)->values(),
            'sellers' => $g->sellers->map(fn (Seller $s) => ['id' => $s->id, 'store_name' => $s->store_name])->values(),
        ];
    }
}
