<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\LandingPage;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Services\MediaReferenceCleanupService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class LandingPageTest extends TestCase
{
    use RefreshDatabase;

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
