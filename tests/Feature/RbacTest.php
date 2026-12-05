<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\RolePermission;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class RbacTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_defaults_are_live_but_homepage_layout_is_super_admin_only(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'rbac-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($token)->getJson('/api/admin/homepage/banners')->assertOk();
        $this->withToken($token)->getJson('/api/admin/homepage/layout')->assertForbidden()->assertJsonPath('permission', 'homepage_layout.edit');
        $this->withToken($token)->getJson('/api/admin/dashboard')->assertOk();
        RolePermission::where('role', 'admin')->update(['permissions' => []]);
        Cache::forget('rbac.admin');
        $this->withToken($token)->getJson('/api/admin/dashboard')->assertForbidden();
        Cache::forget('rbac.admin');
    }

    public function test_every_console_group_route_has_permission_or_is_self_service(): void
    {
        $self = ['api/admin/login', 'api/admin/forgot-password', 'api/admin/reset-password', 'api/admin/check-reset-code', 'api/admin/me', 'api/admin/logout', 'api/admin/notification-preferences', 'api/sellers/login', 'api/sellers/onboard', 'api/sellers/forgot-password', 'api/sellers/reset-password', 'api/sellers/check-reset-code', 'api/sellers/me', 'api/sellers/logout', 'api/seller/staff/me', 'api/seller/notification-preferences'];
        foreach (Route::getRoutes() as $route) {
            $uri = $route->uri();
            if (! preg_match('~^api/(admin|seller)/~', $uri) || in_array($uri, $self, true) || str_contains($uri, '/me/')) {
                continue;
            }$has = collect($route->gatherMiddleware())->contains(fn ($m) => str_contains($m, 'PermissionMiddleware') || str_starts_with($m, 'perm:'));
            $this->assertTrue($has, "{$uri} has no perm middleware");
        }
    }

    public function test_roles_save_drops_forbidden_permissions_and_writes_an_audit_record(): void
    {
        $super = Admin::create(['name' => 'Super', 'email' => 'rbac-super@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $super->createToken('test', ['admin'])->plainTextToken;
        $roles = collect(['admin', 'seller_staff', 'moderator', 'seller', 'reseller'])->map(fn ($id) => ['id' => $id, 'permissions' => ['admins.manage', 'products.delete', 'dashboard.view', 'support.reply', 'storefront.edit', 'site_info.edit', 'payment_methods.manage', 'shipping_methods.manage', 'orders.take']])->all();
        $this->withToken($token)->postJson('/api/admin/roles', ['roles' => $roles])->assertOk()->assertJsonPath('2.permissions.0', 'orders.take');
        $this->assertDatabaseHas('audit_logs', ['action' => 'roles.updated']);
        $this->assertContains('storefront.edit', RolePermission::where('role', 'admin')->value('permissions'));
        $this->assertNotContains('admins.manage', RolePermission::where('role', 'seller')->value('permissions'));
        $this->assertNotContains('products.delete', RolePermission::where('role', 'seller_staff')->value('permissions'));
        $this->assertContains('orders.take', RolePermission::where('role', 'moderator')->value('permissions'));
    }

    public function test_admin_with_delegated_storefront_permission_cannot_open_homepage_layout(): void
    {
        $admin = Admin::create(['name' => 'Delegated Admin', 'email' => 'rbac-delegated@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        RolePermission::where('role', 'admin')->update(['permissions' => ['dashboard.view', 'storefront.edit', 'site_info.edit', 'payment_methods.manage', 'shipping_methods.manage']]);
        Cache::forget('rbac.admin');
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($token)->getJson('/api/admin/homepage/notices')->assertOk();
        $this->withToken($token)->getJson('/api/admin/homepage/category-cards')->assertOk();
        $this->withToken($token)->getJson('/api/admin/homepage/layout')->assertForbidden()->assertJsonPath('permission','homepage_layout.edit');
    }

    public function test_house_staff_uses_seller_staff_permissions_and_cannot_reach_admin_settings(): void
    {
        $staff = Admin::create(['name' => 'NEXF Staff', 'email' => 'house-staff@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $token = $staff->createToken('test', ['admin'])->plainTextToken;

        $this->assertSame('seller_staff', $staff->rbacRole());
        $this->assertContains('orders.manage', $staff->permissions());
        $this->assertContains('payments.view', $staff->permissions());
        $this->assertContains('payments.confirm', $staff->permissions());
        $this->assertContains('customers.lookup', $staff->permissions());
        $this->assertNotContains('customers.view', $staff->permissions());
        $this->assertNotContains('store_layout.edit', $staff->permissions());
        $this->assertNotContains('delivery_charges.edit', $staff->permissions());
        $this->withToken($token)->getJson('/api/admin/customers')->assertForbidden();
        $customer = Customer::create(['name' => 'Lookup buyer', 'email' => 'house-staff-lookup@example.test', 'phone' => '01712345678', 'password' => 'password123']);
        $customer->forceFill(['email_verified_at' => now()])->save();
        $this->withToken($token)->getJson('/api/admin/customers/lookup?phone=01712345678')
            ->assertOk()->assertJsonPath('data.0.id', $customer->id);
        $this->withToken($token)->getJson('/api/admin/me')->assertOk()
            ->assertJsonPath('role', 'staff')
            ->assertJsonPath('store_id', null);
        Cache::forget('rbac.seller_staff');
    }

    public function test_moderator_has_only_the_order_taking_defaults(): void
    {
        $moderator = Admin::create(['name' => 'Moderator', 'email' => 'moderator@example.test', 'password' => 'password123', 'role' => 'moderator', 'is_active' => true]);

        $this->assertSame('moderator', $moderator->rbacRole());
        $this->assertTrue($moderator->isHouseStaff());
        $this->assertContains('orders.take', $moderator->permissions());
        $this->assertContains('orders.special_discount', $moderator->permissions());
        $this->assertContains('orders.own_stats', $moderator->permissions());
        $this->assertContains('customers.lookup', $moderator->permissions());
        $this->assertNotContains('orders.manage', $moderator->permissions());
        $this->assertNotContains('payments.confirm', $moderator->permissions());
        Cache::forget('rbac.moderator');
    }
}
