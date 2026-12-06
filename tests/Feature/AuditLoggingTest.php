<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Order;
use App\Models\PartnerPayoutAccount;
use App\Models\PartnerWithdrawal;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\HomepageNotice;
use App\Models\Seller;
use App\Models\Store;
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
        Store::create(['setup_key' => Store::PRIMARY_KEY, 'name' => 'Saved House Store']);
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
        $this->assertSame(['label' => 'Store', 'from' => 'Saved House Store', 'to' => 'Readable Store'], $changes[0]);
        $this->assertSame(['label' => 'Gallery', 'from' => null, 'to' => 'Added https://media.example.test/photo.jpg'], $changes[1]);
    }

    public function test_settings_lists_describe_additions_removals_and_reordering(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'audit-lists@example.test', 'password' => 'password123', 'role' => 'admin']);
        $request = Request::create('/api/admin/homepage/notices/reorder', 'POST');
        $request->setUserResolver(fn () => $admin);

        app(AuditLogService::class)->recordSettings($request, 'Homepage notices', [
            'id:1' => 'Winter sale',
            'id:2' => 'Free delivery',
        ], [
            'id:2' => 'Free delivery',
            'id:1' => 'Winter sale',
            'id:3' => 'New arrivals',
        ]);

        $entry = AuditLog::latest('id')->firstOrFail();
        $this->assertSame('Changed Homepage notices', $entry->summary);
        $this->assertSame('api/admin/homepage/notices/reorder', $entry->path);
        $this->assertContains(['label' => 'Homepage notices', 'from' => null, 'to' => 'Added New arrivals'], $entry->changes);
        $this->assertContains(['label' => 'Order', 'from' => 'Winter sale, Free delivery', 'to' => 'Free delivery, Winter sale, New arrivals'], $entry->changes);
    }

    public function test_structured_product_values_are_never_logged_as_raw_json(): void
    {
        $admin = Admin::create(['name' => 'Admin', 'email' => 'audit-structured@example.test', 'password' => 'password123', 'role' => 'admin']);
        $category = ProductCategory::create(['name' => 'Clothing', 'slug' => 'audit-clothing']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Shirt', 'slug' => 'audit-shirt', 'product_type' => 'variable', 'status' => 'active', 'gallery' => ['M']]);
        $before = $product->getAttributes();
        $product->update(['gallery' => ['M', 'Black']]);
        $request = Request::create("/api/admin/products/{$product->id}", 'POST');
        $request->setUserResolver(fn () => $admin);

        app(AuditLogService::class)->recordAutomatic($request, $product, $before);

        $changes = AuditLog::latest('id')->firstOrFail()->changes;
        $this->assertContains(['label' => 'Gallery', 'from' => null, 'to' => 'Added Black'], $changes);
        $this->assertSame('Added Black', $changes[0]['to']);
    }

    public function test_unclassified_self_service_calls_do_not_create_empty_activity_entries(): void
    {
        $admin = Admin::create(['name' => 'No-op admin', 'email' => 'audit-no-op@example.test', 'password' => 'password123', 'role' => 'admin']);
        $request = Request::create('/api/admin/notifications/read-all', 'POST');
        $request->setUserResolver(fn () => $admin);

        app(AuditLogService::class)->recordAutomatic($request, null, []);

        $this->assertSame(0, AuditLog::count());
    }

    public function test_models_without_a_name_field_keep_a_fallback_activity_label(): void
    {
        $admin = Admin::create(['name' => 'Label admin', 'email' => 'audit-label@example.test', 'password' => 'password123', 'role' => 'admin']);
        $notice = HomepageNotice::create(['text' => str_repeat('A', 80), 'enabled' => true]);
        $request = Request::create("/api/admin/homepage/notices/{$notice->id}", 'POST');
        $request->setUserResolver(fn () => $admin);
        $before = $notice->getAttributes();
        $notice->update(['enabled' => false]);

        app(AuditLogService::class)->recordAutomatic($request, $notice, $before);

        $this->assertSame(str_repeat('A', 59).'…', AuditLog::latest('id')->firstOrFail()->subject_label);
    }
}
