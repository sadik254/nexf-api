<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\Admin;
use App\Models\ConsoleNotification;
use App\Models\Order;
use App\Models\OrderStoreGroup;
use App\Models\Seller;
use App\Models\SellerStaff;
use App\Services\ConsoleNotificationPreferenceService;
use App\Services\ConsoleNotificationService;
use App\Services\OrderNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class NotificationPreferenceTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_save_its_own_preferences_and_bell_and_email_are_independent(): void
    {
        Mail::fake();
        $admin = Admin::create(['name' => 'Admin', 'email' => 'preferences-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;

        $this->withToken($token)->getJson('/api/admin/notification-preferences')->assertOk()
            ->assertJsonPath('preferences.order_new.email', true)->assertJsonPath('preferences.order_new.bell', false)
            ->assertJsonPath('preferences.out_of_stock.email', false)->assertJsonPath('preferences.out_of_stock.bell', true);
        $this->withToken($token)->postJson('/api/admin/notification-preferences', [
            'preferences' => ['order_new' => ['bell' => false], 'support_new' => ['email' => true]],
        ])->assertOk()->assertJsonPath('preferences.order_new.bell', false)->assertJsonPath('preferences.order_new.email', true)
            ->assertJsonPath('preferences.support_new.email', true);

        app(ConsoleNotificationService::class)->admins('order_new', 'New order', 'A new order needs review.');
        app(ConsoleNotificationService::class)->admins('support_new', 'New support ticket', 'A shopper needs help.', ['url' => '/dashboard/support']);

        $this->assertDatabaseMissing('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'order_new']);
        $this->assertDatabaseHas('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'support_new']);
        Mail::assertSent(NoticeMail::class, fn (NoticeMail $mail) => $mail->hasTo($admin->email) && $mail->subjectLine === 'New support ticket');
        $this->withToken($token)->postJson('/api/admin/notification-preferences', ['preferences' => ['unknown' => ['bell' => true]]])->assertUnprocessable();
    }

    public function test_store_staff_preferences_filter_the_shared_store_bell(): void
    {
        $seller = Seller::create(['seller_name' => 'Owner', 'email' => 'preferences-store@example.test', 'store_name' => 'Preference Store', 'store_slug' => 'preference-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $staff = SellerStaff::create(['seller_id' => $seller->id, 'name' => 'Staff', 'email' => 'preferences-staff@example.test', 'password' => 'password123', 'status' => 'active']);
        $token = $staff->createToken('test', ['seller'])->plainTextToken;
        $ownerToken = $seller->createToken('owner', ['seller'])->plainTextToken;
        ConsoleNotification::create(['recipient_type' => 'seller', 'recipient_id' => $seller->id, 'type' => 'order_new', 'title' => 'New order']);

        $this->withToken($ownerToken)->getJson('/api/seller/notification-preferences')->assertOk()
            ->assertJsonPath('preferences.order_new.bell', true);
        $this->withToken($token)->postJson('/api/seller/notification-preferences', ['preferences' => ['order_new' => ['bell' => false]]])->assertOk()
            ->assertJsonPath('preferences.order_new.bell', false)->assertJsonPath('preferences.order_new.email', false);
        $this->withToken($token)->getJson('/api/seller/notifications')->assertOk()
            ->assertJsonPath('unread_count', 0)->assertJsonPath('notifications.total', 0);

        $this->withToken($ownerToken)->getJson('/api/seller/notifications')->assertOk()
            ->assertJsonPath('unread_count', 1)->assertJsonPath('notifications.total', 1);
    }

    public function test_an_order_email_respects_the_recipient_email_switch(): void
    {
        Mail::fake();
        $admin = Admin::create(['name' => 'Admin', 'email' => 'order-email-switch@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson('/api/admin/notification-preferences', [
            'preferences' => ['order_new' => ['email' => false]],
        ])->assertOk();
        $order = Order::create(['order_number' => 'NEXF-EMAIL-SWITCH', 'status' => 'pending', 'payment_status' => 'unpaid', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka']);

        app(OrderNotificationService::class)->placed($order);

        Mail::assertNothingSent();
    }

    public function test_order_bells_respect_visibility_before_preferences(): void
    {
        $moderator = Admin::create(['name' => 'Owner', 'email' => 'preferences-moderator@example.test', 'password' => 'password123', 'role' => 'moderator', 'is_active' => true]);
        $other = Admin::create(['name' => 'Other', 'email' => 'preferences-other@example.test', 'password' => 'password123', 'role' => 'moderator', 'is_active' => true]);
        $order = Order::create(['order_number' => 'NEXF-PREFS', 'created_by_admin_id' => $moderator->id, 'status' => 'pending', 'payment_status' => 'unpaid', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka']);
        OrderStoreGroup::create(['order_id' => $order->id, 'store_name' => 'NEXF', 'ships_by' => 'nexf', 'subtotal' => 100, 'shipping_charge' => 0]);
        app(ConsoleNotificationPreferenceService::class)->save($moderator, ['order_new' => ['bell' => true]]);

        app(ConsoleNotificationService::class)->orderPlaced($order);
        $this->assertDatabaseHas('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $moderator->id, 'type' => 'order_new']);
        $this->assertDatabaseMissing('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $other->id, 'type' => 'order_new']);
    }
}
