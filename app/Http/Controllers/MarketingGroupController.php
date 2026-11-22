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
        return response()->json(MarketingGroup::query()->with('sellers:id,store_name')->orderBy('name')->get()->map(fn ($g) => $this->adminShape($g)));
    }

    public function publicIndex(): JsonResponse
    {
        return response()->json(MarketingGroup::query()->with('sellers:id')->where('is_active', true)->get()->map(fn ($g) => ['id' => $g->id, 'pixel_id' => $g->pixel_id, 'includes_house' => $g->includes_house, 'seller_ids' => $g->sellers->pluck('id')->map(fn ($id) => (int) $id)->values()]));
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
        $data = $request->validate(['name' => ['required', 'string', 'max:120'], 'pixel_id' => ['required', 'string', 'max:64', 'regex:/^[0-9]+$/'], 'capi_access_token' => ['nullable', 'string', 'max:1000'], 'clear_capi_access_token' => ['sometimes', 'boolean'], 'is_active' => ['required', 'boolean'], 'includes_house' => ['required', 'boolean'], 'seller_ids' => ['present', 'array', 'max:100'], 'seller_ids.*' => ['integer', 'distinct', 'exists:sellers,id']]);
        $sellerIds = array_map('intval', $data['seller_ids']);
        if (! $data['includes_house'] && ! $sellerIds) {
            throw ValidationException::withMessages(['seller_ids' => ['A marketing group needs NEXF or at least one store.']]);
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
            $record->fill(collect($data)->only(['name', 'pixel_id', 'is_active', 'includes_house'])->all());
            if ($data['clear_capi_access_token'] ?? false) {
                $record->capi_access_token = null;
            } elseif (array_key_exists('capi_access_token', $data) && $data['capi_access_token'] !== null) {
                $record->capi_access_token = $data['capi_access_token'];
            }
            $record->save();
            $record->sellers()->sync($sellerIds);

            return $record->fresh('sellers:id,store_name');
        });

        return $this->adminShape($saved);
    }

    private function adminShape(MarketingGroup $g): array
    {
        return ['id' => $g->id, 'name' => $g->name, 'pixel_id' => $g->pixel_id, 'has_capi_access_token' => (bool) $g->capi_access_token, 'is_active' => $g->is_active, 'includes_house' => $g->includes_house, 'seller_ids' => $g->sellers->pluck('id')->map(fn ($id) => (int) $id)->values(), 'sellers' => $g->sellers->map(fn (Seller $s) => ['id' => $s->id, 'store_name' => $s->store_name])->values()];
    }
}
