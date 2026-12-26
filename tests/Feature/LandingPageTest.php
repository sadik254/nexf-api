<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\LandingPage;
use App\Models\MediaAsset;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\MediaReferenceCleanupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LandingPageTest extends TestCase
{
    use RefreshDatabase;

    public function test_text_features_and_gallery_blocks_allow_extended_content_with_type_specific_limits(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'blocks@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Clothes', 'slug' => 'blocks-clothes']);
        $products = [];
        for ($i = 0; $i < 13; $i++) {
            $product = Product::create(['category_id' => $category->id, 'name' => "Product {$i}", 'slug' => "blocks-product-{$i}", 'product_type' => 'simple', 'status' => 'active']);
            $products[] = ['id' => $product->id, 'label' => "Option {$i}"];
        }
        $benefits = array_fill(0, 9, ['icon' => 'Check', 'title' => '', 'text' => 'Cotton']);
        $media = array_fill(0, 6, ['kind' => 'image', 'url' => 'https://example.test/photo.jpg']);
        $payload = ['slug' => 'new-blocks', 'enabled' => true, 'products' => $products, 'theme' => 'blue', 'videoShape' => 'wide', 'benefits' => [], 'photos' => array_fill(0, 13, 'https://example.test/photo.jpg'), 'reviewIds' => [], 'quotes' => [], 'faqs' => [], 'sections' => [
            ['id' => 'text', 'type' => 'text', 'enabled' => true, 'content' => ['story' => '<p>Details</p><script>alert(1)</script>']],
            ['id' => 'features', 'type' => 'features', 'enabled' => true, 'content' => ['benefits' => $benefits]],
            ['id' => 'gallery', 'type' => 'gallery', 'enabled' => true, 'content' => ['storyMedia' => $media, 'storyLayout' => '3-wide-tall', 'photos' => array_fill(0, 13, 'https://example.test/photo.jpg')]],
            ['id' => 'features-2', 'type' => 'features', 'enabled' => true, 'content' => ['featureColumns' => '3', 'benefits' => []]],
        ]];
        $response = $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertCreated()->assertJsonCount(13, 'products')->assertJsonCount(13, 'photos')->assertJsonPath('sections.1.content.featureColumns', 1)->assertJsonPath('sections.3.content.featureColumns', 3)->assertJsonPath('sections.2.content.storyLayout', '3-wide-tall');
        $this->assertStringNotContainsString('<script', $response->json('sections.0.content.story'));
        $this->getJson('/api/landing-pages/new-blocks')->assertOk()->assertJsonCount(9, 'sections.1.content.benefits')->assertJsonCount(6, 'sections.2.content.storyMedia');
        $invalid = $payload; $invalid['sections'][1]['type'] = 'benefits';
        $this->withToken($token)->postJson('/api/admin/landing-pages', [...$invalid, 'slug' => 'old-benefits-limit'])->assertUnprocessable()->assertJsonValidationErrors('sections.1.content.benefits');
        $invalid = $payload; $invalid['sections'][2]['type'] = 'story';
        $this->withToken($token)->postJson('/api/admin/landing-pages', [...$invalid, 'slug' => 'old-media-limit'])->assertUnprocessable()->assertJsonValidationErrors('sections.2.content.storyMedia');
        $invalid = $payload; unset($invalid['sections'][0]['content']);
        $this->withToken($token)->postJson('/api/admin/landing-pages', [...$invalid, 'slug' => 'missing-block-content'])->assertUnprocessable()->assertJsonValidationErrors('sections.0.content');
        $invalid = $payload; $invalid['sections'][1]['content']['featureColumns'] = 4;
        $this->withToken($token)->postJson('/api/admin/landing-pages', [...$invalid, 'slug' => 'invalid-columns'])->assertUnprocessable()->assertJsonValidationErrors('sections.1.content.featureColumns');
    }

    public function test_story_layout_is_saved_preserved_by_block_id_and_logged(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'story-layout@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Clothes', 'slug' => 'story-layout-clothes']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Polo', 'slug' => 'story-layout-polo', 'product_type' => 'simple', 'status' => 'active']);
        $payload = ['slug' => 'story-layout-page', 'enabled' => true, 'products' => [['id' => $product->id]], 'theme' => 'blue', 'videoShape' => 'wide', 'benefits' => [], 'photos' => [], 'reviewIds' => [], 'quotes' => [], 'faqs' => [], 'sections' => []];
        $id = $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertCreated()->assertJsonPath('storyLayout', '')->json('id');
        $payload['storyLayout'] = '3-wide-tall';
        $payload['sections'] = [['id' => 'one', 'type' => 'story', 'enabled' => true, 'content' => ['story' => 'One', 'storyLayout' => 'one']], ['id' => 'two', 'type' => 'story', 'enabled' => true, 'content' => ['story' => 'Two', 'storyLayout' => 'two']]];
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $payload)->assertOk()->assertJsonPath('storyLayout', '3-wide-tall');
        $changes = AuditLog::where('subject_type', 'landing_page')->where('subject_id', $id)->latest('id')->firstOrFail()->changes;
        $this->assertContains(['label' => 'Description layout', 'from' => '', 'to' => '3-wide-tall'], $changes);
        unset($payload['storyLayout'], $payload['sections'][0]['content']['storyLayout'], $payload['sections'][1]['content']['storyLayout']);
        $payload['sections'] = array_reverse($payload['sections']);
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $payload)->assertOk()->assertJsonPath('storyLayout', '3-wide-tall')->assertJsonPath('sections.0.content.storyLayout', 'two')->assertJsonPath('sections.1.content.storyLayout', 'one');
        $this->getJson('/api/landing-pages/story-layout-page')->assertOk()->assertJsonPath('sections.0.content.storyLayout', 'two');
        $this->withToken($token)->getJson('/api/admin/landing-pages')->assertOk()->assertJsonPath('0.storyLayout', '3-wide-tall');
        $payload['storyLayout'] = str_repeat('a', 41);
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $payload)->assertUnprocessable()->assertJsonValidationErrors('storyLayout');
    }

    public function test_hide_stats_defaults_to_false_and_survives_updates_that_omit_it(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'hide-stats@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Clothes', 'slug' => 'hide-stats-clothes']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Polo', 'slug' => 'hide-stats-polo', 'product_type' => 'simple', 'status' => 'active']);
        $payload = ['slug' => 'hide-stats-page', 'enabled' => true, 'products' => [['id' => $product->id]], 'theme' => 'blue', 'videoShape' => 'wide', 'benefits' => [], 'photos' => [], 'reviewIds' => [], 'quotes' => [], 'faqs' => [], 'sections' => []];
        $id = $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertCreated()->assertJsonPath('hideStats', false)->json('id');
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'hideStats' => '1'])->assertOk()->assertJsonPath('hideStats', true);
        $changes = AuditLog::where('subject_type', 'landing_page')->where('subject_id', $id)->latest('id')->firstOrFail()->changes;
        $this->assertContains(['label' => 'Hide stats', 'from' => 'No', 'to' => 'Yes'], $changes);
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $payload)->assertOk()->assertJsonPath('hideStats', true);
        $this->getJson('/api/landing-pages/hide-stats-page')->assertOk()->assertJsonPath('hideStats', true);
        $this->withToken($token)->getJson('/api/admin/landing-pages')->assertOk()->assertJsonPath('0.hideStats', true);
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'hideStats' => false])->assertOk()->assertJsonPath('hideStats', false);
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'hideStats' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('hideStats');
    }

    public function test_activity_names_changed_page_fields_and_summarizes_lists(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'landing-audit@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Clothes', 'slug' => 'landing-audit-clothes']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Polo', 'slug' => 'landing-audit-polo', 'product_type' => 'simple', 'status' => 'active']);
        $payload = ['slug' => 'landing-audit', 'enabled' => true, 'headline' => 'Original', 'products' => [['id' => $product->id]], 'theme' => 'blue', 'videoShape' => 'wide', 'benefits' => [], 'photos' => ['https://example.test/a.jpg'], 'reviewIds' => [], 'quotes' => [], 'faqs' => [['question' => 'One?', 'answer' => 'Yes']], 'sections' => []];
        $id = $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertCreated()->json('id');
        $updated = [...$payload, 'theme' => 'red', 'headline' => 'Updated', 'story' => str_repeat('a', 220), 'photos' => ['https://example.test/b.jpg'], 'faqs' => [['question' => 'One?', 'answer' => 'Yes'], ['question' => 'Two?', 'answer' => 'No']]];
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $updated)->assertOk();
        $changes = collect(AuditLog::where('subject_type', 'landing_page')->where('subject_id', $id)->latest('id')->firstOrFail()->changes);
        $this->assertContains(['label' => 'Theme', 'from' => 'blue', 'to' => 'red'], $changes->all());
        $this->assertContains(['label' => 'Photos', 'from' => '1 item', 'to' => 'Changed'], $changes->all());
        $this->assertContains(['label' => 'Questions', 'from' => '1 item', 'to' => '2 items'], $changes->all());
        $this->assertSame(200, mb_strlen($changes->firstWhere('label', 'Story')['to']));
        $this->assertSame(1, $changes->where('label', 'Headline')->count());
        $this->assertFalse($changes->contains(fn ($row) => in_array($row['label'], ['Payload', 'Order'], true)));
    }

    public function test_eyebrow_icon_is_saved_and_defaults_to_empty(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'landing-icon@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Clothes', 'slug' => 'landing-icon-clothes']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Polo', 'slug' => 'landing-icon-polo', 'product_type' => 'simple', 'status' => 'active']);
        $payload = [
            'slug' => 'landing-icon', 'enabled' => true, 'products' => [['id' => $product->id]], 'theme' => 'blue',
            'videoShape' => 'wide', 'benefits' => [], 'photos' => [], 'reviewIds' => [], 'quotes' => [], 'faqs' => [], 'sections' => [],
        ];
        $id = $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertCreated()->assertJsonPath('eyebrowIcon', '')->json('id');
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'eyebrowIcon' => 'Sparkles'])
            ->assertOk()->assertJsonPath('eyebrowIcon', 'Sparkles');
        $this->getJson('/api/landing-pages/landing-icon')->assertOk()->assertJsonPath('eyebrowIcon', 'Sparkles');
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'eyebrowIcon' => str_repeat('x', 61)])
            ->assertUnprocessable()->assertJsonValidationErrors('eyebrowIcon');
    }

    public function test_device_visibility_is_saved_as_booleans_and_conflicting_choices_are_rejected(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'landing-visibility@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Clothes', 'slug' => 'landing-visibility']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Polo', 'slug' => 'landing-visibility-polo', 'product_type' => 'simple', 'status' => 'active']);
        $payload = [
            'slug' => 'landing-visibility', 'enabled' => true, 'products' => [['id' => $product->id]], 'theme' => 'blue',
            'videoShape' => 'wide', 'benefits' => [], 'photos' => [], 'reviewIds' => [], 'quotes' => [], 'faqs' => [],
            'relatedHideOnDesktop' => '1', 'relatedHideOnMobile' => '0',
            'sections' => [['type' => 'story', 'enabled' => true, 'hideOnMobile' => '1']],
        ];
        $id = $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertCreated()
            ->assertJsonPath('relatedHideOnDesktop', true)->assertJsonPath('relatedHideOnMobile', false)
            ->assertJsonPath('sections.0.hideOnMobile', true)->json('id');
        $this->getJson('/api/landing-pages/landing-visibility')->assertOk()
            ->assertJsonPath('sections.0.hideOnMobile', true)->assertJsonPath('relatedHideOnDesktop', true);
        $invalid = $payload;
        $invalid['sections'][0]['hideOnDesktop'] = true;
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $invalid)->assertUnprocessable()->assertJsonValidationErrors('sections.0.hideOnDesktop');
        $invalid = $payload;
        $invalid['relatedHideOnMobile'] = true;
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $invalid)->assertUnprocessable()->assertJsonValidationErrors('relatedHideOnDesktop');
        unset($payload['relatedHideOnDesktop'], $payload['relatedHideOnMobile'], $payload['sections'][0]['hideOnMobile']);
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $payload)->assertOk()
            ->assertJsonMissingPath('relatedHideOnDesktop')->assertJsonMissingPath('sections.0.hideOnMobile');
    }

    public function test_video_thumbnail_frames_are_computed_for_all_landing_page_video_locations(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'landing-frames@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Clothes', 'slug' => 'landing-frames']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Polo', 'slug' => 'landing-frames-polo', 'product_type' => 'simple', 'status' => 'active']);
        $urls = ['https://cdn.example.test/a.mp4', 'https://cdn.example.test/b.mp4', 'https://cdn.example.test/c.mp4', 'https://cdn.example.test/d.mp4'];
        foreach ($urls as $index => $url) {
            MediaAsset::create(['owner_type' => 'admin', 'owner_id' => $admin->id, 'source' => 'upload', 'url' => $url, 'file_name' => "frame-{$index}.mp4", 'mime_type' => 'video/mp4', 'thumbnail_time_seconds' => $index + 0.5]);
        }
        $payload = [
            'slug' => 'landing-frames', 'enabled' => true, 'products' => [['id' => $product->id]],
            'theme' => 'blue', 'headline' => 'Polo', 'videoShape' => 'wide', 'video' => $urls[0],
            'storyMedia' => [['kind' => 'video', 'url' => $urls[1]]], 'benefits' => [], 'photos' => [],
            'reviewIds' => [], 'quotes' => [], 'faqs' => [],
            'sections' => [['type' => 'video', 'enabled' => true], ['type' => 'video', 'enabled' => true, 'content' => ['video' => $urls[2], 'storyMedia' => [['kind' => 'video', 'url' => $urls[3]]]]]],
        ];
        $expected = [$urls[0] => 0.5, $urls[1] => 1.5, $urls[2] => 2.5, $urls[3] => 3.5];
        $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertCreated()->assertJsonPath('videoThumbs', $expected);
        $this->getJson('/api/landing-pages/landing-frames')->assertOk()->assertJsonPath('videoThumbs', $expected);
        $this->withToken($token)->getJson('/api/admin/landing-pages')->assertOk()->assertJsonPath('0.videoThumbs', $expected);
        MediaAsset::where('url', $urls[0])->update(['thumbnail_time_seconds' => 9.5]);
        $expected[$urls[0]] = 9.5;
        $this->getJson('/api/landing-pages/landing-frames')->assertOk()->assertJsonPath('videoThumbs', $expected);
        MediaAsset::query()->update(['thumbnail_time_seconds' => null]);
        $response = $this->getJson('/api/landing-pages/landing-frames')->assertOk();
        $this->assertSame('{}', json_encode(json_decode($response->getContent())->videoThumbs));
    }

    public function test_related_products_settings_preserve_zero_null_and_legacy_defaults(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'related@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Clothes', 'slug' => 'related-clothes']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Polo', 'slug' => 'related-polo', 'product_type' => 'simple', 'status' => 'active']);
        $payload = [
            'slug' => 'related-campaign', 'enabled' => true, 'products' => [['id' => $product->id]],
            'theme' => 'blue', 'headline' => 'Polo', 'videoShape' => 'wide', 'benefits' => [], 'photos' => [],
            'reviewIds' => [], 'quotes' => [], 'faqs' => [], 'sections' => [],
        ];
        $id = $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertCreated()
            ->assertJsonMissingPath('showRelated')->json('id');
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'showRelated' => '1', 'relatedAt' => '0', 'relatedTitle' => 'More choices'])
            ->assertOk()->assertJsonPath('showRelated', true)->assertJsonPath('relatedAt', 0)->assertJsonPath('relatedTitle', 'More choices');
        $this->getJson('/api/landing-pages/related-campaign')->assertOk()->assertJsonPath('showRelated', true)->assertJsonPath('relatedAt', 0);
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'showRelated' => false, 'relatedAt' => null, 'relatedTitle' => ''])
            ->assertOk()->assertJsonPath('showRelated', false)->assertJsonPath('relatedAt', null);
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'relatedAt' => 21])
            ->assertUnprocessable()->assertJsonValidationErrors('relatedAt');
    }

    public function test_story_media_preserves_order_null_empty_and_validates_nested_blocks(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'story-media@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Clothes', 'slug' => 'story-media-clothes']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Polo', 'slug' => 'story-media-polo', 'product_type' => 'simple', 'status' => 'active']);
        $media = [['kind' => 'video', 'url' => 'https://cdn.example.test/video.mp4'], ['kind' => 'image', 'url' => '/assets/photo.jpg']];
        $payload = [
            'slug' => 'story-media', 'enabled' => true, 'products' => [['id' => $product->id]],
            'theme' => 'blue', 'headline' => 'Polo', 'videoShape' => 'wide', 'benefits' => [], 'photos' => [],
            'reviewIds' => [], 'quotes' => [], 'faqs' => [], 'storyMedia' => $media,
            'sections' => [['type' => 'story', 'enabled' => true, 'title' => ''], ['type' => 'story', 'enabled' => true, 'title' => '', 'content' => ['story' => 'Details', 'storyMedia' => []]]],
        ];
        $id = $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertCreated()
            ->assertJsonPath('storyMedia', $media)->assertJsonPath('sections.1.content.storyMedia', [])->json('id');
        $this->getJson('/api/landing-pages/story-media')->assertOk()->assertJsonPath('storyMedia', $media)->assertJsonPath('sections.1.content.storyMedia', []);
        $payload['storyMedia'] = null;
        $payload['sections'][1]['content']['storyMedia'] = $media;
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $payload)->assertOk()
            ->assertJsonPath('storyMedia', null)->assertJsonPath('sections.1.content.storyMedia', $media);
        unset($payload['storyMedia'], $payload['sections'][1]['content']['storyMedia']);
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $payload)->assertOk()
            ->assertJsonMissingPath('storyMedia')->assertJsonMissingPath('sections.1.content.storyMedia');
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'storyMedia' => array_fill(0, 6, $media[0])])
            ->assertUnprocessable()->assertJsonValidationErrors('storyMedia');
        $payload['sections'][1]['content']['storyMedia'] = [['kind' => 'image', 'url' => 'javascript:alert(1)']];
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('sections.1.content.storyMedia.0.url');
        $payload['sections'][1]['content']['storyMedia'] = [['kind' => 'audio', 'url' => 'https://cdn.example.test/a.mp3']];
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", $payload)
            ->assertUnprocessable()->assertJsonValidationErrors('sections.1.content.storyMedia.0.kind');
    }

    public function test_repeated_blocks_keep_their_content_and_enforce_safety_rules(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'blocks@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Clothes', 'slug' => 'blocks-clothes']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Polo', 'slug' => 'blocks-polo', 'product_type' => 'simple', 'status' => 'active']);
        $section = fn (string $id, string $type, ?array $content = null) => ['id' => $id, 'type' => $type, 'enabled' => true, 'title' => ''] + ($content === null ? [] : ['content' => $content]);
        $payload = [
            'slug' => 'campaign-blocks', 'enabled' => true, 'products' => [['id' => $product->id, 'label' => '']],
            'theme' => 'blue', 'headline' => 'Polo', 'videoShape' => 'wide', 'video' => 'https://cdn.example.test/one.mp4',
            'benefits' => [], 'photos' => [], 'reviewIds' => [], 'quotes' => [], 'faqs' => [],
            'sections' => [
                $section('video', 'video'),
                $section('video-2', 'video', ['video' => 'https://cdn.example.test/two.mp4', 'videoShape' => 'tall']),
                $section('story-2', 'story', ['story' => '<p>Fine</p><script>alert(1)</script>']),
                $section('benefits-2', 'benefits', ['benefits' => [['icon' => 'Truck', 'title' => 'Fast', 'text' => '']]]),
                $section('order', 'order'),
            ],
        ];
        $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertCreated()
            ->assertJsonPath('sections.1.id', 'video-2')->assertJsonPath('sections.1.content.videoShape', 'tall')
            ->assertJsonPath('sections.2.content.story', '<p>Fine</p>')->assertJsonPath('sections.3.content.benefits.0.text', '')
            ->assertJsonMissingPath('sections.0.content');
        $this->getJson('/api/landing-pages/campaign-blocks')->assertOk()->assertJsonPath('sections.1.content.video', 'https://cdn.example.test/two.mp4');

        $refused = fn (array $sections) => $this->withToken($token)->postJson('/api/admin/landing-pages', [...$payload, 'slug' => 'campaign-refused', 'sections' => $sections])->assertUnprocessable();
        $refused([$section('video', 'video'), $section('video-2', 'video')])->assertJsonValidationErrors('sections');
        $refused([$section('order', 'order'), $section('order-2', 'order', [])])->assertJsonValidationErrors('sections');
        $refused([$section('reviews-2', 'reviews', ['reviewIds' => [99999999]])])->assertJsonValidationErrors('reviewIds');
        $refused([$section('video-2', 'video', ['video' => 'javascript:alert(1)'])])->assertJsonValidationErrors('sections.0.content.video');
        $refused([$section('reviews-2', 'reviews', ['reviewIds' => [42, 42]])])->assertUnprocessable();
    }

    public function test_admin_can_manage_a_campaign_and_public_reads_current_product_slug(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'landing@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $category = ProductCategory::create(['name' => 'Clothes', 'slug' => 'landing-clothes']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Polo', 'slug' => 'old-polo', 'product_type' => 'simple', 'status' => 'active']);
        $payload = [
            'slug' => 'campaign-polo', 'enabled' => true,
            'products' => [['id' => (string) $product->id, 'slug' => 'ignored', 'label' => '']],
            'choiceTitle' => 'Color', 'theme' => 'blue', 'headline' => 'Polo offer',
            'heroImage' => 'https://cdn.example.test/polo.png', 'video' => '', 'videoShape' => 'wide',
            'benefits' => [['icon' => '', 'title' => '', 'text' => '']], 'photos' => ['https://cdn.example.test/polo.png'],
            'story' => '<p>Fine</p><script>alert(1)</script>', 'reviewIds' => [], 'quotes' => [], 'faqs' => [], 'sections' => [['type' => 'benefits', 'enabled' => false, 'title' => '']],
        ];
        $response = $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertCreated();
        $id = $response->json('id');
        $response->assertJsonPath('products.0.slug', 'old-polo')->assertJsonMissing(['story' => $payload['story']])
            ->assertJsonPath('benefits.0.title', '')->assertJsonPath('benefits.0.text', '')->assertJsonPath('sections.0.title', '');
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'landing_page', 'subject_id' => $id, 'subject_label' => 'Polo offer']);
        $staff = Admin::create(['name' => 'Staff', 'email' => 'landing-staff@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $staffToken = $staff->createToken('test', ['admin:basic'])->plainTextToken;
        $this->withToken($staffToken)->getJson('/api/admin/landing-pages')->assertForbidden();
        $this->withToken($staffToken)->postJson('/api/admin/landing-pages', $payload)->assertForbidden();
        $product->update(['slug' => 'new-polo']);
        $this->getJson('/api/landing-pages/campaign-polo')->assertOk()->assertJsonPath('products.0.slug', 'new-polo');
        $page = LandingPage::findOrFail($id);
        $saved = $page->payload;
        $saved['benefits'][0]['title'] = null;
        $saved['sections'][0]['title'] = null;
        $page->update(['payload' => $saved]);
        $this->getJson('/api/landing-pages/campaign-polo')->assertOk()
            ->assertJsonPath('benefits.0.title', '')->assertJsonPath('sections.0.title', '');
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'headline' => 'Updated offer', 'enabled' => false])->assertOk();
        $this->getJson('/api/landing-pages/campaign-polo')->assertNotFound();
        $this->assertDatabaseHas('audit_logs', ['subject_type' => 'landing_page', 'subject_id' => $id, 'subject_label' => 'Updated offer', 'action' => 'landing_page.updated']);
        $second = Product::create(['category_id' => $category->id, 'name' => 'Navy', 'slug' => 'landing-navy', 'product_type' => 'simple', 'status' => 'active']);
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'products' => [
            ['id' => $product->id, 'label' => 'Blue'], ['id' => $second->id, 'label' => 'blue'],
        ]])->assertUnprocessable()->assertJsonValidationErrors('products');
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}", [...$payload, 'products' => [
            ['id' => $product->id, 'label' => 'Black'], ['id' => 99999999, 'label' => 'Gone'],
        ]])->assertOk()->assertJsonCount(1, 'products');
        $this->withToken($token)->postJson('/api/admin/landing-pages', $payload)->assertUnprocessable()->assertJsonValidationErrors('slug');
        $this->withToken($token)->postJson('/api/admin/landing-pages', [...$payload, 'slug' => 'shop'])->assertUnprocessable()->assertJsonValidationErrors('slug');
        app(MediaReferenceCleanupService::class)->replace('https://cdn.example.test/polo.png', 'https://cdn.example.test/new.png');
        $this->assertSame('https://cdn.example.test/new.png', LandingPage::findOrFail($id)->payload['heroImage']);
        app(MediaReferenceCleanupService::class)->clear('https://cdn.example.test/new.png');
        $this->assertNull(LandingPage::findOrFail($id)->payload['heroImage']);
        $this->assertSame([], LandingPage::findOrFail($id)->payload['photos']);
        $this->withToken($token)->postJson("/api/admin/landing-pages/{$id}/delete")->assertOk();
        $this->assertDatabaseHas('products', ['id' => $product->id]);
        $this->getJson('/api/landing-pages/campaign-polo')->assertNotFound();
    }
}
