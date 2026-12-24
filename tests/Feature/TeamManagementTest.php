<?php

namespace Tests\Feature;

use App\Models\Admin;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class TeamManagementTest extends TestCase
{
    use RefreshDatabase;

    public function test_taken_contacts_report_the_login_status_for_create_edit_and_profile(): void
    {
        Mail::fake();
        $owner = Admin::create(['name' => 'Owner', 'email' => 'contact-owner@example.test', 'phone' => '01700000001', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $deleted = Admin::create(['name' => 'Deleted', 'email' => 'contact-deleted@example.test', 'phone' => '01700000002', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $suspended = Admin::create(['name' => 'Suspended', 'email' => 'contact-suspended@example.test', 'phone' => '01700000003', 'password' => 'password123', 'role' => 'staff', 'is_active' => false]);
        $target = Admin::create(['name' => 'Target', 'email' => 'contact-target@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $deleted->delete();
        $token = $owner->createToken('test', ['admin'])->plainTextToken;
        $new = ['name' => 'New', 'role' => 'staff'];

        $this->withToken($token)->postJson('/api/admin/create', [...$new, 'email' => $deleted->email])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', 'This email belongs to a deleted login. Use another one.');
        $this->withToken($token)->postJson('/api/admin/create', [...$new, 'email' => 'free@example.test', 'phone' => $deleted->phone])
            ->assertUnprocessable()->assertJsonPath('errors.phone.0', 'This phone number belongs to a deleted login. Use another one.');
        $this->withToken($token)->postJson('/api/admin/create', [...$new, 'email' => $suspended->email])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', 'This email belongs to a suspended login. Restore it from Users instead.');
        $this->withToken($token)->postJson('/api/admin/create', [...$new, 'email' => $target->email])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', 'This email is already registered.');
        $this->withToken($token)->postJson("/api/admin/admins/{$target->id}", ['email' => $deleted->email])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', 'This email belongs to a deleted login. Use another one.');
        $this->withToken($token)->postJson("/api/admin/admins/{$target->id}", ['phone' => $suspended->phone])
            ->assertUnprocessable()->assertJsonPath('errors.phone.0', 'This phone number belongs to a suspended login. Restore it from Users instead.');
        $this->withToken($token)->postJson('/api/admin/me', ['email' => $deleted->email])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', 'This email belongs to a deleted login. Use another one.');
        $this->withToken($token)->postJson('/api/admin/me', ['phone' => $deleted->phone])
            ->assertUnprocessable()->assertJsonPath('errors.phone.0', 'This phone number belongs to a deleted login. Use another one.');
        $this->withToken($token)->postJson('/api/admin/me', ['email' => 'new-profile@example.test'])
            ->assertUnprocessable()->assertJsonPath('errors.email.0', 'Verify the new email to change it.');
        $this->withToken($token)->getJson('/api/admin/me')->assertOk()->assertJsonPath('is_active', true);
        $rows = collect($this->withToken($token)->getJson('/api/admin/admins')->assertOk()->json('data'));
        $this->assertFalse($rows->firstWhere('email', $suspended->email)['is_active']);
    }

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
