<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SiteInfoTest extends TestCase
{
    use RefreshDatabase;

    public function test_authorized_admin_can_change_public_footer_content(): void
    {
        $this->getJson('/api/site-info')->assertOk()->assertJsonPath('address', '')->assertJsonPath('socials', []);
        // Explicit fixture input for persistence tests; public responses have no seeded fallback.
        $default = config('site-content.footer');

        $admin = Admin::create(['name' => 'Admin', 'email' => 'admin-footer@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $super = Admin::create(['name' => 'Super', 'email' => 'super-footer@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $adminToken = $admin->createToken('test', ['admin:basic'])->plainTextToken;
        $superToken = $super->createToken('test', ['admin:basic'])->plainTextToken;

        $changed = [...$default, 'blurb' => 'Updated marketplace description'];
        $this->withToken($adminToken)->postJson('/api/admin/site-info', $changed)->assertOk();
        $this->withToken($superToken)->postJson('/api/admin/site-info', [...$changed, 'locatorHref' => 'javascript:alert(1)'])->assertUnprocessable();
        $this->withToken($superToken)->postJson('/api/admin/site-info', $changed)->assertOk()->assertJsonPath('blurb', 'Updated marketplace description');
        $this->getJson('/api/site-info')->assertOk()->assertJsonPath('blurb', 'Updated marketplace description');
        $changed['socials'][0]['enabled'] = false;
        $changed['socials'][0]['href'] = '';
        $this->withToken($superToken)->postJson('/api/admin/site-info', $changed)->assertOk()->assertJsonPath('socials.0.href', '');
    }

    public function test_footer_saves_blank_legacy_fields_and_empty_lists(): void
    {
        $admin = Admin::create(['name' => 'Footer admin', 'email' => 'blank-footer@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $payload = [
            'name' => '', 'blurb' => '', 'address' => '', 'helpline' => '', 'email' => '', 'hours' => '', 'copyright' => '', 'locatorHref' => '',
            'contactTitle' => 'Contact us', 'locatorLabel' => 'Find us', 'helplineLabel' => 'Call us',
            'socials' => [], 'supportButtons' => [], 'footerColumns' => [],
        ];

        $this->withToken($token)->postJson('/api/admin/site-info', $payload)
            ->assertOk()->assertJsonPath('name', '')->assertJsonPath('footerColumns', []);
    }
}
