<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\PartnerPayoutAccount;
use App\Models\PartnerWithdrawal;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\Seller;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class AuditLoggingTest extends TestCase
{
    use RefreshDatabase;

    public function test_audits_payment_confirmation_partner_payouts_and_owner_staff_changes_by_permission(): void
    {
        Mail::fake();
        $admin = Admin::create(['name' => 'Admin', 'email' => 'audit-admin@example.test', 'password' => 'password123', 'role' => 'admin', 'is_active' => true]);
        $adminToken = $admin->createToken('test', ['admin'])->plainTextToken;
        $order = Order::create(['order_number' => 'AUDIT-PAYMENT', 'status' => 'pending', 'payment_status' => 'unpaid', 'payment_method_code' => 'bkash', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka']);

        $this->withToken($adminToken)->postJson("/api/admin/orders/{$order->id}", ['paid_amount' => 100])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'action' => 'payment.confirmed']);
        $this->assertDatabaseHas('audit_logs', ['summary' => 'Confirmed bKash payment on AUDIT-PAYMENT']);

        $seller = Seller::create(['seller_name' => 'Payout owner', 'email' => 'audit-seller@example.test', 'store_name' => 'Audit Store', 'store_slug' => 'audit-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $account = PartnerPayoutAccount::create(['seller_id' => $seller->id, 'provider' => 'bkash', 'account' => '01700000000', 'is_selected' => true]);
        $withdrawal = PartnerWithdrawal::create(['seller_id' => $seller->id, 'partner_payout_account_id' => $account->id, 'amount' => 500, 'reference' => 'PAY-00001']);
        $this->withToken($adminToken)->postJson("/api/admin/partner-withdrawals/{$withdrawal->id}", ['status' => 'paid', 'transaction_id' => 'AUDIT-TXN'])->assertOk();
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $admin->id, 'subject_id' => $withdrawal->id]);

        $sellerToken = $seller->createToken('test', ['seller'])->plainTextToken;
        $this->withToken($sellerToken)->postJson('/api/seller/staff', ['name' => 'Worker', 'email' => 'audit-worker@example.test'])->assertCreated();
        $this->assertDatabaseHas('audit_logs', ['actor_id' => $seller->id, 'subject_label' => 'Worker']);
        $this->assertSame(3, AuditLog::count());
    }

    public function test_activity_changes_use_related_names_and_summarize_json(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'audit-names@example.test', 'password' => 'password123', 'role' => 'admin']);
        $seller = Seller::create(['seller_name' => 'Store owner', 'email' => 'audit-store@example.test', 'store_name' => 'Readable Store', 'store_slug' => 'readable-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $category = ProductCategory::create(['name' => 'Category', 'slug' => 'audit-category']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Audit product', 'slug' => 'audit-product', 'product_type' => 'simple', 'status' => 'active', 'default_selling_price' => 100]);
        $product = $product->fresh();
        $before = $product->getAttributes();
        $product->update(['seller_id' => $seller->id, 'gallery' => ['https://media.example.test/photo.jpg']]);
        $request = Request::create("/api/admin/products/{$product->id}", 'POST');
        $request->setUserResolver(fn () => $admin);

        app(AuditLogService::class)->recordAutomatic($request, $product, $before);

        $changes = AuditLog::latest('id')->firstOrFail()->changes;
        $this->assertSame(['label' => 'Store', 'from' => 'NEXF Lifestyle', 'to' => 'Readable Store'], $changes[0]);
        $this->assertSame(['label' => 'Gallery', 'from' => null, 'to' => 'https://media.example.test/photo.jpg'], $changes[1]);
    }
}
