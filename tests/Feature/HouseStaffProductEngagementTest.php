<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductQuestion;
use App\Models\Review;
use App\Models\Seller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HouseStaffProductEngagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_house_staff_can_reply_only_to_house_product_reviews_and_questions(): void
    {
        $staff = Admin::create(['name' => 'NEXF Staff', 'email' => 'engagement-house-staff@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'engagement-buyer@example.test', 'password' => 'password123']);
        $seller = Seller::create(['seller_name' => 'Owner', 'store_name' => 'Other Store', 'store_slug' => 'other-store', 'email' => 'engagement-seller@example.test', 'password' => 'password123', 'status' => 'approved', 'is_active' => true]);
        $category = ProductCategory::create(['name' => 'Engagement', 'slug' => 'engagement']);
        $houseProduct = Product::create(['category_id' => $category->id, 'name' => 'House product', 'slug' => 'house-engagement', 'product_type' => 'simple', 'status' => 'active']);
        $sellerProduct = Product::create(['seller_id' => $seller->id, 'category_id' => $category->id, 'name' => 'Seller product', 'slug' => 'seller-engagement', 'product_type' => 'simple', 'status' => 'active']);
        $houseReview = Review::create(['product_id' => $houseProduct->id, 'customer_id' => $customer->id, 'rating' => 5, 'comment' => 'Great', 'status' => 'approved']);
        $sellerReview = Review::create(['product_id' => $sellerProduct->id, 'customer_id' => $customer->id, 'rating' => 4, 'comment' => 'Good', 'status' => 'approved']);
        $houseQuestion = ProductQuestion::create(['product_id' => $houseProduct->id, 'customer_id' => $customer->id, 'question' => 'Is this washable?']);
        $sellerQuestion = ProductQuestion::create(['product_id' => $sellerProduct->id, 'customer_id' => $customer->id, 'question' => 'Is this available?']);
        $token = $staff->createToken('test', ['admin'])->plainTextToken;

        $this->withToken($token)->getJson('/api/admin/product-reviews?status=all')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $houseReview->id);
        $this->withToken($token)->getJson('/api/admin/product-questions?state=all')
            ->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $houseQuestion->id);
        $this->withToken($token)->postJson("/api/admin/product-reviews/{$houseReview->id}/respond", ['seller_response' => 'Thank you.'])
            ->assertOk()->assertJsonPath('review.seller_response', 'Thank you.');
        $this->withToken($token)->postJson("/api/admin/product-questions/{$houseQuestion->id}/answer", ['answer' => 'Yes.'])
            ->assertOk()->assertJsonPath('question.answer', 'Yes.');

        $this->withToken($token)->postJson("/api/admin/product-reviews/{$sellerReview->id}/respond", ['seller_response' => 'Not allowed.'])->assertNotFound();
        $this->withToken($token)->postJson("/api/admin/product-questions/{$sellerQuestion->id}/answer", ['answer' => 'Not allowed.'])->assertNotFound();
    }
}
