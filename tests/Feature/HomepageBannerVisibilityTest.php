<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\HomepageBanner;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomepageBannerVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_last_visible_hero_cannot_be_hidden_or_deleted(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'banners@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $hero = HomepageBanner::create(['placement' => 'hero', 'image' => 'https://example.test/hero.jpg', 'href' => '/', 'is_active' => true]);

        $this->withToken($token)->postJson("/api/admin/homepage/banners/{$hero->id}", ['is_active' => false])
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');
        $this->withToken($token)->postJson("/api/admin/homepage/banners/{$hero->id}/delete")
            ->assertUnprocessable()->assertJsonValidationErrors('is_active');

        HomepageBanner::create(['placement' => 'hero', 'image' => 'https://example.test/hero-2.jpg', 'href' => '/', 'is_active' => true]);
        $this->withToken($token)->postJson("/api/admin/homepage/banners/{$hero->id}", ['is_active' => false])->assertOk();
        $this->withToken($token)->postJson("/api/admin/homepage/banners/{$hero->id}/delete")->assertOk();
    }

    public function test_side_banner_accepts_top_and_bottom_text_positions(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'side-banners@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $banner = HomepageBanner::create(['placement' => 'side_top', 'image' => 'https://example.test/side.jpg', 'href' => '/', 'is_active' => true]);

        $this->withToken($token)->postJson("/api/admin/homepage/banners/{$banner->id}", ['text_alignment' => 'bottom'])
            ->assertOk()->assertJsonPath('banner.text_alignment', 'bottom');
        $this->withToken($token)->postJson("/api/admin/homepage/banners/{$banner->id}", ['text_alignment' => 'top'])
            ->assertOk()->assertJsonPath('banner.text_alignment', 'top');
    }

    public function test_banner_accepts_white_instead_of_stone_theme(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'white-banner@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $banner = HomepageBanner::create(['placement' => 'hero', 'image' => 'https://example.test/hero.jpg', 'href' => '/', 'is_active' => true]);

        $this->withToken($token)->postJson("/api/admin/homepage/banners/{$banner->id}", ['theme' => 'white'])
            ->assertOk()->assertJsonPath('banner.theme', 'white');
        $this->withToken($token)->postJson("/api/admin/homepage/banners/{$banner->id}", ['theme' => 'stone'])
            ->assertUnprocessable()->assertJsonValidationErrors('theme');
    }
}
