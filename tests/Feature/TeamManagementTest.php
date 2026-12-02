<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TeamManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_manage_team_roles_but_never_a_super_admin(): void
    {
        Mail::fake();
        $admin = Admin::create(['name' => 'Owner admin', 'email' => 'owner-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $super = Admin::create(['name' => 'Super', 'email' => 'super-team@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;

        $this->assertContains('team.manage', $admin->permissions());
        $created = $this->withToken($token)->postJson('/api/admin/admins', [
            'name' => 'New moderator', 'email' => 'new-moderator@example.test', 'role' => 'moderator',
        ])->assertCreated()->assertJsonPath('admin.role', 'moderator')->json('admin.id');

        $this->withToken($token)->getJson('/api/admin/admins')->assertOk();
        $this->withToken($token)->getJson('/api/admin/user-roster')->assertOk();
        $this->withToken($token)->postJson("/api/admin/admins/{$created}", ['is_active' => false])->assertOk();
        $this->withToken($token)->postJson("/api/admin/admins/{$super->id}", ['name' => 'Nope'])->assertForbidden();
        $this->withToken($token)->postJson("/api/admin/admins/{$super->id}/reset-password")->assertForbidden();
        $this->withToken($token)->postJson("/api/admin/admins/{$super->id}/delete")->assertForbidden();
    }
}
