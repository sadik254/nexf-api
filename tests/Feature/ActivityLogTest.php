<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Seller;
use App\Models\SellerStaff;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_console_writes_are_logged_and_admin_can_read_them(): void
    {
        Mail::fake();
        $admin = Admin::create(['name' => 'Owner', 'email' => 'activity-owner@example.test', 'password' => 'password123', 'role' => 'admin']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $created = $this->withToken($token)->postJson('/api/admin/admins', ['name' => 'Log staff', 'email' => 'activity-staff@example.test', 'role' => 'staff'])->assertCreated()->json('admin.id');
        $this->withToken($token)->postJson("/api/admin/admins/{$created}", ['name' => 'Changed staff'])->assertOk();

        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'actor_type' => 'admin', 'area' => 'people']);
        $this->assertDatabaseHas('audit_logs', ['subject_id' => $created, 'action' => 'admin.updated', 'subject_label' => 'Changed staff']);
        $this->withToken($token)->getJson('/api/admin/activity-log?area=people')->assertOk()
            ->assertJsonPath('counts.people', 2)->assertJsonPath('entries.data.0.actor.name', 'Owner');
    }

    public function test_store_staff_cannot_read_activity_but_owner_can(): void
    {
        $seller = Seller::create(['seller_name' => 'Store owner', 'email' => 'activity-seller@example.test', 'store_name' => 'Activity Store', 'store_slug' => 'activity-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $staff = SellerStaff::create(['seller_id' => $seller->id, 'name' => 'Store staff', 'email' => 'activity-seller-staff@example.test', 'password' => 'password123', 'status' => 'active']);
        $ownerToken = $seller->createToken('test', ['seller'])->plainTextToken;
        $staffToken = $staff->createToken('test', ['seller'])->plainTextToken;
        AuditLog::create(['actor_type' => 'seller', 'actor_id' => $seller->id, 'actor_name' => $seller->seller_name, 'actor_role' => 'seller', 'store_id' => $seller->id, 'store_name' => $seller->store_name, 'area' => 'products', 'action' => 'product.updated', 'summary' => 'Edited Item', 'created_at' => now()]);
        AuditLog::create(['actor_type' => 'admin', 'actor_id' => 99, 'actor_name' => 'NEXF Admin', 'actor_role' => 'admin', 'store_id' => $seller->id, 'store_name' => $seller->store_name, 'area' => 'products', 'action' => 'product.updated', 'summary' => 'Edited Item', 'created_at' => now()]);

        $this->withToken($ownerToken)->getJson('/api/seller/activity-log')->assertOk()->assertJsonPath('counts.products', 1)->assertJsonCount(1, 'people');
        $this->withToken($staffToken)->getJson('/api/seller/activity-log')->assertForbidden();
    }
}
