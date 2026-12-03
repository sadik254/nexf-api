<?php

namespace Tests\Feature;

use App\Mail\AdminCreatedMail;
use App\Models\Admin;
use App\Models\PasswordResetCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AdminInviteTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_is_saved_when_its_invite_email_fails(): void
    {
        $owner = Admin::create(['name' => 'Owner', 'email' => 'owner-invite@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        Mail::shouldReceive('to')->once()->andThrow(new \RuntimeException('SMTP is unavailable'));

        $response = $this->withToken($owner->createToken('test', ['admin'])->plainTextToken)->postJson('/api/admin/create', [
            'name' => 'Invited moderator', 'email' => 'invite-failed@example.test', 'role' => 'moderator',
        ])->assertCreated()->assertJsonPath('mail_sent', false);

        $this->assertStringContainsString("couldn't be sent", $response->json('message'));
        $this->assertDatabaseHas('admins', ['email' => 'invite-failed@example.test', 'role' => 'moderator']);
    }

    public function test_resend_invite_replaces_the_old_setup_code(): void
    {
        Mail::fake();
        $owner = Admin::create(['name' => 'Owner', 'email' => 'owner-resend@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $invited = Admin::create(['name' => 'Invited staff', 'email' => 'invited-resend@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $old = app(\App\Services\PasswordResetCodeService::class)->issue($invited, 'admin');

        $this->withToken($owner->createToken('test', ['admin'])->plainTextToken)
            ->postJson("/api/admin/admins/{$invited->id}/resend-invite")
            ->assertOk()->assertJsonPath('message', 'Invite email sent.');

        $this->assertNotNull(PasswordResetCode::query()->where('account_id', $invited->id)->whereNotNull('replaced_at')->first());
        $this->assertFalse(app(\App\Services\PasswordResetCodeService::class)->check($invited, 'admin', $old));
        Mail::assertSent(AdminCreatedMail::class, fn (AdminCreatedMail $mail) => $mail->hasTo($invited->email));
    }

    public function test_roster_marks_an_active_never_signed_in_admin_as_invited_and_blocks_invalid_resends(): void
    {
        Mail::fake();
        $owner = Admin::create(['name' => 'Owner', 'email' => 'owner-status@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $invited = Admin::create(['name' => 'Invited admin', 'email' => 'invited-status@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $signedIn = Admin::create(['name' => 'Signed in admin', 'email' => 'signed-status@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true, 'last_login_at' => now()]);
        $suspended = Admin::create(['name' => 'Suspended admin', 'email' => 'suspended-status@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => false]);
        $token = $owner->createToken('test', ['admin'])->plainTextToken;

        $this->withToken($token)->getJson('/api/admin/user-roster?search=invited-status@example.test')->assertOk()->assertJsonPath('data.0.status', 'invited');
        $this->withToken($token)->postJson("/api/admin/admins/{$signedIn->id}/resend-invite")->assertUnprocessable();
        $this->withToken($token)->postJson("/api/admin/admins/{$suspended->id}/resend-invite")->assertUnprocessable();
    }
}
