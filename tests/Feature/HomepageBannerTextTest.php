<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\HomepageBanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomepageBannerTextTest extends TestCase
{
    use RefreshDatabase;

    public function test_hero_takes_and_clears_a_wide_desktop_image(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'wide-banners@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $banner = HomepageBanner::create(['placement' => 'hero', 'image' => 'https://example.test/hero.jpg', 'href' => '/', 'is_active' => true]);
        $wide = 'https://example.test/wide.jpg';
        $path = "/api/admin/homepage/banners/{$banner->id}";

        $this->withToken($token)->postJson($path, ['wide_image' => $wide])
            ->assertUnprocessable()->assertJsonValidationErrors('wide_image');

        \App\Models\MediaAsset::create(['owner_type' => 'admin', 'owner_id' => $admin->id, 'source' => 'upload', 'url' => $wide, 'file_name' => 'wide.jpg', 'mime_type' => 'image/jpeg']);
        $this->withToken($token)->postJson($path, ['wide_image' => $wide])
            ->assertOk()->assertJsonPath('banner.wide_image', $wide)->assertJsonPath('banner.image', 'https://example.test/hero.jpg');
        $this->getJson('/api/homepage/banners')->assertOk()->assertJsonPath('0.wide_image', $wide);
        $this->assertTrue(app(\App\Services\MediaReferenceCleanupService::class)->isReferenced($wide));

        $this->withToken($token)->postJson($path, ['wide_image' => ''])
            ->assertOk()->assertJsonPath('banner.wide_image', null);
    }

    public function test_hero_takes_and_clears_text_sizes(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'banner-sizes@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $banner = HomepageBanner::create(['placement' => 'hero', 'image' => 'https://example.test/hero.jpg', 'href' => '/', 'is_active' => true]);
        $path = "/api/admin/homepage/banners/{$banner->id}";

        $this->withToken($token)->postJson($path, ['text_alignment' => 'right', 'eyebrow' => 'New', 'text_sizes' => '{"title":120,"cta":100}'])
            ->assertOk()->assertJsonPath('banner.text_sizes', ['title' => 120]);
        $this->getJson('/api/homepage/banners')->assertOk()->assertJsonPath('0.text_sizes', ['title' => 120])->assertJsonPath('0.eyebrow', 'New')->assertJsonPath('0.text_alignment', 'right');
        foreach (['{"title":500}', '{"other":120}', '{"title":"big"}', '5', 'x'] as $bad) {
            $this->withToken($token)->postJson($path, ['text_sizes' => $bad])->assertUnprocessable()->assertJsonValidationErrors('text_sizes');
        }
        $this->withToken($token)->postJson($path, ['line_alignment' => 'center'])->assertOk()->assertJsonPath('banner.line_alignment', 'center')->assertJsonPath('banner.text_alignment', 'right');
        $this->withToken($token)->postJson($path, ['line_alignment' => 'top'])->assertUnprocessable();
        $this->withToken($token)->postJson($path, ['eyebrow_pill' => '1'])->assertOk()->assertJsonPath('banner.eyebrow_pill', true);
        $this->getJson('/api/homepage/banners')->assertOk()->assertJsonPath('0.eyebrow_pill', true);
        // A save that leaves them out keeps them; empty ones clear them.
        $this->withToken($token)->postJson($path, ['title' => 'T'])->assertOk()->assertJsonPath('banner.text_sizes', ['title' => 120]);
        $this->withToken($token)->postJson($path, ['text_sizes' => '{}'])->assertOk()->assertJsonPath('banner.text_sizes', null);
    }

    public function test_hero_takes_and_clears_text_offsets(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'banner-offsets@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $banner = HomepageBanner::create(['placement' => 'hero', 'image' => 'https://example.test/hero.jpg', 'href' => '/', 'is_active' => true]);
        $path = "/api/admin/homepage/banners/{$banner->id}";

        $this->withToken($token)->postJson($path, ['text_offsets' => '{"desktop":45,"phone":0}'])
            ->assertOk()->assertJsonPath('banner.text_offsets', ['desktop' => 45, 'phone' => 0]);
        $this->getJson('/api/homepage/banners')->assertOk()->assertJsonPath('0.text_offsets', ['desktop' => 45, 'phone' => 0]);
        foreach (['{"desktop":61}', '{"phone":41}', '{"desktop":-1}', '{"other":10}', '{"phone":"5"}', '5', 'x"'] as $bad) {
            $this->withToken($token)->postJson($path, ['text_offsets' => $bad])->assertUnprocessable()->assertJsonValidationErrors('text_offsets');
        }
        $this->withToken($token)->postJson($path, ['title' => 'T'])->assertOk()->assertJsonPath('banner.text_offsets', ['desktop' => 45, 'phone' => 0]);
        $this->withToken($token)->postJson($path, ['text_offsets' => '{}'])->assertOk()->assertJsonPath('banner.text_offsets', null);
    }

    public function test_hero_takes_and_clears_text_styles(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'banner-styles@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $banner = HomepageBanner::create(['placement' => 'hero', 'image' => 'https://example.test/hero.jpg', 'href' => '/', 'is_active' => true]);
        $path = "/api/admin/homepage/banners/{$banner->id}";
        $saved = ['title' => ['italic' => false], 'emphasis' => ['bold' => false, 'italic' => true]];

        // The usual look isn't stored.
        $this->withToken($token)->postJson($path, ['text_styles' => json_encode(['title' => ['bold' => true, 'italic' => false], 'emphasis' => $saved['emphasis']])])
            ->assertOk()->assertJsonPath('banner.text_styles', $saved);
        $this->getJson('/api/homepage/banners')->assertOk()->assertJsonPath('0.text_styles', $saved);
        foreach (['{"subtitle":{"bold":true}}', '{"title":{"underline":true}}', '{"title":{"bold":1}}', '{"title":true}', '5', 'x"'] as $bad) {
            $this->withToken($token)->postJson($path, ['text_styles' => $bad])->assertUnprocessable()->assertJsonValidationErrors('text_styles');
        }
        $this->withToken($token)->postJson($path, ['title' => 'T'])->assertOk()->assertJsonPath('banner.text_styles', $saved);
        $this->withToken($token)->postJson($path, ['text_styles' => '{"title":{"bold":true,"italic":true}}'])->assertOk()->assertJsonPath('banner.text_styles', null);
    }

    public function test_hero_takes_custom_text_of_known_styles_only(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'banner-custom@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $banner = HomepageBanner::create(['placement' => 'hero', 'image' => 'https://example.test/hero.jpg', 'href' => '/', 'is_active' => true]);
        $path = "/api/admin/homepage/banners/{$banner->id}";
        $run = ['text' => 'STYLE ', 'size' => 48, 'font' => 'display', 'bold' => true];
        $custom = ['active' => true, 'lines' => [[$run, ['text' => 'that', 'size' => 12, 'font' => 'poppins', 'spaced' => true, 'pill' => true, 'tracking' => -2, 'leading' => 140]], []]];

        $this->withToken($token)->postJson($path, ['custom_text' => json_encode($custom)])->assertOk()->assertJsonPath('banner.custom_text', $custom);
        $this->getJson('/api/homepage/banners')->assertOk()->assertJsonPath('0.custom_text', $custom);
        $bad = [
            ['active' => true, 'lines' => [[[...$run, 'size' => 500]]]],
            ['active' => true, 'lines' => [[[...$run, 'font' => 'x']]]],
            ['active' => true, 'lines' => [[[...$run, 'href' => 'x']]]],
            ['active' => true, 'lines' => [[[...$run, 'pill' => 'red']]]],
            ['active' => true, 'lines' => [[[...$run, 'tracking' => 51]]]],
            ['active' => true, 'lines' => [[[...$run, 'leading' => 10]]]],
            ['active' => true, 'lines' => [['x']]],
            ['active' => true, 'lines' => [[[...$run, 'text' => str_repeat('a', 401)]]]],
            ['active' => true, 'lines' => array_fill(0, 13, [$run])],
            ['lines' => []],
            5,
        ];
        foreach ($bad as $value) {
            $this->withToken($token)->postJson($path, ['custom_text' => json_encode($value)])->assertUnprocessable()->assertJsonValidationErrors('custom_text');
        }
        $this->withToken($token)->postJson($path, ['title' => 'T'])->assertOk()->assertJsonPath('banner.custom_text', $custom);
        $this->withToken($token)->postJson($path, ['custom_text' => '{}'])->assertOk()->assertJsonPath('banner.custom_text', null);
    }
}
