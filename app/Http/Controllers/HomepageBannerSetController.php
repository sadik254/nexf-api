<?php

namespace App\Http\Controllers;

use App\Models\HomepageBannerSet;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class HomepageBannerSetController extends Controller
{
    public function index(): JsonResponse
    {
        return response()->json(HomepageBannerSet::query()->orderBy('id')->get());
    }

    /** A new set starts empty, or with copies of another set's banners. */
    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'type' => ['required', Rule::in(array_keys(HomepageBannerSet::SIDE_BANNERS))],
            'name' => ['required', 'string', 'max:120'],
            'copy_from_id' => ['sometimes', 'nullable', 'integer', 'exists:homepage_banner_sets,id'],
        ]);
        $set = DB::transaction(function () use ($data) {
            $set = HomepageBannerSet::create(['type' => $data['type'], 'name' => $data['name']]);
            if (! empty($data['copy_from_id'])) {
                $banners = HomepageBannerSet::findOrFail($data['copy_from_id'])->banners()->orderBy('sort_order')->orderBy('id')->get();
                $sides = 0;
                foreach ($banners as $banner) {
                    // Copy only as many side banners as the destination can display.
                    if ($banner->placement !== 'hero' && $sides++ >= $set->sideBanners()) continue;
                    $copy = $banner->replicate();
                    $copy->banner_set_id = $set->id;
                    $copy->save();
                }
            }

            return $set;
        });

        return response()->json($set, 201);
    }

    public function update(Request $request, HomepageBannerSet $bannerSet): JsonResponse
    {
        $bannerSet->update($request->validate(['name' => ['required', 'string', 'max:120']]));

        return response()->json($bannerSet);
    }

    public function destroy(HomepageBannerSet $bannerSet): JsonResponse
    {
        if (in_array($bannerSet->id, HomepageBannerSet::usedIds(), true)) {
            return response()->json(['message' => 'This banner set is used by the homepage layout. Choose another set there before deleting it.'], 422);
        }
        DB::transaction(function () use ($bannerSet) {
            $bannerSet->banners()->delete();
            $bannerSet->delete();
        });

        return response()->json(['message' => 'Banner set deleted.']);
    }
}
