<?php

namespace App\Http\Controllers;

use App\Models\Admin;
use App\Models\LandingPage;
use App\Models\Product;
use App\Models\Review;
use App\Services\ProductHtmlSanitizer;
use App\Services\ProductVideoThumbnailService;
use Illuminate\Database\QueryException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class LandingPageController extends Controller
{
    private const RESERVED = ['about', 'account', 'api', 'assets', 'brands', 'cancellation', 'careers', 'cart', 'cdn-cgi', 'checkout', 'contact', 'dashboard', 'dev', 'forgot-password', 'icons', 'landing-preview', 'login', 'nxadmin', 'offers', 'privacy', 'product', 'products', 'register', 'reseller', 'returns', 'robots', 'search', 'seller', 'seller-onboarding', 'shipping', 'shop', 'sitemap', 'stores', 'terms', 'verify-email'];

    public function index(Request $request): JsonResponse
    {
        $this->authorizeEditor($request);

        $pages = LandingPage::latest()->get();
        $thumbnails = app(ProductVideoThumbnailService::class)->forUrls($pages->flatMap(fn ($page) => $this->videoUrls($page->payload)));

        return response()->json($pages->map(fn ($page) => $this->shape($page, $thumbnails))->values());
    }

    public function show(string $slug): JsonResponse
    {
        $page = LandingPage::where('slug', $slug)->where('enabled', true)->firstOrFail();
        $data = $this->shape($page);
        abort_if(count($data['products']) === 0, 404);

        return response()->json($data);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeEditor($request);
        $data = $this->validatePage($request);
        try {
            $page = LandingPage::create(['slug' => $data['slug'], 'enabled' => $data['enabled'], 'headline' => $data['headline'] ?? '', 'payload' => $data]);
        } catch (QueryException $exception) {
            if (LandingPage::where('slug', $data['slug'])->exists()) {
                throw ValidationException::withMessages(['slug' => ['Another landing page uses this address, try another.']]);
            }
            throw $exception;
        }

        return response()->json($this->shape($page), 201);
    }

    public function update(Request $request, LandingPage $landingPage): JsonResponse
    {
        $this->authorizeEditor($request);
        $data = $this->validatePage($request, $landingPage);
        try {
            $landingPage->update(['slug' => $data['slug'], 'enabled' => $data['enabled'], 'headline' => $data['headline'] ?? '', 'payload' => $data]);
        } catch (QueryException $exception) {
            if (LandingPage::where('slug', $data['slug'])->whereKeyNot($landingPage->id)->exists()) {
                throw ValidationException::withMessages(['slug' => ['Another landing page uses this address, try another.']]);
            }
            throw $exception;
        }

        return response()->json($this->shape($landingPage->fresh()));
    }

    public function destroy(Request $request, LandingPage $landingPage): JsonResponse
    {
        $this->authorizeEditor($request);
        $landingPage->delete();

        return response()->json(['message' => 'Landing page deleted.']);
    }

    private function authorizeEditor(Request $request): void
    {
        abort_unless($request->user() instanceof Admin && in_array($request->user()->role, ['admin', 'super_admin'], true), 403);
    }

    private function validatePage(Request $request, ?LandingPage $page = null): array
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:60', 'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/', Rule::notIn(self::RESERVED), Rule::unique('landing_pages', 'slug')->ignore($page?->id)],
            'enabled' => ['required', 'boolean'],
            'products' => ['required', 'array', 'min:1'],
            'products.*.id' => ['required', 'integer', 'distinct'],
            'products.*.label' => ['nullable', 'string', 'max:24'],
            'choiceTitle' => ['nullable', 'string', 'max:20'],
            'theme' => ['required', Rule::in(['slate', 'gray', 'zinc', 'neutral', 'stone', 'red', 'orange', 'amber', 'yellow', 'lime', 'green', 'emerald', 'teal', 'cyan', 'sky', 'blue', 'indigo', 'violet', 'purple', 'fuchsia', 'pink', 'rose'])],
            'eyebrow' => ['nullable', 'string', 'max:40'], 'headline' => ['nullable', 'string', 'max:90'], 'subtitle' => ['nullable', 'string', 'max:220'],
            'eyebrowIcon' => ['nullable', 'string', 'max:60'],
            'heroImage' => ['nullable', 'string', 'max:2048', 'regex:~^(https://|/(?!/))~i'], 'cta' => ['nullable', 'string', 'max:24'],
            'benefits' => ['present', 'array', 'max:8'], 'benefits.*.icon' => ['nullable', 'string', 'max:60'], 'benefits.*.title' => ['nullable', 'string', 'max:40'], 'benefits.*.text' => ['nullable', 'string', 'max:140'],
            'video' => ['nullable', 'string', 'max:2048', 'regex:~^(https://|/(?!/))~i'], 'videoShape' => ['required', 'in:wide,tall'],
            'photos' => ['present', 'array'], 'photos.*' => ['required', 'string', 'max:2048', 'regex:~^(https://|/(?!/))~i'],
            'story' => ['nullable', 'string', 'max:100000'],
            'storyLayout' => ['sometimes', 'nullable', 'string', 'max:40'],
            'storyMedia' => ['nullable', 'array', 'max:5'],
            'storyMedia.*.kind' => ['required', 'in:image,video'],
            'storyMedia.*.url' => ['required', 'string', 'max:2048', 'regex:~^(https://|/(?!/))~i'],
            'reviewIds' => ['present', 'array', 'max:12'], 'reviewIds.*' => ['integer', 'distinct'],
            'quotes' => ['present', 'array', 'max:8'], 'quotes.*.id' => ['required', 'string', 'max:100'], 'quotes.*.author' => ['required', 'string', 'max:50'], 'quotes.*.body' => ['required', 'string', 'max:400'], 'quotes.*.rating' => ['required', 'integer', 'between:1,5'], 'quotes.*.source' => ['required', Rule::in(['Facebook', 'Messenger', 'WhatsApp', 'Instagram', 'Phone call', 'Shop visit'])],
            'faqs' => ['present', 'array', 'max:10'], 'faqs.*.question' => ['required', 'string', 'max:120'], 'faqs.*.answer' => ['required', 'string', 'max:500'],
            'showRelated' => ['sometimes', 'boolean'],
            'hideStats' => ['sometimes', 'boolean'],
            'relatedAt' => ['nullable', 'integer', 'min:0', 'max:20'],
            'relatedTitle' => ['nullable', 'string', 'max:60'],
            'relatedHideOnDesktop' => ['sometimes', 'boolean'],
            'relatedHideOnMobile' => ['sometimes', 'boolean'],
            'sections' => ['present', 'array', 'max:20'], 'sections.*.id' => ['sometimes', 'nullable', 'string', 'max:40'], 'sections.*.type' => ['required', Rule::in(['benefits', 'video', 'photos', 'story', 'reviews', 'faq', 'order', 'text', 'features', 'gallery'])], 'sections.*.enabled' => ['required', 'boolean'], 'sections.*.title' => ['nullable', 'string', 'max:60'],
            'sections.*.hideOnDesktop' => ['sometimes', 'boolean'],
            'sections.*.hideOnMobile' => ['sometimes', 'boolean'],
            'sections.*.content' => ['sometimes', 'array'],
            'sections.*.content.benefits' => ['sometimes', 'array'], 'sections.*.content.benefits.*.icon' => ['nullable', 'string', 'max:60'], 'sections.*.content.benefits.*.title' => ['nullable', 'string', 'max:40'], 'sections.*.content.benefits.*.text' => ['nullable', 'string', 'max:140'],
            'sections.*.content.featureColumns' => ['sometimes', 'integer', 'between:1,3'],
            'sections.*.content.video' => ['nullable', 'string', 'max:2048', 'regex:~^(https://|/(?!/))~i'], 'sections.*.content.videoShape' => ['sometimes', 'in:wide,tall'],
            'sections.*.content.photos' => ['sometimes', 'array'], 'sections.*.content.photos.*' => ['required', 'string', 'max:2048', 'regex:~^(https://|/(?!/))~i'],
            'sections.*.content.story' => ['nullable', 'string', 'max:100000'],
            'sections.*.content.storyLayout' => ['sometimes', 'nullable', 'string', 'max:40'],
            'sections.*.content.storyMedia' => ['nullable', 'array'],
            'sections.*.content.storyMedia.*.kind' => ['required', 'in:image,video'],
            'sections.*.content.storyMedia.*.url' => ['required', 'string', 'max:2048', 'regex:~^(https://|/(?!/))~i'],
            'sections.*.content.reviewIds' => ['sometimes', 'array', 'max:12'], 'sections.*.content.reviewIds.*' => ['integer'],
            'sections.*.content.quotes' => ['sometimes', 'array', 'max:8'], 'sections.*.content.quotes.*.id' => ['required', 'string', 'max:100'], 'sections.*.content.quotes.*.author' => ['required', 'string', 'max:50'], 'sections.*.content.quotes.*.body' => ['required', 'string', 'max:400'], 'sections.*.content.quotes.*.rating' => ['required', 'integer', 'between:1,5'], 'sections.*.content.quotes.*.source' => ['required', Rule::in(['Facebook', 'Messenger', 'WhatsApp', 'Instagram', 'Phone call', 'Shop visit'])],
            'sections.*.content.faqs' => ['sometimes', 'array', 'max:10'], 'sections.*.content.faqs.*.question' => ['required', 'string', 'max:120'], 'sections.*.content.faqs.*.answer' => ['required', 'string', 'max:500'],
        ]);
        $sections = collect($data['sections']);
        if (! empty($data['relatedHideOnDesktop']) && ! empty($data['relatedHideOnMobile'])) {
            throw ValidationException::withMessages(['relatedHideOnDesktop' => ['The related products row cannot be hidden on both desktop and mobile.']]);
        }
        foreach ($data['sections'] as $index => $section) {
            if (in_array($section['type'], ['text', 'features', 'gallery'], true) && ! array_key_exists('content', $section)) {
                throw ValidationException::withMessages(["sections.{$index}.content" => ['This block requires its own content.']]);
            }
            if ($section['type'] !== 'features' && count($section['content']['benefits'] ?? []) > 8) {
                throw ValidationException::withMessages(["sections.{$index}.content.benefits" => ['This block may have at most 8 benefits.']]);
            }
            if ($section['type'] !== 'gallery' && count($section['content']['storyMedia'] ?? []) > 5) {
                throw ValidationException::withMessages(["sections.{$index}.content.storyMedia" => ['This block may have at most 5 media items.']]);
            }
            if ($section['type'] === 'features') $data['sections'][$index]['content']['featureColumns'] = (int) ($section['content']['featureColumns'] ?? 1);
            if (! empty($section['hideOnDesktop']) && ! empty($section['hideOnMobile'])) {
                throw ValidationException::withMessages(["sections.{$index}.hideOnDesktop" => ['A section cannot be hidden on both desktop and mobile.']]);
            }
            foreach (['hideOnDesktop', 'hideOnMobile'] as $key) {
                if (array_key_exists($key, $section)) {
                    $data['sections'][$index][$key] = (bool) $section[$key];
                }
            }
        }
        foreach (['relatedHideOnDesktop', 'relatedHideOnMobile'] as $key) {
            if (array_key_exists($key, $data)) {
                $data[$key] = (bool) $data[$key];
            }
        }
        if ($sections->reject(fn ($section) => array_key_exists('content', $section))->duplicates('type')->isNotEmpty() || $sections->where('type', 'order')->count() > 1) {
            throw ValidationException::withMessages(['sections' => ['A repeated block needs its own content, and only one order block is allowed.']]);
        }
        $ids = collect($data['products'])->pluck('id')->map(fn ($id) => (int) $id)->all();
        $existing = Product::whereIn('id', $ids)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $data['products'] = array_values(array_filter($data['products'], fn ($item) => in_array((int) $item['id'], $existing, true)));
        if (! $data['products']) {
            throw ValidationException::withMessages(['products' => ['Choose at least one existing product.']]);
        }
        if (count($data['products']) > 1) {
            $labels = array_map(fn ($item) => mb_strtolower(trim($item['label'] ?? '')), $data['products']);
            if (in_array('', $labels, true) || count(array_unique($labels)) !== count($labels)) {
                throw ValidationException::withMessages(['products' => ['Give each product a different label.']]);
            }
        }
        $reviewIds = $sections->pluck('content.reviewIds')->push($data['reviewIds'])->flatten()->filter(fn ($id) => $id !== null)->map(fn ($id) => (int) $id)->unique()->values()->all();
        if ($reviewIds && Review::whereIn('id', $reviewIds)->whereIn('product_id', $existing)->count() !== count($reviewIds)) {
            throw ValidationException::withMessages(['reviewIds' => ['Choose reviews belonging to the selected products.']]);
        }
        $data['story'] = app(ProductHtmlSanitizer::class)->clean($data['story'] ?? '') ?? '';
        foreach (['choiceTitle', 'eyebrow', 'eyebrowIcon', 'headline', 'subtitle', 'heroImage', 'cta', 'video'] as $key) {
            $data[$key] = $data[$key] ?? '';
        }
        foreach ($data['sections'] as $index => $section) {
            if (in_array($section['type'] ?? null, ['story', 'gallery'], true) && isset($section['content']) && ! array_key_exists('storyLayout', $section['content'])) {
                $oldSections = collect($page?->payload['sections'] ?? [])->filter(fn ($old) => ($old['type'] ?? null) === $section['type'] && isset($old['content']));
                if (! empty($section['id'])) {
                    $oldSections = $oldSections->filter(fn ($old) => ($old['id'] ?? null) === $section['id']);
                } else {
                    $oldSections = $oldSections->filter(fn ($old) => empty($old['id']));
                    $newWithoutIds = collect($data['sections'])->filter(fn ($item) => ($item['type'] ?? null) === $section['type'] && isset($item['content']) && empty($item['id']));
                    if ($newWithoutIds->count() !== 1 && $oldSections->contains(fn ($old) => array_key_exists('storyLayout', $old['content']))) {
                        throw ValidationException::withMessages(['sections' => ['Include a block ID or its description layout when saving multiple description blocks.']]);
                    }
                }
                if ($oldSections->count() === 1 && array_key_exists('storyLayout', $oldSections->first()['content'])) {
                    $data['sections'][$index]['content']['storyLayout'] = $oldSections->first()['content']['storyLayout'];
                }
            }
            if (isset($section['content']['story'])) {
                $data['sections'][$index]['content']['story'] = app(ProductHtmlSanitizer::class)->clean($section['content']['story']) ?? '';
            }
            if (isset($section['content']['reviewIds'])) {
                $ids = $section['content']['reviewIds'];
                if (count($ids) !== count(array_unique($ids))) {
                    throw ValidationException::withMessages(["sections.{$index}.content.reviewIds" => ['Each review must be unique within a block.']]);
                }
                $data['sections'][$index]['content']['reviewIds'] = array_map('strval', $ids);
            }
        }
        $data = $this->normalizeText($data);
        if (! array_key_exists('storyLayout', $data)) $data['storyLayout'] = $page?->payload['storyLayout'] ?? '';
        $data['hideStats'] = array_key_exists('hideStats', $data)
            ? (bool) $data['hideStats']
            : (bool) ($page?->payload['hideStats'] ?? false);
        if (array_key_exists('showRelated', $data)) {
            $data['showRelated'] = (bool) $data['showRelated'];
        }
        if (array_key_exists('relatedAt', $data) && $data['relatedAt'] !== null) {
            $data['relatedAt'] = (int) $data['relatedAt'];
        }
        $data['reviewIds'] = array_map('strval', $data['reviewIds']);

        return $data;
    }

    private function shape(LandingPage $page, ?array $thumbnails = null): array
    {
        $data = $this->normalizeText($page->payload);
        $data['storyLayout'] = $data['storyLayout'] ?? '';
        $data['hideStats'] = (bool) ($data['hideStats'] ?? false);
        $products = Product::whereIn('id', collect($data['products'] ?? [])->pluck('id'))->get(['id', 'slug'])->keyBy('id');
        $data['products'] = collect($data['products'] ?? [])->filter(fn ($item) => $products->has($item['id']))->map(fn ($item) => ['id' => (string) $item['id'], 'slug' => $products[$item['id']]->slug, 'label' => $item['label'] ?? ''])->values()->all();

        $urls = $this->videoUrls($data);
        $thumbnails ??= app(ProductVideoThumbnailService::class)->forUrls($urls);
        $videoThumbs = array_intersect_key($thumbnails, array_fill_keys($urls, true));

        return [...$data, 'id' => (string) $page->id, 'slug' => $page->slug, 'enabled' => $page->enabled, 'updatedAt' => $page->updated_at?->toISOString(), 'videoThumbs' => (object) $videoThumbs];
    }

    private function videoUrls(array $data): array
    {
        $contents = collect([$data])->merge(collect($data['sections'] ?? [])->pluck('content')->filter(fn ($content) => is_array($content)));

        return $contents->flatMap(function ($content) {
            $gridVideos = collect($content['storyMedia'] ?? [])
                ->filter(fn ($item) => is_array($item) && ($item['kind'] ?? null) === 'video')
                ->pluck('url');

            return $gridVideos->prepend($content['video'] ?? null);
        })->filter(fn ($url) => is_string($url) && $url !== '')->unique()->values()->all();
    }

    private function normalizeText(array $data): array
    {
        foreach (['choiceTitle', 'eyebrow', 'eyebrowIcon', 'headline', 'subtitle', 'heroImage', 'cta', 'video', 'story'] as $key) {
            $data[$key] = $data[$key] ?? '';
        }
        foreach (['benefits' => ['icon', 'title', 'text'], 'sections' => ['title']] as $key => $fields) {
            foreach ($data[$key] ?? [] as $index => $item) {
                foreach ($fields as $field) {
                    $data[$key][$index][$field] = $item[$field] ?? '';
                }
            }
        }
        foreach ($data['sections'] ?? [] as $index => $section) {
            if (! isset($section['content'])) {
                continue;
            }
            if (($section['type'] ?? null) === 'features') $data['sections'][$index]['content']['featureColumns'] = (int) ($section['content']['featureColumns'] ?? 1);
            foreach (['video', 'story'] as $field) {
                if (array_key_exists($field, $section['content'])) {
                    $data['sections'][$index]['content'][$field] = $section['content'][$field] ?? '';
                }
            }
            foreach ($section['content']['benefits'] ?? [] as $at => $item) {
                foreach (['icon', 'title', 'text'] as $field) {
                    $data['sections'][$index]['content']['benefits'][$at][$field] = $item[$field] ?? '';
                }
            }
        }

        return $data;
    }
}
