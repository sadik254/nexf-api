<?php

namespace Tests\Feature;

use App\Http\Middleware\PermissionMiddleware;
use App\Models\Admin;
use App\Models\HomepageBanner;
use App\Models\MediaAsset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomepageBannerVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_banner_accepts_other_console_library_images_but_not_customer_video_or_trash(): void
    {
        $admin = Admin::create(['name' => 'Owner', 'email' => 'shared-banner@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $asset = fn (string $name, string $owner, string $mime) => MediaAsset::create([
            'owner_type' => $owner, 'owner_id' => 987, 'source' => 'upload', 'url' => "https://example.test/{$name}",
            'file_name' => $name, 'mime_type' => $mime,
        ]);
        $otherAdmin = $asset('other-admin.jpg', 'admin', 'image/jpeg');
        $store = $asset('store.jpg', 'seller', 'image/jpeg');
        $customer = $asset('customer.jpg', 'customer', 'image/jpeg');
        $video = $asset('video.mp4', 'admin', 'video/mp4');
        $trashed = $asset('trash.jpg', 'admin', 'image/jpeg');
        $trashed->delete();
        $add = fn ($url) => $this->withToken($token)->postJson('/api/admin/homepage/banners', ['placement' => 'hero', 'image' => $url]);

        $id = $add($otherAdmin->url)->assertCreated()->json('banner.id');
        $add($store->url)->assertCreated();
        $this->withToken($token)->postJson("/api/admin/homepage/banners/{$id}", ['image' => $store->url])->assertOk();
        foreach ([$customer->url, $video->url, $trashed->url, 'https://example.test/unknown.jpg'] as $url) {
            $add($url)->assertUnprocessable()->assertJsonValidationErrors('image');
        }
        $this->withToken($token)->postJson("/api/admin/homepage/banners/{$id}", ['image' => $store->url])->assertOk();
    }

    public function test_house_staff_library_scope_matches_house_media_visibility(): void
    {
        // Staff do not normally have storefront.edit; exercise the controller's
        // scope independently without changing the production permission rules.
        $this->withoutMiddleware(PermissionMiddleware::class);
        $staff = Admin::create(['name' => 'Staff', 'email' => 'house-banner@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $token = $staff->createToken('test', ['admin:basic'])->plainTextToken;
        $house = MediaAsset::create(['owner_type' => 'seller', 'owner_id' => 987, 'source' => 'upload', 'url' => 'https://example.test/house.jpg', 'file_name' => 'house.jpg', 'mime_type' => 'image/jpeg']);
        $house->storeLibraries()->create(['library_key' => 'house', 'seller_id' => null]);
        $storeOnly = MediaAsset::create(['owner_type' => 'seller', 'owner_id' => 987, 'source' => 'upload', 'url' => 'https://example.test/store-only.jpg', 'file_name' => 'store-only.jpg', 'mime_type' => 'image/jpeg']);
        $this->withToken($token)->postJson('/api/admin/homepage/banners', ['placement' => 'hero', 'image' => $house->url])->assertCreated();
        $this->withToken($token)->postJson('/api/admin/homepage/banners', ['placement' => 'hero', 'image' => $storeOnly->url])->assertUnprocessable()->assertJsonValidationErrors('image');
    }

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
