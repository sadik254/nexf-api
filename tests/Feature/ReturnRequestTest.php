<?php

namespace Tests\Feature;

use App\Mail\NoticeMail;
use App\Models\Admin;
use App\Models\Customer;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\ReturnRequest;
use App\Models\Seller;
use App\Models\SupportTicket;
use App\Services\ReturnCompletionMailService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class ReturnRequestTest extends TestCase
{
    use RefreshDatabase;

    public function test_uncertain_order_starts_return_with_manual_refund_destination(): void
    {
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'return-default-manual@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'RETURN-DEFAULT-MANUAL', 'customer_id' => $customer->id, 'claimed_at' => now(), 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $item = OrderItem::create(['order_id' => $order->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'delivered']);
        $this->withToken($customer->createToken('test', ['customer:basic'])->plainTextToken)->postJson('/api/customers/return-requests', ['order_item_id' => $item->id, 'type' => 'refund', 'quantity' => 1, 'reason' => 'Damaged', 'refund_to' => 'balance'])->assertCreated()->assertJsonPath('refund_to', 'original');
    }

    public function test_refund_on_partial_parcel_is_not_blocked_by_another_not_received_parcel(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'zero-parcel-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'zero-parcel-buyer@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'ZERO-PARCEL', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'delivered', 'subtotal' => 600, 'total' => 600, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $partial = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'ZERO-PARCEL-1', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 300, 'shipping_charge' => 0, 'delivery_result' => 'partial', 'collected_amount' => 300]);
        \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'ZERO-PARCEL-2', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'cancelled', 'subtotal' => 300, 'shipping_charge' => 0, 'delivery_result' => 'not_received']);
        $item = OrderItem::create(['order_id' => $order->id, 'store_group_id' => $partial->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 300, 'unit_buying_price' => 0, 'line_subtotal' => 300, 'line_cost' => 0, 'line_profit' => 300, 'fulfillment_status' => 'delivered']);
        $return = ReturnRequest::create(['order_id' => $order->id, 'order_item_id' => $item->id, 'customer_id' => $customer->id, 'reference' => 'RET-ZERO-PARCEL', 'type' => 'refund', 'status' => 'received', 'quantity' => 1, 'reason' => 'Damaged', 'refund_to' => 'balance']);
        $this->withToken($admin->createToken('test', ['admin'])->plainTextToken)->postJson("/api/admin/return-requests/{$return->id}", ['status' => 'refunded', 'refund_amount' => 100])->assertOk();
    }

    public function test_uncertain_order_return_requires_manual_refund(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'uncertain-return-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'uncertain-return@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'UNCERTAIN-RETURN', 'customer_id' => $customer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $item = OrderItem::create(['order_id' => $order->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 0, 'line_subtotal' => 100, 'line_cost' => 0, 'line_profit' => 100, 'fulfillment_status' => 'delivered']);
        $return = \App\Models\ReturnRequest::create(['order_id' => $order->id, 'order_item_id' => $item->id, 'customer_id' => $customer->id, 'reference' => 'RET-UNCERTAIN', 'type' => 'refund', 'status' => 'received', 'quantity' => 1, 'reason' => 'Damaged', 'refund_to' => 'balance']);
        $url = "/api/admin/return-requests/{$return->id}";
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $this->withToken($token)->postJson($url, ['status' => 'refunded', 'refund_amount' => 100])->assertUnprocessable()->assertJsonValidationErrors('refund_to');
        $this->withToken($token)->postJson($url, ['status' => 'refunded', 'refund_amount' => 100, 'refund_to' => 'original', 'method' => 'bkash', 'number' => '01711000000', 'reference' => 'TX-2'])->assertOk()->assertJsonPath('refund_to', 'original')->assertJsonPath('refunded_method', 'bkash')->assertJsonPath('refunded_number', '01711000000')->assertJsonPath('refunded_reference', 'TX-2');
        $this->withToken($customer->createToken('test', ['customer:basic'])->plainTextToken)->getJson("/api/customers/return-requests/{$return->id}")->assertOk()->assertJsonMissingPath('refunded_method')->assertJsonMissingPath('refunded_number')->assertJsonMissingPath('refunded_reference');
        $this->assertDatabaseCount('customer_wallet_transactions', 0);
    }

    public function test_partial_order_returns_cannot_exceed_money_kept_after_an_order_refund(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'partial-return-admin@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'partial-return@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'PARTIAL-RETURN', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'refunded_amount' => 100, 'status' => 'delivered', 'subtotal' => 1000, 'total' => 1000, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $group = \App\Models\OrderStoreGroup::create(['order_id' => $order->id, 'number' => 'PARTIAL-RETURN-NEXF', 'store_name' => 'House', 'ships_by' => 'nexf', 'status' => 'delivered', 'subtotal' => 1000, 'shipping_charge' => 0, 'delivery_result' => 'partial', 'collected_amount' => 500]);
        $item = OrderItem::create(['order_id' => $order->id, 'store_group_id' => $group->id, 'product_name' => 'Item', 'quantity' => 1, 'unit_selling_price' => 1000, 'unit_buying_price' => 0, 'line_subtotal' => 1000, 'line_cost' => 0, 'line_profit' => 1000, 'fulfillment_status' => 'delivered']);
        $return = \App\Models\ReturnRequest::create(['order_id' => $order->id, 'order_item_id' => $item->id, 'customer_id' => $customer->id, 'reference' => 'RET-PARTIAL', 'type' => 'refund', 'status' => 'received', 'quantity' => 1, 'reason' => 'Damaged', 'refund_to' => 'original']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $url = "/api/admin/return-requests/{$return->id}";
        $this->withToken($token)->postJson($url, ['status' => 'refunded', 'refund_amount' => 401, 'method' => 'bkash', 'number' => '01711000000'])->assertUnprocessable()->assertJsonValidationErrors('refund_amount');
        $this->withToken($token)->postJson($url, ['status' => 'refunded', 'refund_amount' => 400, 'method' => 'bkash', 'number' => '01711000000'])->assertOk();
    }

    public function test_customer_seller_and_admin_return_workflow_is_scoped(): void
    {
        Mail::fake();
        $customer = Customer::create(['name' => 'Buyer', 'email' => 'return-buyer@example.test', 'password' => 'password123']);
        $other = Customer::create(['name' => 'Other', 'email' => 'return-other@example.test', 'password' => 'password123']);
        $seller = Seller::create(['seller_name' => 'Seller', 'email' => 'return-seller@example.test', 'store_name' => 'Store', 'store_slug' => 'return-store', 'kyc_type' => 'nid', 'kyc_number' => '1', 'kyc_document_url' => 'https://example.test/id', 'product_category' => 'Clothing', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $admin = Admin::create(['name' => 'Admin', 'email' => 'return-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $order = Order::create(['order_number' => 'RMA-1', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'delivered', 'payment_status' => 'paid', 'subtotal' => 200, 'total' => 200, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $item = OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'product_name' => 'Coat', 'product_thumbnail' => 'https://media.test/coat.jpg', 'variation_image' => 'https://media.test/coat-red.jpg', 'line_image' => 'https://media.test/coat-women.jpg', 'quantity' => 2, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 200, 'line_cost' => 100, 'line_profit' => 100, 'fulfillment_status' => 'delivered']);
        $customerToken = $customer->createToken('test', ['customer:basic'])->plainTextToken;
        $payload = ['order_item_id' => $item->id, 'type' => 'refund', 'quantity' => 1, 'reason' => 'Wrong size'];
        $id = $this->withToken($customerToken)->postJson('/api/customers/return-requests', $payload)->assertCreated()->assertJsonPath('status', 'requested')->json('id');
        $ticket = SupportTicket::create(['customer_id' => $customer->id, 'seller_id' => $seller->id, 'order_id' => $order->id, 'reference' => 'SUP-00001', 'category' => 'Order', 'subject' => 'Refund my coat', 'status' => 'open']);
        ReturnRequest::whereKey($id)->update(['support_ticket_id' => $ticket->id]);
        $this->withToken($customerToken)->postJson('/api/customers/return-requests', $payload)->assertUnprocessable();
        $this->withToken($other->createToken('test', ['customer:basic'])->plainTextToken)->getJson("/api/customers/return-requests/{$id}")->assertNotFound();
        $sellerToken = $seller->createToken('test', ['seller:basic'])->plainTextToken;
        $this->withToken($sellerToken)->getJson('/api/seller/return-requests')->assertOk()->assertJsonPath('total', 1)->assertJsonPath('data.0.item.variation_image', 'https://media.test/coat-red.jpg')->assertJsonPath('data.0.item.line_image', 'https://media.test/coat-women.jpg');
        $this->withToken($sellerToken)->postJson("/api/seller/return-requests/{$id}", ['status' => 'approved'])->assertOk()->assertJsonPath('status', 'approved');
        $this->withToken($sellerToken)->postJson("/api/seller/return-requests/{$id}", ['status' => 'received'])->assertOk()->assertJsonPath('status', 'received');
        $this->withToken($sellerToken)->postJson("/api/seller/return-requests/{$id}", ['status' => 'refunded', 'refund_amount' => 100, 'outcome_reference' => 'TX-1'])->assertOk()->assertJsonPath('status', 'refunded')->assertJsonPath('refunded_by.id', $seller->id)->assertJsonPath('refunded_by.role', 'seller');
        $this->withToken($customerToken)->getJson("/api/customers/return-requests/{$id}")->assertOk()->assertJsonMissingPath('refunded_by');
        $this->assertDatabaseHas('support_tickets', ['id' => $ticket->id, 'status' => 'resolved']);
        Mail::assertSent(NoticeMail::class, 1);
        $reference = ReturnRequest::findOrFail($id)->reference;
        Mail::assertSent(NoticeMail::class, function (NoticeMail $mail) use ($reference): bool {
            return $mail->subjectLine === "Your refund for {$reference} is done"
                && $mail->data['rows']['Amount'] === '৳100'
                && $mail->data['rows']['Refunded to'] === 'NEXF Balance'
                && $mail->data['footnote'] === 'Something not right? Reply on your support ticket SUP-00001 and it opens again.';
        });
    }

    public function test_exchange_completion_email_names_the_replacement_order(): void
    {
        Mail::fake();
        $customer = Customer::create(['name' => 'Exchange Buyer', 'email' => 'exchange-email@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'NEXF-00001', 'customer_id' => $customer->id, 'status' => 'delivered', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Exchange Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $item = OrderItem::create(['order_id' => $order->id, 'product_name' => 'Coat', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'fulfillment_status' => 'delivered']);
        $replacement = Order::create(['order_number' => 'EXC-00002', 'customer_id' => $customer->id, 'exchange_for' => '1', 'status' => 'delivered', 'subtotal' => 0, 'total' => 0, 'shipping_name' => 'Exchange Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $return = ReturnRequest::create(['order_id' => $order->id, 'order_item_id' => $item->id, 'customer_id' => $customer->id, 'reference' => 'RET-00002', 'type' => 'exchange', 'status' => 'exchanged', 'quantity' => 1, 'reason' => 'Size', 'exchange_order_id' => $replacement->id, 'completed_at' => now()]);

        app(ReturnCompletionMailService::class)->send($return);

        Mail::assertSent(NoticeMail::class, function (NoticeMail $mail): bool {
            return $mail->subjectLine === 'Your exchange RET-00002 is complete'
                && $mail->data['rows']['Replacement order'] === 'EXC-00002'
                && $mail->data['lines'][0] === "Your replacement EXC-00002 was delivered and we've received the original item.";
        });
    }

    public function test_completed_refund_creates_wallet_credit_and_withdrawal_is_reserved(): void
    {
        $customer = Customer::create(['name' => 'Wallet Buyer', 'email' => 'wallet@example.test', 'password' => 'password123']);
        $seller = Seller::create(['seller_name' => 'Wallet Seller', 'email' => 'wallet-seller@example.test', 'store_name' => 'Wallet Store', 'store_slug' => 'wallet-store', 'kyc_type' => 'nid', 'kyc_number' => '2', 'kyc_document_url' => 'https://example.test/id', 'product_category' => 'Clothing', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $admin = Admin::create(['name' => 'Wallet Admin', 'email' => 'wallet-admin@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $order = Order::create(['order_number' => 'WALLET-1', 'customer_id' => $customer->id, 'refund_ownership_verified' => true, 'status' => 'delivered', 'payment_status' => 'paid', 'payment_method_code' => 'bkash', 'paid_amount' => 100, 'payment_received_at' => now(), 'subtotal' => 100, 'total' => 100, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $item = OrderItem::create(['order_id' => $order->id, 'seller_id' => $seller->id, 'product_name' => 'Bag', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'fulfillment_status' => 'delivered']);
        $customerToken = $customer->createToken('test', ['customer:basic'])->plainTextToken;
        $returnId = $this->withToken($customerToken)->postJson('/api/customers/return-requests', ['order_item_id' => $item->id, 'type' => 'refund', 'quantity' => 1, 'reason' => 'Damaged'])->json('id');
        $sellerToken = $seller->createToken('test', ['seller:basic'])->plainTextToken;
        $this->withToken($sellerToken)->postJson("/api/seller/return-requests/{$returnId}", ['status' => 'approved'])->assertOk();
        $this->withToken($sellerToken)->postJson("/api/seller/return-requests/{$returnId}", ['status' => 'received'])->assertOk();
        $this->withToken($admin->createToken('orders', ['admin:orders'])->plainTextToken)->postJson("/api/admin/return-requests/{$returnId}", ['status' => 'refunded', 'refund_amount' => 100, 'outcome_reference' => 'REF-1'])->assertOk();
        $this->withToken($customerToken)->getJson('/api/customers/withdrawals')->assertOk()->assertJsonPath('balance', 100);
        $withdrawal = $this->withToken($customerToken)->postJson('/api/customers/withdrawals', ['amount' => 100, 'method' => 'bKash', 'account_details' => '01700000000'])->assertCreated()->json('id');
        $this->withToken($customerToken)->postJson('/api/customers/withdrawals', ['amount' => 1, 'method' => 'bKash', 'account_details' => '01700000000'])->assertUnprocessable();
        $this->withToken($admin->createToken('basic', ['admin:basic'])->plainTextToken)->postJson("/api/admin/withdrawals/{$withdrawal}", ['status' => 'rejected'])->assertOk();
        $this->withToken($customerToken)->getJson('/api/customers/withdrawals')->assertOk()->assertJsonPath('balance', 100);
    }

    public function test_batch_return_creates_one_persistent_reference_and_is_atomic(): void
    {
        $customer = Customer::create(['name' => 'Batch Buyer', 'email' => 'batch-return@example.test', 'password' => 'password123']);
        $order = Order::create(['order_number' => 'RMA-BATCH', 'customer_id' => $customer->id, 'status' => 'delivered', 'payment_status' => 'paid', 'subtotal' => 200, 'total' => 200, 'shipping_charge' => 0, 'shipping_name' => 'Buyer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka']);
        $items = collect(['Coat', 'Shirt'])->map(fn ($name) => OrderItem::create(['order_id' => $order->id, 'product_name' => $name, 'quantity' => 2, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 200, 'line_cost' => 100, 'line_profit' => 100, 'fulfillment_status' => 'delivered']));
        $ticket = SupportTicket::create(['customer_id' => $customer->id, 'order_id' => $order->id, 'category' => 'Order', 'subject' => 'Return this order', 'status' => 'open']);
        $token = $customer->createToken('test', ['customer:basic'])->plainTextToken;
        $payload = ['order_id' => $order->id, 'support_ticket_id' => $ticket->id, 'type' => 'refund', 'reason' => 'Damaged: stitching failed', 'refund_to' => 'balance', 'items' => $items->map(fn ($item) => ['order_item_id' => $item->id, 'quantity' => 1])->all()];
        $response = $this->withToken($token)->postJson('/api/customers/return-requests/batch', $payload)->assertCreated()->assertJsonCount(2, 'data');
        $this->assertMatchesRegularExpression('/^RET-\d{5}$/', $response->json('reference'));
        $this->assertSame(2, ReturnRequest::query()->where('support_ticket_id', $ticket->id)->count());
        $this->assertTrue(ReturnRequest::query()->whereNotNull('reference')->get()->every(fn (ReturnRequest $return) => preg_match('/^RET-\d{5}$/', $return->reference) === 1));
        $payload['items'][1]['quantity'] = 3;
        $this->withToken($token)->postJson('/api/customers/return-requests/batch', $payload)->assertUnprocessable();
        $this->assertSame(2, ReturnRequest::query()->count(), 'Failed batch must not create a partial request.');
    }
}
