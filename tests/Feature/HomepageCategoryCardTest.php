<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\HomepageCategoryCard;
use App\Models\HomepageOfferBlock;
use App\Models\ProductCategory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomepageCategoryCardTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeded_cards_use_named_desktop_and_mobile_assets(): void
    {
        $this->assertDatabaseHas('homepage_category_cards', ['name' => 'For Women', 'image' => '/assets/category/women.png', 'mobile_image' => '/assets/category/women-m.png']);
        $this->assertDatabaseHas('homepage_category_cards', ['name' => 'For Men', 'image' => '/assets/category/men.png', 'mobile_image' => '/assets/category/men-m.png']);
        $this->assertDatabaseHas('homepage_category_cards', ['name' => 'For Kids', 'image' => '/assets/category/kids.png', 'mobile_image' => '/assets/category/kids-m.png']);
        $this->assertDatabaseHas('homepage_category_cards', ['name' => 'T-Shirts & Polos', 'image' => '/assets/category/boy.png', 'mobile_image' => '/assets/category/boy-m.png']);
    }

    public function test_folder_picture_data_upgrade_changes_only_legacy_local_paths(): void
    {
        $legacyCard = HomepageCategoryCard::create(['name' => 'Legacy women', 'href' => '/shop', 'image' => '/assets/category/women.png', 'mobile_image' => null, 'theme' => 'pink', 'hidden' => false, 'sort_order' => 100]);
        $numberedCard = HomepageCategoryCard::create(['name' => 'Numbered women', 'href' => '/shop', 'image' => '/assets/category/1.png', 'mobile_image' => '/assets/category/1m.png', 'theme' => 'pink', 'hidden' => false, 'sort_order' => 101]);
        $uploadedCard = HomepageCategoryCard::create(['name' => 'Uploaded card', 'href' => '/shop', 'image' => 'https://cdn.example.test/uploaded.png', 'mobile_image' => null, 'theme' => 'blue', 'hidden' => false, 'sort_order' => 102]);
        $legacyOffer = HomepageOfferBlock::create(['row_type' => 'legacy', 'slot' => 100, 'title' => 'Legacy offer', 'cta' => 'Shop', 'href' => '/shop', 'image' => '/assets/offer/3.png', 'mobile_image' => null, 'theme' => 'blue', 'hidden' => false]);
        $uploadedOffer = HomepageOfferBlock::create(['row_type' => 'legacy', 'slot' => 101, 'title' => 'Uploaded offer', 'cta' => 'Shop', 'href' => '/shop', 'image' => 'https://cdn.example.test/offer.png', 'mobile_image' => null, 'theme' => 'blue', 'hidden' => false]);

        $migration = require database_path('migrations/2026_12_16_000001_use_folder_pictures_for_seeded_cards_and_offers.php');
        $migration->up();
        $numberedMigration = require database_path('migrations/2026_12_16_000002_replace_numbered_category_card_asset_paths.php');
        $numberedMigration->up();

        $this->assertDatabaseHas('homepage_category_cards', ['id' => $legacyCard->id, 'image' => '/assets/category/women.png', 'mobile_image' => '/assets/category/women-m.png']);
        $this->assertDatabaseHas('homepage_category_cards', ['id' => $numberedCard->id, 'image' => '/assets/category/women.png', 'mobile_image' => '/assets/category/women-m.png']);
        $this->assertDatabaseHas('homepage_category_cards', ['id' => $uploadedCard->id, 'image' => 'https://cdn.example.test/uploaded.png', 'mobile_image' => null]);
        $this->assertDatabaseHas('homepage_offer_blocks', ['id' => $legacyOffer->id, 'mobile_image' => '/assets/offer/3m.png']);
        $this->assertDatabaseHas('homepage_offer_blocks', ['id' => $uploadedOffer->id, 'mobile_image' => null]);
    }

    public function test_cards_are_ordered_visible_and_managed_only_by_super_admin(): void
    {
        $category = ProductCategory::create(['name' => 'Coats', 'slug' => 'coats', 'is_active' => true]);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'admin-card@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $super = Admin::create(['name' => 'Super', 'email' => 'super-card@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $cards = [
            ['category_id' => $category->id, 'name' => 'Coats', 'caption' => 'Warm layers', 'href' => '/shop?category=coats', 'image' => '/assets/category/men.png', 'mobile_image' => '/assets/category/men-m.png', 'cta' => 'Shop Now', 'theme' => 'blue', 'hidden' => false],
            ['category_id' => null, 'name' => 'Hidden', 'caption' => null, 'href' => '/shop', 'image' => '/assets/category/women.png', 'mobile_image' => '/assets/category/women-m.png', 'cta' => null, 'theme' => 'pink', 'hidden' => true],
        ];
        $this->revokeRolePermissions('admin', 'storefront.edit');
        $this->withToken($admin->createToken('test', ['admin:basic'])->plainTextToken)
            ->postJson('/api/admin/homepage/category-cards', ['cards' => $cards])->assertForbidden();
        $token = $super->createToken('test', ['admin:basic'])->plainTextToken;
        $this->withToken($token)->postJson('/api/admin/homepage/category-cards', ['cards' => $cards])
            ->assertOk()->assertJsonCount(2)->assertJsonPath('0.name', 'Coats');
        $this->withToken($token)->postJson('/api/admin/homepage/category-cards', ['cards' => []])
            ->assertOk()->assertJsonCount(0);
        $this->withToken($token)->postJson('/api/admin/homepage/category-cards', ['cards' => $cards])
            ->assertOk()->assertJsonCount(2);
        $this->getJson('/api/homepage/category-cards')->assertOk()->assertJsonCount(1)
            ->assertJsonPath('0.category.slug', 'coats');
        $category->update(['is_active' => false]);
        $this->getJson('/api/homepage/category-cards')->assertOk()->assertJsonCount(0);
        $this->withToken($token)->postJson('/api/admin/homepage/category-cards', ['cards' => [[
            ...$cards[0], 'href' => 'javascript:alert(1)',
        ]]])->assertUnprocessable();
    }
}
