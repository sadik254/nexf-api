<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\Admin;
use App\Models\ConsoleNotification;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Reseller;
use App\Models\ReturnRequest;
use App\Models\Seller;
use App\Models\SellerStaff;
use App\Models\SupportTicket;
use App\Services\MediaUploadService;
use App\Services\SupportInboxService;
use DirectoryTree\ImapEngine\MailboxInterface;
use DirectoryTree\ImapEngine\Testing\FakeFolder;
use DirectoryTree\ImapEngine\Testing\FakeMailbox;
use DirectoryTree\ImapEngine\Testing\FakeMessage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class SupportTicketTest extends TestCase
{
    use RefreshDatabase;

    public function test_staff_resolving_a_ticket_just_reopened_after_return_completion_does_not_send_a_second_notice(): void
    {
        Mail::fake();
        $admin = Admin::create(['name' => 'Admin', 'email' => 'return-ticket-admin@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'return-ticket-buyer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'RETURN-TICKET', 'customer_id' => $customer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $item = OrderItem::create(['order_id' => $order->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'fulfillment_status' => 'delivered']);
        $ticket = SupportTicket::create(['customer_id' => $customer->id, 'order_id' => $order->id, 'reference' => 'SUP-RETURN', 'category' => 'Order', 'subject' => 'Refund', 'status' => 'open']);
        ReturnRequest::create(['order_id' => $order->id, 'order_item_id' => $item->id, 'customer_id' => $customer->id, 'support_ticket_id' => $ticket->id, 'reference' => 'RET-RETURN', 'type' => 'refund', 'status' => 'refunded', 'quantity' => 1, 'reason' => 'Damaged', 'refund_to' => 'balance', 'refund_amount' => 100, 'completed_at' => now()]);

        $this->withToken($admin->createToken('admin', ['admin:basic'])->plainTextToken)->postJson("/api/admin/support-tickets/{$ticket->id}/resolve")->assertOk();

        Mail::assertNothingSent();
    }

    public function test_customer_seller_and_admin_only_see_their_tickets_and_can_reply(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'buyer-support@example.test', 'password' => 'password123']);
        $other = Customer::create(['name' => 'Other', 'email' => 'other-support@example.test', 'password' => 'password123']);
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'seller-support@example.test', 'store_name' => 'Store', 'store_slug' => 'support-store', 'kyc_type' => 'nid', 'kyc_number' => '1', 'kyc_document_url' => 'https://example.test/id', 'product_category' => 'Clothing', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $otherSeller = Seller::create(['seller_name' => 'Other seller', 'email' => 'other-seller-support@example.test', 'store_name' => 'Other store', 'store_slug' => 'other-support-store', 'kyc_type' => 'nid', 'kyc_number' => '2', 'kyc_document_url' => 'https://example.test/id', 'product_category' => 'Clothing', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'admin-support@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $customerToken = $customer->createToken('test', ['customer:basic'])->plainTextToken;
        $ticketId = $this->withToken($customerToken)->postJson('/api/customers/support-tickets', [
            'seller_id' => $seller->id, 'category' => 'Delivery', 'subject' => 'Parcel delayed', 'body' => 'Where is my parcel?',
        ])->assertCreated()->assertJsonPath('messages.0.author_type', 'customer')->json('id');
        $this->withToken($other->createToken('test', ['customer:basic'])->plainTextToken)
            ->getJson("/api/customers/support-tickets/{$ticketId}")->assertNotFound();
        $this->withToken($otherSeller->createToken('test', ['seller:basic'])->plainTextToken)
            ->getJson("/api/seller/support-tickets/{$ticketId}")->assertNotFound();
        $sellerToken = $seller->createToken('test', ['seller:basic'])->plainTextToken;
        $this->withToken($sellerToken)->getJson('/api/seller/support-tickets')->assertOk()->assertJsonPath('total', 1);
        $this->withToken($sellerToken)->postJson("/api/seller/support-tickets/{$ticketId}/messages", ['body' => 'We are checking.'])
            ->assertOk()->assertJsonCount(2, 'messages')->assertJsonPath('messages.1.author_type', 'seller');
        $this->withToken($sellerToken)->postJson("/api/seller/support-tickets/{$ticketId}/resolve")->assertOk()->assertJsonPath('status', 'resolved');
        $this->withToken($sellerToken)->postJson("/api/seller/support-tickets/{$ticketId}/reopen")->assertOk()->assertJsonPath('status', 'open')->assertJsonPath('resolved_at', null);
        $this->withToken($sellerToken)->postJson("/api/seller/support-tickets/{$ticketId}/resolve")->assertOk();
        $this->withToken($customerToken)->postJson("/api/customers/support-tickets/{$ticketId}/messages", ['body' => 'Still waiting.'])
            ->assertOk()->assertJsonPath('status', 'open');
        $this->withToken($admin->createToken('test', ['admin:basic'])->plainTextToken)
            ->getJson('/api/admin/support-tickets')->assertOk()->assertJsonPath('total', 1);
        $this->withToken($customerToken)->postJson('/api/customers/support-tickets', [
            'category' => 'Delivery', 'subject' => 'Unsafe', 'body' => 'Test', 'attachments' => ['javascript:alert(1)'],
        ])->assertUnprocessable();
    }

    public function test_reseller_support_tickets_are_persisted_and_scoped_to_the_owner(): void
    {
        $reseller = Reseller::create(['name' => 'Partner', 'email' => 'partner-ticket@example.test', 'password' => 'password123']);
        $other = Reseller::create(['name' => 'Other', 'email' => 'other-ticket@example.test', 'password' => 'password123']);
        $token = $reseller->createToken('test', ['reseller:basic'])->plainTextToken;
        $ticketId = $this->withToken($token)->postJson('/api/resellers/support-tickets', [
            'category' => 'Account', 'subject' => 'Commission question', 'body' => 'Please explain this month’s target.',
        ])->assertCreated()->assertJsonPath('reseller_id', $reseller->id)->assertJsonPath('messages.0.author_type', 'reseller')->json('id');
        $this->withToken($token)->getJson('/api/resellers/support-tickets')->assertOk()->assertJsonPath('total', 1);
        $this->withToken($other->createToken('test', ['reseller:basic'])->plainTextToken)
            ->getJson("/api/resellers/support-tickets/{$ticketId}")->assertNotFound();
        $this->withToken($token)->postJson("/api/resellers/support-tickets/{$ticketId}/messages", ['body' => 'Following up.'])
            ->assertOk()->assertJsonCount(2, 'messages')->assertJsonPath('messages.1.author_type', 'reseller');
    }

    public function test_customer_can_resolve_their_ticket_and_console_reads_are_persisted(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'ticket-read-buyer@example.test', 'password' => 'password123']);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'ticket-read-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customerToken = $customer->createToken('test', ['customer:basic'])->plainTextToken;
        $ticketId = $this->withToken($customerToken)->postJson('/api/customers/support-tickets', [
            'category' => 'Account', 'subject' => 'Please help', 'body' => 'I need help.',
        ])->assertCreated()->json('id');

        $adminToken = $admin->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($adminToken)->getJson("/api/admin/support-tickets/{$ticketId}?peek=1")->assertOk();
        $this->assertDatabaseHas('support_tickets', ['id' => $ticketId, 'store_read_at' => null]);

        $this->withToken($adminToken)->getJson("/api/admin/support-tickets/{$ticketId}")->assertOk();
        $this->assertDatabaseMissing('support_tickets', ['id' => $ticketId, 'store_read_at' => null]);
        $this->withToken($customerToken)->postJson("/api/customers/support-tickets/{$ticketId}/messages", ['body' => 'Any update?'])->assertOk();
        $this->assertDatabaseHas('support_tickets', ['id' => $ticketId, 'store_read_at' => null]);

        $this->withToken($customerToken)->postJson("/api/customers/support-tickets/{$ticketId}/resolve")
            ->assertOk()->assertJsonPath('status', 'resolved');
        $this->withToken($customerToken)->postJson("/api/customers/support-tickets/{$ticketId}/reopen")
            ->assertOk()->assertJsonPath('status', 'open')->assertJsonPath('resolved_at', null);
        $this->assertDatabaseHas('support_tickets', ['id' => $ticketId, 'status' => 'open', 'store_read_at' => null]);
    }

    public function test_staff_resolution_emails_customer_reseller_and_guest_once(): void
    {
        Mail::fake();
        config()->set('app.frontend_url', 'https://nexflifestyle.test');
        config()->set('support.inbox.address', 'support@nexflifestyle.com');
        $admin = Admin::create(['name' => 'Admin', 'email' => 'resolved-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Customer One', 'email' => 'resolved-customer@example.test', 'password' => 'password123']);
        $reseller = Reseller::create(['name' => 'Reseller One', 'email' => 'resolved-reseller@example.test', 'password' => 'password123']);
        $customerTicket = SupportTicket::create(['customer_id' => $customer->id, 'category' => 'Account', 'subject' => 'Customer ticket']);
        $resellerTicket = SupportTicket::create(['reseller_id' => $reseller->id, 'category' => 'Account', 'subject' => 'Reseller ticket']);
        $guestTicket = SupportTicket::create(['guest_name' => 'Guest One', 'guest_email' => 'resolved-guest@example.test', 'category' => 'Contact', 'subject' => 'Guest ticket']);
        foreach ([$customerTicket, $resellerTicket, $guestTicket] as $ticket) {
            $ticket->update(['reference' => 'SUP-'.str_pad((string) $ticket->id, 5, '0', STR_PAD_LEFT)]);
        }
        $adminToken = $admin->createToken('test', ['admin'])->plainTextToken;

        foreach ([$customerTicket, $resellerTicket, $guestTicket] as $ticket) {
            $this->withToken($adminToken)->postJson("/api/admin/support-tickets/{$ticket->id}/resolve")->assertOk()->assertJsonPath('status', 'resolved');
        }
        Mail::assertSent(NoticeMail::class, 3);
        Mail::assertSent(NoticeMail::class, function (NoticeMail $mail) use ($customerTicket): bool {
            return $mail->hasTo('resolved-customer@example.test')
                && $mail->subjectLine === "Your support ticket is resolved [{$customerTicket->reference}]"
                && $mail->data['button']['url'] === 'https://nexflifestyle.test/account/support';
        });
        Mail::assertSent(NoticeMail::class, function (NoticeMail $mail): bool {
            return $mail->hasTo('resolved-reseller@example.test')
                && $mail->data['button']['url'] === 'https://nexflifestyle.test/dashboard/support';
        });
        Mail::assertSent(NoticeMail::class, function (NoticeMail $mail) use ($guestTicket): bool {
            return $mail->hasTo('resolved-guest@example.test')
                && $mail->envelope()->replyTo[0]->address === 'support@nexflifestyle.com'
                && $mail->headers()->messageId === "sup-{$guestTicket->fresh()->reply_token}-resolved@nexflifestyle.com";
        });
        // Resolving an already resolved ticket, or a shopper resolving their
        // own ticket, never sends another email.
        $this->withToken($adminToken)->postJson("/api/admin/support-tickets/{$customerTicket->id}/resolve")->assertOk();
        $selfTicket = SupportTicket::create(['customer_id' => $customer->id, 'category' => 'Account', 'subject' => 'Self resolved']);
        $selfTicket->update(['reference' => 'SUP-99999']);
        $this->withToken($customer->createToken('customer', ['customer:basic'])->plainTextToken)
            ->postJson("/api/customers/support-tickets/{$selfTicket->id}/resolve")->assertOk();
        Mail::assertSent(NoticeMail::class, 3);

        $token = $guestTicket->fresh()->reply_token;
        $headers = "References: <sup-{$token}-resolved@nexflifestyle.com>";
        $this->assertTrue(app(SupportInboxService::class)->ingest('resolved-guest@example.test', 'Re: Guest ticket', 'Still need help.', '<resolved-reply@example.test>', [], $headers));
        $this->assertDatabaseHas('support_tickets', ['id' => $guestTicket->id, 'status' => 'open', 'resolved_at' => null]);
    }

    public function test_console_staff_can_open_customer_and_guest_tickets_with_the_right_store_scope(): void
    {
        $customer = Customer::create(['name' => 'Suspended buyer', 'email' => 'suspended-ticket@example.test', 'phone' => '01766666666', 'password' => 'password123', 'crm_status' => 'suspended']);
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'console-seller@example.test', 'store_name' => 'Console Store', 'store_slug' => 'console-store', 'kyc_type' => 'nid', 'kyc_number' => '11', 'kyc_document_url' => 'https://example.test/id', 'product_category' => 'Clothing', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $otherSeller = Seller::create(['seller_name' => 'Other', 'email' => 'console-other@example.test', 'store_name' => 'Other Store', 'store_slug' => 'console-other-store', 'kyc_type' => 'nid', 'kyc_number' => '12', 'kyc_document_url' => 'https://example.test/id', 'product_category' => 'Clothing', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'console-ticket-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);

        $this->withToken($admin->createToken('test', ['admin:basic'])->plainTextToken)
            ->postJson('/api/admin/support-tickets', ['customer_id' => $customer->id, 'no_store' => true, 'category' => 'Account', 'subject' => 'Account help', 'body' => 'Opened by the support team.'])
            ->assertCreated()->assertJsonPath('customer_id', $customer->id)->assertJsonPath('no_store', true)->assertJsonPath('seller_id', null)->assertJsonPath('reference', 'SUP-00001')->assertJsonPath('messages.0.author_type', 'admin');

        $guest = $this->withToken($admin->createToken('test2', ['admin:basic'])->plainTextToken)
            ->postJson('/api/admin/support-tickets', ['guest_name' => 'Guest caller', 'guest_phone' => '01777777777', 'guest_email' => 'caller@example.test', 'seller_id' => $seller->id, 'no_store' => true, 'category' => 'Delivery', 'subject' => 'Delivery issue', 'body' => 'Opened for a caller.'])
            ->assertCreated()->assertJsonPath('guest_phone', '01777777777')->assertJsonPath('seller_id', $seller->id)->assertJsonPath('no_store', false);

        $order = Order::create(['order_number' => 'SUP-ORDER', 'status' => 'pending', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01766666666', 'shipping_address' => 'Dhaka']);
        OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'product_name' => 'Store item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50]);
        $staff = SellerStaff::create(['seller_id' => $seller->id, 'name' => 'Store helper', 'email' => 'store-helper@example.test', 'password' => 'password123', 'status' => 'active']);
        $staffToken = $staff->createToken('test', ['seller:basic'])->plainTextToken;
        $this->withToken($staffToken)->postJson('/api/seller/support-tickets', ['guest_name' => 'Guest', 'guest_phone' => '01788888888', 'order_id' => $order->id, 'category' => 'Order', 'subject' => 'Parcel query', 'body' => 'Opened by store staff.'])
            ->assertCreated()->assertJsonPath('seller_id', $seller->id)->assertJsonPath('messages.0.author_type', 'seller_staff')->assertJsonPath('messages.0.author_name', 'Store helper');

        $otherOrder = Order::create(['order_number' => 'OTHER-ORDER', 'status' => 'pending', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01766666666', 'shipping_address' => 'Dhaka']);
        OrderItem::create(['order_id' => $otherOrder->id, 'seller_id' => $otherSeller->id, 'product_name' => 'Other item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50]);
        $this->withToken($staffToken)->postJson('/api/seller/support-tickets', ['guest_name' => 'Guest', 'guest_phone' => '01788888888', 'order_id' => $otherOrder->id, 'category' => 'Order', 'subject' => 'Not ours', 'body' => 'This must not be created.'])
            ->assertUnprocessable()->assertJsonValidationErrors('order_id');
    }

    public function test_staff_reply_is_emailed_to_a_guest_and_inbox_reply_is_verified_by_sender_and_token(): void
    {
        config()->set('support.inbox.address', 'support@nexflifestyle.com');
        Mail::fake();
        $admin = Admin::create(['name' => 'Admin', 'email' => 'guest-reply-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $ticket = SupportTicket::create(['guest_name' => 'Guest', 'guest_email' => 'guest@example.test', 'category' => 'Contact', 'subject' => 'Need help']);
        $ticket->update(['reference' => 'SUP-00001']);
        $ticket->messages()->create(['author_type' => 'guest', 'author_id' => 0, 'body' => 'My first message', 'attachments' => []]);
        $token = $admin->createToken('test', ['admin:basic'])->plainTextToken;

        $this->withToken($token)->postJson("/api/admin/support-tickets/{$ticket->id}/messages", ['body' => 'We can help.', 'attachments' => ['https://media.example.test/reply.pdf']])
            ->assertOk();

        Mail::assertSent(NoticeMail::class, function (NoticeMail $mail) use ($ticket): bool {
            $envelope = $mail->envelope();

            return $mail->subjectLine === 'Re: Need help [SUP-00001]'
                && $mail->data['quote'] === 'We can help.'
                && $mail->data['quoteAttachments'] === ['https://media.example.test/reply.pdf']
                && $envelope->replyTo[0]->address === 'support@nexflifestyle.com'
                && $mail->headers()->messageId === "sup-{$ticket->reply_token}-2@nexflifestyle.com";
        });

        $ticket->update(['status' => 'resolved', 'resolved_at' => now()]);
        $inbox = app(SupportInboxService::class);
        $subject = 'Re: Need help [SUP-00001]';
        $headers = "In-Reply-To: <sup-{$ticket->reply_token}-2@nexflifestyle.com>\r\nReferences: <sup-{$ticket->reply_token}-2@nexflifestyle.com>";
        $this->assertTrue($inbox->ingest('guest@example.test', $subject, "Thanks for helping.\n\nOn yesterday NEXF Lifestyle wrote:\n> Old email", '<guest-reply-1@example.test>', [], $headers));
        $this->assertDatabaseHas('support_messages', ['support_ticket_id' => $ticket->id, 'author_type' => 'guest', 'body' => 'Thanks for helping.', 'inbound_message_id' => '<guest-reply-1@example.test>']);
        $this->assertDatabaseHas('support_tickets', ['id' => $ticket->id, 'status' => 'open', 'resolved_at' => null, 'store_read_at' => null]);
        $this->assertSame(1, ConsoleNotification::query()->where('type', 'support_reply')->count());

        // A mail reader retry is harmless, and a mismatched sender cannot add
        // a message even if they somehow know a ticket's token.
        $this->assertTrue($inbox->ingest('guest@example.test', $subject, 'Retry', '<guest-reply-1@example.test>', [], $headers));
        $this->assertFalse($inbox->ingest('attacker@example.test', $subject, 'Nope', '<guest-reply-2@example.test>', [], $headers));
        $this->assertDatabaseCount('support_messages', 3);

        // Emails sent before the Message-ID flow retain their subject token.
        $this->assertTrue($inbox->ingest('guest@example.test', "Re: Need help [SUP-00001-{$ticket->reply_token}]", 'Legacy reply', '<guest-reply-legacy@example.test>'));
    }

    public function test_support_inbox_reads_unseen_replies_without_the_php_imap_extension(): void
    {
        $ticket = SupportTicket::create(['guest_name' => 'Guest', 'guest_email' => 'engine@example.test', 'category' => 'Contact', 'subject' => 'IMAP engine']);
        $ticket->update(['reference' => 'SUP-00004']);
        config()->set('support.inbox', [
            'host' => 'imap.example.test',
            'port' => 993,
            'encryption' => 'ssl',
            'username' => 'support@example.test',
            'password' => 'secret',
            'mailbox' => 'INBOX',
        ]);

        $message = new FakeMessage(1, [], implode("\r\n", [
            'From: engine@example.test',
            'Subject: Re: IMAP engine [SUP-00004]',
            'Message-ID: <engine-reply@example.test>',
            "References: <sup-{$ticket->reply_token}-1@nexflifestyle.com>",
            'Content-Type: text/plain; charset=UTF-8',
            '',
            'Read through the PHP IMAP engine.',
        ]));
        $mailbox = new FakeMailbox([], [
            new FakeFolder('INBOX', [], [$message]),
        ]);
        $inbox = new class(app(MediaUploadService::class), $mailbox) extends SupportInboxService
        {
            public function __construct(MediaUploadService $uploads, private MailboxInterface $fakeMailbox)
            {
                parent::__construct($uploads);
            }

            protected function mailbox(array $config): MailboxInterface
            {
                return $this->fakeMailbox;
            }
        };

        $this->assertSame(1, $inbox->fetchUnread());
        $this->assertTrue($message->isSeen());
        $this->assertDatabaseHas('support_messages', ['support_ticket_id' => $ticket->id, 'inbound_message_id' => '<engine-reply@example.test>', 'body' => 'Read through the PHP IMAP engine.']);
    }

    public function test_verified_guest_email_attachments_are_saved_to_r2_with_the_ticket_message(): void
    {
        Storage::fake('r2');
        config()->set('filesystems.disks.r2.url', 'https://media.example.test');
        $ticket = SupportTicket::create(['guest_name' => 'Guest', 'guest_email' => 'attachments@example.test', 'category' => 'Contact', 'subject' => 'Photo attached']);
        $ticket->update(['reference' => 'SUP-00002']);
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVQIHWP4z8DwHwAFgAI/ScLpcQAAAABJRU5ErkJggg==', true);
        $subject = "Re: Photo attached [SUP-00002-{$ticket->reply_token}]";

        $this->assertTrue(app(SupportInboxService::class)->ingest('attachments@example.test', $subject, 'Here is the photo.', '<guest-photo@example.test>', [
            ['name' => 'photo.png', 'mime' => 'image/png', 'contents' => $png],
            ['name' => 'unsafe.pdf', 'mime' => 'application/pdf', 'contents' => '%PDF-not-accepted'],
        ]));

        $message = $ticket->fresh()->messages()->latest('id')->firstOrFail();
        $this->assertSame(1, count($message->attachments));
        $path = ltrim((string) parse_url($message->attachments[0], PHP_URL_PATH), '/');
        Storage::disk('r2')->assertExists($path);
    }

    public function test_inbound_guest_replies_strip_mail_client_quotes_and_signoffs(): void
    {
        $ticket = SupportTicket::create(['guest_name' => 'Guest', 'guest_email' => 'cleaner@example.test', 'category' => 'Contact', 'subject' => 'Cleaner']);
        $ticket->update(['reference' => 'SUP-00003']);
        $inbox = app(SupportInboxService::class);
        $headers = "References: <sup-{$ticket->reply_token}-1@nexflifestyle.com>";
        $replies = [
            ["Thanks for the response. Is this working?\nOn Thu, Nov 12, 2026 at 9:47 AM NEXF Lifestyle <noreply@nexflifestyle.com>\nwrote:\n> Earlier reply", 'Thanks for the response. Is this working?'],
            ["Looks good.\n________________________________________\nFrom: NEXF Lifestyle <noreply@nexflifestyle.com>\nSent: Thursday", 'Looks good.'],
            ["Hey----------------\nTo: guest@yandex.com (guest@yandex.com);\nSubject: Test", 'Hey'],
            ["Okay.\nSent with [Proton Mail](https://proton.me/mail/home) secure email.", 'Okay.'],
            ["Thank you.\n--\nSent from my iPhone", 'Thank you.'],
        ];

        foreach ($replies as $index => [$body, $expected]) {
            $id = "<cleaner-{$index}@example.test>";
            $this->assertTrue($inbox->ingest('cleaner@example.test', 'Re: Cleaner [SUP-00003]', $body, $id, [], $headers));
            $this->assertSame($expected, $ticket->messages()->where('inbound_message_id', $id)->value('body'));
        }

        $htmlToText = new \ReflectionMethod($inbox, 'htmlToText');
        $htmlToText->setAccessible(true);
        $this->assertSame("Hey\nThanks", $htmlToText->invoke($inbox, '<div>Hey</div><div>Thanks</div><blockquote><div>Earlier email</div></blockquote>'));
    }
}
