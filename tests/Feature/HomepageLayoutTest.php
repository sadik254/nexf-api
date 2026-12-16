<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class HomepageLayoutTest extends TestCase
{
    use RefreshDatabase;

    public function test_homepage_layout_is_persistent_ordered_and_super_admin_only(): void
    {
        $this->getJson('/api/homepage/layout')->assertOk()->assertJsonPath('0.type', 'hero');
        $admin = Admin::create(['name' => 'Admin', 'email' => 'admin-layout@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $super = Admin::create(['name' => 'Super', 'email' => 'super-layout@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $sections = [['id' => 'trust', 'type' => 'trust', 'enabled' => true], ['id' => 'hero', 'type' => 'hero', 'enabled' => false]];
        $this->withToken($admin->createToken('test', ['admin:basic'])->plainTextToken)
            ->postJson('/api/admin/homepage/layout', ['sections' => $sections])->assertForbidden();
        $token = $super->createToken('test', ['admin:basic'])->plainTextToken;
        $this->withToken($token)->postJson('/api/admin/homepage/layout', ['sections' => $sections])->assertOk()->assertJsonPath('0.type', 'trust');
        $this->getJson('/api/homepage/layout')->assertOk()->assertJsonCount(2)->assertJsonPath('1.enabled', false);
        $this->withToken($token)->postJson('/api/admin/homepage/layout', ['sections' => [
            ['id' => 'collection', 'type' => 'collection', 'enabled' => true],
        ]])->assertUnprocessable();
    }

    public function test_homepage_layout_persists_independent_desktop_and_mobile_visibility(): void
    {
        $admin = Admin::create(['name' => 'Layout owner', 'email' => 'layout-owner@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $sections = [['id' => 'hero', 'type' => 'hero', 'enabled' => true, 'hideOnDesktop' => true]];

        $this->withToken($token)->postJson('/api/admin/homepage/layout', ['sections' => $sections])
            ->assertOk()
            ->assertJsonPath('0.hideOnDesktop', true)
            ->assertJsonMissingPath('0.hideOnMobile');
        $this->getJson('/api/homepage/layout')->assertOk()->assertJsonPath('0.hideOnDesktop', true);

        $sections[0]['hideOnMobile'] = true;
        $this->withToken($token)->postJson('/api/admin/homepage/layout', ['sections' => $sections])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sections.0.hideOnDesktop')
            ->assertJsonFragment(['A section cannot be hidden on both desktop and mobile. Turn the section off instead.']);
    }

    public function test_new_arrivals_persists_its_slider_and_can_hide_top_sellings(): void
    {
        $admin = Admin::create(['name' => 'Layout owner', 'email' => 'new-arrivals@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $sections = [[
            'id' => 'new-arrivals',
            'type' => 'newArrivals',
            'enabled' => true,
            'newSource' => 'auto',
            'topSource' => 'auto',
            'showTrending' => false,
            'slider' => true,
        ]];

        $this->withToken($token)->postJson('/api/admin/homepage/layout', ['sections' => $sections])
            ->assertOk()
            ->assertJsonPath('0.type', 'newArrivals')
            ->assertJsonPath('0.showTrending', false)
            ->assertJsonPath('0.slider', true);
        $this->getJson('/api/homepage/layout/new-arrivals/products?tab=top')->assertOk()->assertExactJson([]);
        $this->getJson('/api/homepage/layout/new-arrivals/products')->assertOk();
        $this->withToken($token)->postJson('/api/admin/homepage/preview-products', [...$sections[0], 'tab' => 'top'])
            ->assertOk()->assertExactJson([]);
    }
}
