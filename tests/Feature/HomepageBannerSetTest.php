<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\HomepageBanner;
use App\Models\HomepageBannerSet;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomepageBannerSetTest extends TestCase
{
    use RefreshDatabase;

    private HomepageBannerSet $main;

    protected function setUp(): void
    {
        parent::setUp();
        $admin = Admin::create(['name' => 'Super', 'email' => 'banner-sets@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $this->withToken($admin->createToken('test', ['admin:basic'])->plainTextToken);
        $this->main = HomepageBannerSet::query()->orderBy('id')->firstOrFail();
        $this->main->banners()->delete();
        $this->banner($this->main, 'hero', 'Main');
        $this->banner($this->main, 'side_top', 'Top');
        $this->banner($this->main, 'side_bottom', 'Bottom');
    }

    private function banner(HomepageBannerSet $set, string $placement, string $title): HomepageBanner
    {
        return HomepageBanner::create(['banner_set_id' => $set->id, 'placement' => $placement, 'title' => $title, 'image' => 'https://example.test/'.$title.'.jpg', 'href' => '/', 'is_active' => true]);
    }

    private function pick(int $setId)
    {
        return $this->postJson('/api/admin/homepage/layout', ['sections' => [['id' => 'hero', 'type' => 'hero', 'enabled' => true, 'banner_set_id' => $setId]]]);
    }

    public function test_the_homepage_starts_on_the_first_set_and_switches_to_the_picked_one(): void
    {
        $this->getJson('/api/homepage/layout')->assertOk()->assertJsonPath('0.banner_set_id', $this->main->id)->assertJsonPath('0.bannerType', 'three');
        $this->getJson('/api/homepage/banners')->assertOk()->assertJsonCount(3);

        // Copying to a 1 banner set leaves the side banners behind.
        $one = $this->postJson('/api/admin/homepage/banner-sets', ['type' => 'one', 'name' => 'Eid', 'copy_from_id' => $this->main->id])->assertCreated()->json('id');
        $this->assertSame(['Main'], HomepageBanner::where('banner_set_id', $one)->pluck('title')->all());
        $this->getJson('/api/homepage/banners')->assertJsonCount(3);

        $this->pick($one)->assertOk()->assertJsonPath('0.banner_set_id', $one)->assertJsonPath('0.bannerType', 'one');
        $this->getJson('/api/homepage/banners')->assertOk()->assertJsonCount(1)->assertJsonPath('0.banner_set_id', $one);
    }

    public function test_an_unfinished_set_cannot_go_on_the_homepage(): void
    {
        $set = HomepageBannerSet::create(['type' => 'three', 'name' => 'New']);
        $this->pick($set->id)->assertUnprocessable()->assertJsonValidationErrors('sections.0.banner_set_id');
        $this->banner($set, 'hero', 'H');
        $this->pick($set->id)->assertUnprocessable();
        $this->banner($set, 'side_top', 'A');
        $this->banner($set, 'side_bottom', 'B');
        $this->pick($set->id)->assertOk();
    }

    public function test_the_set_in_use_is_protected_and_others_are_free_to_change(): void
    {
        $spare = HomepageBannerSet::create(['type' => 'one', 'name' => 'Spare']);
        $hero = $this->banner($spare, 'hero', 'Spare');

        $this->postJson("/api/admin/homepage/banners/{$hero->id}", ['is_active' => false])->assertOk();
        $live = $this->main->banners()->where('placement', 'hero')->first();
        $this->postJson("/api/admin/homepage/banners/{$live->id}", ['is_active' => false])->assertUnprocessable();
        $side = $this->main->banners()->where('placement', 'side_top')->first();
        $this->postJson("/api/admin/homepage/banners/{$side->id}/delete")->assertUnprocessable();

        $this->postJson("/api/admin/homepage/banner-sets/{$this->main->id}/delete")->assertUnprocessable();
        $this->postJson("/api/admin/homepage/banner-sets/{$spare->id}", ['name' => 'Renamed'])->assertOk()->assertJsonPath('name', 'Renamed');
        $this->postJson("/api/admin/homepage/banner-sets/{$spare->id}/delete")->assertOk();
        $this->assertDatabaseMissing('homepage_banners', ['id' => $hero->id]);
    }

    public function test_a_two_banner_set_shows_and_needs_one_side_banner(): void
    {
        $empty = HomepageBannerSet::create(['type' => 'two', 'name' => 'Empty']);
        $this->banner($empty, 'hero', 'H');
        $this->pick($empty->id)->assertUnprocessable()->assertJsonValidationErrors('sections.0.banner_set_id');

        // Copying takes the first side banner only.
        $two = $this->postJson('/api/admin/homepage/banner-sets', ['type' => 'two', 'name' => 'Eid', 'copy_from_id' => $this->main->id])->assertCreated()->assertJsonPath('type', 'two')->json('id');
        $this->assertEqualsCanonicalizing(['Main', 'Top'], HomepageBanner::where('banner_set_id', $two)->pluck('title')->all());
        $this->pick($two)->assertOk()->assertJsonPath('0.bannerType', 'two');

        $side = HomepageBanner::where('banner_set_id', $two)->where('placement', 'side_top')->first();
        $wide = $this->asset('tall.jpg', 'admin', 1);
        $this->postJson("/api/admin/homepage/banners/{$side->id}", ['wide_image' => $wide])->assertOk()->assertJsonPath('banner.wide_image', $wide);
        $this->postJson("/api/admin/homepage/banners/{$side->id}/delete")->assertUnprocessable();

        // A spare side banner waits in the console, and lets the first one go.
        $this->banner(HomepageBannerSet::find($two), 'side_top', 'Spare')->update(['sort_order' => 9]);
        $this->getJson('/api/homepage/banners')->assertOk()->assertJsonCount(2);
        $this->postJson("/api/admin/homepage/banners/{$side->id}/delete")->assertOk();
    }

    public function test_a_one_banner_set_refuses_side_banners(): void
    {
        $one = HomepageBannerSet::create(['type' => 'one', 'name' => 'One']);
        $url = 'https://example.test/owned.jpg';
        \App\Models\MediaAsset::create(['owner_type' => 'admin', 'owner_id' => Admin::first()->id, 'source' => 'upload', 'url' => $url, 'file_name' => 'owned.jpg', 'mime_type' => 'image/jpeg']);

        $this->postJson('/api/admin/homepage/banners', ['banner_set_id' => $one->id, 'placement' => 'side_top', 'image' => $url])->assertUnprocessable()->assertJsonValidationErrors('placement');
        $this->postJson('/api/admin/homepage/banners', ['banner_set_id' => $one->id, 'placement' => 'hero', 'image' => $url])->assertCreated()->assertJsonPath('banner.banner_set_id', $one->id);
    }

    public function test_reordering_and_placement_are_scoped_to_the_selected_set(): void
    {
        $other = HomepageBannerSet::create(['type' => 'three', 'name' => 'Other']);
        $first = $this->banner($other, 'side_top', 'First');
        $second = $this->banner($other, 'side_bottom', 'Second');
        $this->postJson('/api/admin/homepage/banners/reorder', ['group' => 'side', 'ids' => [$second->id, $first->id]])
            ->assertOk()->assertJsonPath('0.id', $second->id);
        $mainSide = $this->main->banners()->where('placement', 'side_top')->firstOrFail();
        $this->postJson('/api/admin/homepage/banners/reorder', ['group' => 'side', 'ids' => [$second->id, $mainSide->id]])->assertUnprocessable();
        $this->postJson("/api/admin/homepage/banners/{$mainSide->id}", ['placement' => 'hero'])->assertUnprocessable()->assertJsonValidationErrors('placement');
    }

    public function test_migration_assigns_existing_banners_to_the_initial_set(): void
    {
        $migration = require database_path('migrations/2026_12_24_000001_create_homepage_banner_sets.php');
        $migration->down();
        $before = \Illuminate\Support\Facades\DB::table('homepage_banners')->select('id', 'image', 'title')->orderBy('id')->get()->toArray();
        $migration->up();
        $set = HomepageBannerSet::where('name', 'Homepage banners')->firstOrFail();
        $after = \Illuminate\Support\Facades\DB::table('homepage_banners')->select('id', 'image', 'title')->orderBy('id')->get()->toArray();
        $this->assertEquals($before, $after);
        $this->assertSame(count($before), HomepageBanner::where('banner_set_id', $set->id)->count());
        $this->assertSame('three', $set->type);
    }

    private function asset(string $name, string $ownerType, int $ownerId, string $mime = 'image/jpeg'): string
    {
        $url = "https://example.test/{$name}";
        \App\Models\MediaAsset::create(['owner_type' => $ownerType, 'owner_id' => $ownerId, 'source' => 'upload', 'url' => $url, 'file_name' => $name, 'mime_type' => $mime]);

        return $url;
    }
}
