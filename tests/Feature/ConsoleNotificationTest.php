<?php

namespace Tests\Feature;

use App\Mail\OrderNotificationMail;
use App\Models\Admin;
use App\Models\ConsoleNotification;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Models\Seller;
use App\Services\ConsoleNotificationPreferenceService;
use App\Services\ConsoleNotificationService;
use App\Services\OrderNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ConsoleNotificationTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_and_store_bells_are_scoped_and_mutable(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'bell-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Store owner', 'email' => 'bell-store@example.test', 'store_name' => 'Bell Store', 'store_slug' => 'bell-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        ConsoleNotification::create(['recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'payment_submitted', 'title' => 'Payment waiting for verification', 'body' => 'Review it.', 'data' => ['url' => '/dashboard/payments']]);
        ConsoleNotification::create(['recipient_type' => 'seller', 'recipient_id' => $seller->id, 'type' => 'order_new', 'title' => 'New order NEXF-00001', 'data' => ['order_number' => 'NEXF-00001']]);

        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->getJson('/api/admin/notifications')
            ->assertOk()->assertJsonPath('unread_count', 1)->assertJsonPath('notifications.data.0.data.url', '/dashboard/payments');
        $this->withToken($seller->createToken('test', ['seller'])->plainTextToken)->getJson('/api/seller/notifications')
            ->assertOk()->assertJsonPath('unread_count', 1)->assertJsonPath('notifications.data.0.data.order_number', 'NEXF-00001');

        $this->withToken($seller->createToken('test-2', ['seller'])->plainTextToken)->postJson('/api/seller/notifications/read-all')->assertOk();
        $this->assertSame(0, ConsoleNotification::where('recipient_type', 'seller')->whereNull('read_at')->count());
        $this->assertSame(1, ConsoleNotification::where('recipient_type', 'admin')->whereNull('read_at')->count());
    }

    public function test_opening_a_console_bell_lazily_prunes_only_expired_notifications(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'prune-bell-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $other = Admin::create(['name' => 'Other', 'email' => 'prune-bell-other@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);

        $oldRead = ConsoleNotification::create(['recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'old_read', 'title' => 'Old read', 'read_at' => now()->subDays(31)]);
        $oldUnread = ConsoleNotification::create(['recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'old_unread', 'title' => 'Old unread']);
        $oldUnread->forceFill(['created_at' => now()->subDays(91), 'updated_at' => now()->subDays(91)])->save();
        $keepUnread = ConsoleNotification::create(['recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'keep', 'title' => 'Keep']);
        $otherOld = ConsoleNotification::create(['recipient_type' => 'admin', 'recipient_id' => $other->id, 'type' => 'other', 'title' => 'Other', 'read_at' => now()->subDays(31)]);

        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->getJson('/api/admin/notifications')->assertOk()->assertJsonPath('unread_count', 1);

        $this->assertDatabaseMissing('console_notifications', ['id' => $oldRead->id]);
        $this->assertDatabaseMissing('console_notifications', ['id' => $oldUnread->id]);
        $this->assertDatabaseHas('console_notifications', ['id' => $keepUnread->id]);
        $this->assertDatabaseHas('console_notifications', ['id' => $otherOld->id]);
    }

    public function test_new_order_notifies_admins_and_its_store(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'order-bell-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Store owner', 'email' => 'order-bell-store@example.test', 'store_name' => 'Bell Store', 'store_slug' => 'order-bell-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $order = Order::create(['order_number' => 'NEXF-00022', 'status' => 'pending', 'payment_status' => 'unpaid', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka']);
        OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50]);
        app(ConsoleNotificationPreferenceService::class)->save($admin, ['order_new' => ['bell' => true]]);

        app(ConsoleNotificationService::class)->orderPlaced($order);

        $this->assertDatabaseHas('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'order_new']);
        $this->assertDatabaseHas('console_notifications', ['recipient_type' => 'seller', 'recipient_id' => $seller->id, 'type' => 'order_new']);
    }

    public function test_order_alerts_and_emails_only_reach_console_logins_that_can_open_the_order(): void
    {
        Mail::fake();
        $admin = Admin::create(['name' => 'Admin', 'email' => 'visible-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $owner = Admin::create(['name' => 'Order moderator', 'email' => 'visible-moderator@example.test', 'password' => 'password123', 'role' => 'moderator', 'is_active' => true]);
        $otherModerator = Admin::create(['name' => 'Other moderator', 'email' => 'hidden-moderator@example.test', 'password' => 'password123', 'role' => 'moderator', 'is_active' => true]);
        $staff = Admin::create(['name' => 'NEXF staff', 'email' => 'hidden-staff@example.test', 'password' => 'password123', 'role' => 'staff', 'is_active' => true]);
        $order = Order::create(['order_number' => 'NEXF-VISIBILITY', 'created_by_admin_id' => $owner->id, 'status' => 'pending', 'payment_status' => 'unpaid', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_email' => 'buyer@example.test', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka']);
        OrderStoreGroup::create(['order_id' => $order->id, 'store_name' => 'Seller parcel', 'ships_by' => 'seller', 'subtotal' => 100, 'shipping_charge' => 0]);
        $preferences = app(ConsoleNotificationPreferenceService::class);
        foreach ([$admin, $owner, $otherModerator, $staff] as $login) {
            $preferences->save($login, ['order_new' => ['bell' => true]]);
        }

        app(OrderNotificationService::class)->placed($order);
        Mail::assertSent(OrderNotificationMail::class, fn (OrderNotificationMail $mail) => $mail->audience === 'admin' && $mail->hasTo($admin->email));
        Mail::assertSent(OrderNotificationMail::class, fn (OrderNotificationMail $mail) => $mail->audience === 'admin' && $mail->hasTo($owner->email));
        Mail::assertNotSent(OrderNotificationMail::class, fn (OrderNotificationMail $mail) => $mail->audience === 'admin' && ($mail->hasTo($otherModerator->email) || $mail->hasTo($staff->email)));

        $bells = app(ConsoleNotificationService::class);
        $bells->orderCancelled($order);
        $bells->manualPayment($order);
        foreach (['order_new', 'order_cancelled'] as $type) {
            $this->assertDatabaseHas('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => $type]);
            $this->assertDatabaseHas('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $owner->id, 'type' => $type]);
            $this->assertDatabaseMissing('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $otherModerator->id, 'type' => $type]);
            $this->assertDatabaseMissing('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $staff->id, 'type' => $type]);
        }
        // Payment verification is intentionally unavailable to moderators.
        $this->assertDatabaseHas('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $admin->id, 'type' => 'payment_submitted']);
        $this->assertDatabaseMissing('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $owner->id, 'type' => 'payment_submitted']);

        $order->storeGroups()->update(['ships_by' => 'nexf']);
        app(ConsoleNotificationService::class)->orderPlaced($order->fresh());
        $this->assertDatabaseHas('console_notifications', ['recipient_type' => 'admin', 'recipient_id' => $staff->id, 'type' => 'order_new']);
    }
}
