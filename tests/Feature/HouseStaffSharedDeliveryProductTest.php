<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\DeliveryGroup;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Seller;
use App\Models\SizeChart;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HouseStaffSharedDeliveryProductTest extends TestCase
{
    use RefreshDatabase;

    public function test_house_staff_can_manage_only_nexf_shared_group_products(): void
    {
        $staff = Admin::create(['name' => 'House staff', 'email' => 'group-house-staff@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $member = $this->seller('Group Member', 'group-member');
        $outside = $this->seller('Outside Store', 'outside-store');
        DeliveryGroup::create(['name' => 'NEXF group', 'seller_ids' => [$member->id], 'includes_house' => true, 'ships_from_seller_id' => null]);
        $category = ProductCategory::create(['name' => 'Shared products', 'slug' => 'shared-products']);
        $memberProduct = Product::create(['seller_id' => $member->id, 'category_id' => $category->id, 'name' => 'Member product', 'slug' => 'member-product', 'product_type' => 'simple', 'status' => 'draft']);
        $outsideProduct = Product::create(['seller_id' => $outside->id, 'category_id' => $category->id, 'name' => 'Outside product', 'slug' => 'outside-product', 'product_type' => 'simple', 'status' => 'draft']);
        $token = $staff->createToken('test', ['admin'])->plainTextToken;

        $created = $this->withToken($token)->postJson('/api/admin/products', [
            'seller_id' => $member->id, 'category_id' => $category->id, 'name' => 'Created for member', 'product_type' => 'simple', 'status' => 'draft',
        ])->assertCreated()->assertJsonPath('product.seller_id', $member->id)->json('product');
        $this->withToken($token)->postJson("/api/admin/products/{$memberProduct->id}", ['name' => 'Updated member product'])
            ->assertOk()->assertJsonPath('product.name', 'Updated member product');
        $this->withToken($token)->postJson("/api/admin/products/{$memberProduct->id}/lots", [
            'lot_number' => 'HOUSE-GROUP-LOT', 'buying_price' => 50, 'selling_price' => 100, 'quantity' => 2,
        ])->assertCreated();
        $this->withToken($token)->postJson("/api/admin/products/{$memberProduct->id}", ['seller_id' => null])
            ->assertOk()->assertJsonPath('product.seller_id', null);
        $this->withToken($token)->postJson("/api/admin/products/{$created['id']}", ['seller_id' => $outside->id])
            ->assertForbidden();
        $this->withToken($token)->postJson("/api/admin/products/{$outsideProduct->id}", ['name' => 'Forbidden update'])
            ->assertNotFound();
    }

    public function test_house_staff_can_list_and_assign_only_house_or_shared_group_size_charts(): void
    {
        $staff = Admin::create(['name' => 'House staff', 'email' => 'group-chart-staff@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $member = $this->seller('Chart Group Member', 'chart-group-member');
        $outside = $this->seller('Chart Outside Store', 'chart-outside-store');
        DeliveryGroup::create(['name' => 'NEXF charts', 'seller_ids' => [$member->id], 'includes_house' => true, 'ships_from_seller_id' => null]);
        $category = ProductCategory::create(['name' => 'Chart products', 'slug' => 'chart-products']);
        $memberProduct = Product::create(['seller_id' => $member->id, 'category_id' => $category->id, 'name' => 'Member chart product', 'slug' => 'member-chart-product', 'product_type' => 'simple', 'status' => 'draft']);
        $houseChart = SizeChart::create(['name' => 'House chart', 'url' => 'https://example.test/house-chart.png']);
        $memberChart = SizeChart::create(['seller_id' => $member->id, 'name' => 'Member chart', 'url' => 'https://example.test/member-chart.png']);
        $outsideChart = SizeChart::create(['seller_id' => $outside->id, 'name' => 'Outside chart', 'url' => 'https://example.test/outside-chart.png']);
        $token = $staff->createToken('test', ['admin'])->plainTextToken;

        $this->withToken($token)->getJson('/api/admin/size-charts')
            ->assertOk()
            ->assertJsonFragment(['id' => $houseChart->id])
            ->assertJsonFragment(['id' => $memberChart->id])
            ->assertJsonMissing(['id' => $outsideChart->id]);
        $this->withToken($token)->postJson("/api/admin/products/{$memberProduct->id}", ['size_chart_id' => $memberChart->id])
            ->assertOk()
            ->assertJsonPath('product.size_chart_id', $memberChart->id);
        $this->withToken($token)->postJson("/api/admin/products/{$memberProduct->id}", ['size_chart_id' => $outsideChart->id])
            ->assertForbidden();
    }

    private function seller(string $name, string $slug): Seller
    {
        return Seller::create(['seller_name' => $name, 'store_name' => $name, 'store_slug' => $slug, 'email' => "{$slug}@example.test", 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
    }
}
