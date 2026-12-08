<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\HomepageNotice;
use App\Models\Seller;
use App\Models\Store;
use App\Models\SellerStaff;
use App\Models\SizeChart;
use App\Models\Order;
use App\Models\OrderItem;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductVariation;
use App\Services\AuditLogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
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

    public function test_created_records_keep_a_label_and_readable_initial_changes(): void
    {
        $admin = Admin::create(['name' => 'Creator', 'email' => 'activity-create@example.test', 'password' => 'password123', 'role' => 'admin']);
        $category = ProductCategory::create(['name' => 'Create category', 'slug' => 'create-category']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;

        $this->withToken($token)->postJson('/api/admin/products', [
            'category_id' => $category->id, 'name' => 'Created activity product', 'product_type' => 'simple', 'status' => 'draft',
        ])->assertCreated();

        $entry = AuditLog::query()->latest('id')->firstOrFail();
        $this->assertSame('product.created', $entry->action);
        $this->assertSame('Created activity product', $entry->subject_label);
        $this->assertContains(['label' => 'Name', 'from' => null, 'to' => 'Created activity product'], $entry->changes);
    }

    public function test_nested_product_routes_log_the_innermost_record(): void
    {
        $admin = Admin::create(['name' => 'Super', 'email' => 'nested-activity@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $seller = Seller::create(['seller_name' => 'Nested owner', 'email' => 'nested-owner@example.test', 'store_name' => 'Nested Store', 'store_slug' => 'nested-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $category = ProductCategory::create(['name' => 'Nested category', 'slug' => 'nested-category']);
        $product = Product::create(['seller_id' => $seller->id, 'category_id' => $category->id, 'name' => 'Cotton Panjabi', 'slug' => 'cotton-panjabi', 'product_type' => 'variable', 'status' => 'draft']);
        $variation = ProductVariation::create(['product_id' => $product->id, 'attributes' => ['Size' => 'XL', 'Color' => 'Blue'], 'sku' => 'OLD-SKU', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;

        $this->withToken($token)->postJson("/api/admin/sellers/{$seller->id}/products/{$product->id}", ['name' => 'Updated Panjabi'])->assertOk();
        $productEntry = AuditLog::latest('id')->firstOrFail();
        $this->assertSame('product', $productEntry->subject_type);
        $this->assertSame('Updated Panjabi', $productEntry->subject_label);
        $this->assertContains(['label' => 'Name', 'from' => 'Cotton Panjabi', 'to' => 'Updated Panjabi'], $productEntry->changes);

        $this->withToken($token)->postJson("/api/admin/products/{$product->id}/variations/{$variation->id}", ['sku' => 'NEW-SKU'])->assertOk();
        $variationEntry = AuditLog::latest('id')->firstOrFail();
        $this->assertSame('product_variation', $variationEntry->subject_type);
        $this->assertSame('Updated Panjabi - XL / Blue', $variationEntry->subject_label);
        $this->assertContains(['label' => 'Sku', 'from' => 'OLD-SKU', 'to' => 'NEW-SKU'], $variationEntry->changes);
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

    public function test_item_status_activity_is_named_and_no_op_writes_are_not_logged(): void
    {
        $admin = Admin::create(['name' => 'Activity admin', 'email' => 'item-activity@example.test', 'password' => 'password123', 'role' => 'admin']);
        $order = Order::create(['order_number' => 'NEXF-ITEM-1', 'status' => 'pending', 'payment_status' => 'unpaid', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka']);
        $item = OrderItem::create(['order_id' => $order->id, 'product_name' => 'Tee', 'quantity' => 1, 'unit_selling_price' => 100, 'unit_buying_price' => 50, 'line_subtotal' => 100, 'line_cost' => 50, 'line_profit' => 50, 'fulfillment_status' => 'packed', 'variation_labels' => [['group' => 'Size', 'value' => 'M']]]);
        $before = $item->getAttributes();
        $item->update(['fulfillment_status' => 'shipped']);
        $request = Request::create("/api/admin/orders/{$order->id}/items/{$item->id}/fulfillment", 'POST', ['status' => 'shipped']);
        $request->setUserResolver(fn () => $admin);
        app(AuditLogService::class)->recordAutomatic($request, $item, $before);

        $this->assertDatabaseHas('audit_logs', ['action' => 'order_item.status_changed', 'summary' => "Changed an item's status on NEXF-ITEM-1"]);
        $this->assertSame('Tee (M): Status', AuditLog::latest('id')->firstOrFail()->changes[0]['label']);
        $count = AuditLog::count();
        app(AuditLogService::class)->recordAutomatic($request, $item, $item->getAttributes());
        $this->assertSame($count, AuditLog::count());
    }

    public function test_old_rows_hydrate_a_non_empty_actor_with_a_normalized_key(): void
    {
        $admin = Admin::create(['name' => 'Old log admin', 'email' => 'old-log-admin@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        AuditLog::create(['actor_type' => Admin::class, 'actor_id' => $admin->id, 'action' => 'POST api/admin/orders/38', 'created_at' => now()]);
        AuditLog::create(['actor_type' => Admin::class, 'actor_id' => 99999, 'action' => 'POST api/admin/orders/39', 'created_at' => now()->subSecond()]);

        $this->withToken($token)->getJson('/api/admin/activity-log')->assertOk()
            ->assertJsonPath('entries.data.0.actor.key', "admin:{$admin->id}")
            ->assertJsonPath('entries.data.0.actor.name', 'Old log admin')
            ->assertJsonPath('entries.data.0.actor.role', 'superadmin')
            ->assertJsonPath('entries.data.1.actor.name', 'Deleted account');
        $this->withToken($token)->getJson('/api/admin/activity-log?role=superadmin')->assertOk()
            ->assertJsonCount(1, 'entries.data')->assertJsonPath('entries.data.0.actor.name', 'Old log admin');
    }

    public function test_activity_entries_and_people_use_an_existing_login_current_name(): void
    {
        $viewer = Admin::create(['name' => 'Viewer', 'email' => 'activity-name-viewer@example.test', 'password' => 'password123', 'role' => 'admin']);
        $renamedAdmin = Admin::create(['name' => 'Siddiq Arman', 'email' => 'activity-name-admin@example.test', 'password' => 'password123', 'role' => 'admin']);
        $seller = Seller::create(['seller_name' => 'Owner', 'email' => 'activity-name-owner@example.test', 'store_name' => 'Name Store', 'store_slug' => 'name-store', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $renamedStaff = SellerStaff::create(['seller_id' => $seller->id, 'name' => 'Rafi Ahmed', 'email' => 'activity-name-staff@example.test', 'password' => 'password123', 'status' => 'active']);
        $adminEntry = AuditLog::create(['actor_type' => 'admin', 'actor_id' => $renamedAdmin->id, 'actor_name' => 'Arman', 'actor_role' => 'admin', 'action' => 'product.updated', 'created_at' => now()]);
        $staffEntry = AuditLog::create(['actor_type' => 'seller_staff', 'actor_id' => $renamedStaff->id, 'actor_name' => 'Rafi', 'actor_role' => 'seller_staff', 'store_id' => $seller->id, 'action' => 'product.updated', 'created_at' => now()->subSecond()]);

        $token = $viewer->createToken('test', ['admin'])->plainTextToken;
        $response = $this->withToken($token)->getJson('/api/admin/activity-log')->assertOk()->json();
        $entries = collect($response['entries']['data'])->keyBy('id');
        $people = collect($response['people'])->keyBy('key');
        $this->assertSame('Siddiq Arman', $entries[$adminEntry->id]['actor']['name']);
        $this->assertSame('Rafi Ahmed', $entries[$staffEntry->id]['actor']['name']);
        $this->assertSame('Siddiq Arman', $people["admin:{$renamedAdmin->id}"]['name']);
        $this->assertSame('Rafi Ahmed', $people["seller_staff:{$renamedStaff->id}"]['name']);
    }

    public function test_activity_changes_are_always_returned_as_a_list_or_null(): void
    {
        $admin = Admin::create(['name' => 'Changes admin', 'email' => 'changes-admin@example.test', 'password' => 'password123', 'role' => 'admin']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $bad = AuditLog::create(['actor_type' => 'admin', 'actor_id' => $admin->id, 'actor_name' => $admin->name, 'actor_role' => 'admin', 'action' => 'roles.updated', 'changes' => ['roles' => [['id' => 'admin']]], 'created_at' => now()]);
        $gapped = AuditLog::create(['actor_type' => 'admin', 'actor_id' => $admin->id, 'actor_name' => $admin->name, 'actor_role' => 'admin', 'action' => 'product.updated', 'changes' => [2 => ['label' => 'Status', 'from' => 'Draft', 'to' => 'Active']], 'created_at' => now()->subSecond()]);

        $entries = collect($this->withToken($token)->getJson('/api/admin/activity-log')->assertOk()->json('entries.data'))->keyBy('id');
        $this->assertNull($entries[$bad->id]['changes']);
        $this->assertSame([['label' => 'Status', 'from' => 'Draft', 'to' => 'Active']], $entries[$gapped->id]['changes']);
    }

    public function test_product_brand_and_size_chart_changes_use_related_names(): void
    {
        $admin = Admin::create(['name' => 'Catalog editor', 'email' => 'activity-product-relations@example.test', 'password' => 'password123', 'role' => 'admin']);
        $category = ProductCategory::create(['name' => 'Tops', 'slug' => 'activity-tops']);
        $brand = Brand::create(['name' => 'NEXF Essentials', 'slug' => 'nexf-essentials']);
        $chart = SizeChart::create(['name' => "Men's tops", 'url' => 'https://example.test/mens-tops.png']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Activity tee', 'slug' => 'activity-tee', 'product_type' => 'simple', 'status' => 'draft']);
        $before = $product->fresh()->getAttributes();
        $product->update(['brand_id' => $brand->id, 'size_chart_id' => $chart->id]);
        $request = Request::create("/api/admin/products/{$product->id}", 'POST', ['brand_id' => $brand->id, 'size_chart_id' => $chart->id]);
        $request->setUserResolver(fn () => $admin);

        app(AuditLogService::class)->recordAutomatic($request, $product, $before);

        $changes = AuditLog::latest('id')->firstOrFail()->changes;
        $this->assertContains(['label' => 'Brand', 'from' => null, 'to' => 'NEXF Essentials'], $changes);
        $this->assertContains(['label' => 'Size chart', 'from' => null, 'to' => "Men's tops"], $changes);
    }

    public function test_stock_count_activity_names_each_variation_with_its_label(): void
    {
        $admin = Admin::create(['name' => 'Inventory editor', 'email' => 'activity-stock-counts@example.test', 'password' => 'password123', 'role' => 'admin']);
        $category = ProductCategory::create(['name' => 'Polos', 'slug' => 'activity-polos']);
        $product = Product::create([
            'category_id' => $category->id, 'name' => 'Premium Polo', 'slug' => 'activity-polo', 'product_type' => 'variable', 'status' => 'active',
            'option_groups' => [['key' => 'vg-size', 'label' => 'Size', 'display_type' => 'button', 'values' => [['value' => 'vv-6', 'label' => 'M']]]],
        ]);
        $variation = ProductVariation::create(['product_id' => $product->id, 'attributes' => ['vg-size' => 'vv-6'], 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;

        $this->withToken($token)->postJson('/api/admin/inventory/counts', [
            'items' => [['product_id' => $product->id, 'variation_id' => $variation->id, 'available_quantity' => 20]],
            'reason' => 'count_correction',
        ])->assertOk();

        $entry = AuditLog::query()->where('path', 'api/admin/inventory/counts')->latest('id')->firstOrFail();
        $this->assertContains(['label' => 'Stock counts', 'from' => 'Premium Polo (M) — 0 in stock', 'to' => 'Premium Polo (M) — 20 in stock'], $entry->changes);
        $this->assertStringNotContainsString('vv-6', json_encode($entry->changes));
    }

    public function test_role_activity_keeps_full_permission_lists(): void
    {
        $admin = Admin::create(['name' => 'Permissions editor', 'email' => 'activity-role-length@example.test', 'password' => 'password123', 'role' => 'super_admin']);
        $old = 'admin — '.implode(', ', array_fill(0, 40, 'orders.view'));
        $new = 'admin — '.implode(', ', array_fill(0, 40, 'orders.manage'));
        $request = Request::create('/api/admin/roles', 'POST');
        $request->setUserResolver(fn () => $admin);

        app(AuditLogService::class)->recordSettings($request, 'Roles', ['id:admin' => $old], ['id:admin' => $new], 'roles.updated');

        $change = AuditLog::latest('id')->firstOrFail()->changes[0];
        $this->assertSame('Roles', $change['label']);
        $this->assertSame($old, $change['from']);
        $this->assertSame($new, $change['to']);
        $this->assertGreaterThan(200, mb_strlen($change['to']));
    }

    public function test_activity_entries_name_the_store_where_the_change_landed(): void
    {
        Store::create(['setup_key' => Store::PRIMARY_KEY, 'name' => 'Saved House Store']);
        $admin = Admin::create(['name' => 'Owner', 'email' => 'activity-where@example.test', 'password' => 'password123', 'role' => 'admin']);
        $seller = Seller::create(['seller_name' => 'Acme owner', 'email' => 'activity-acme@example.test', 'store_name' => 'Acme Fashion', 'store_slug' => 'acme-fashion', 'status' => 'approved', 'is_active' => true, 'password' => 'password123']);
        $category = ProductCategory::create(['name' => 'Activity locations', 'slug' => 'activity-locations']);
        $houseProduct = Product::create(['category_id' => $category->id, 'name' => 'House item', 'slug' => 'activity-house-item', 'product_type' => 'simple', 'status' => 'active']);
        $storeEntry = AuditLog::create(['actor_type' => 'admin', 'actor_id' => $admin->id, 'actor_name' => $admin->name, 'actor_role' => 'admin', 'store_id' => $seller->id, 'store_name' => 'Stale name', 'area' => 'products', 'action' => 'product.updated', 'summary' => 'Edited Acme item', 'created_at' => now()]);
        $houseEntry = AuditLog::create(['actor_type' => 'admin', 'actor_id' => $admin->id, 'actor_name' => $admin->name, 'actor_role' => 'admin', 'area' => 'products', 'action' => 'product.updated', 'summary' => 'Edited house item', 'subject_type' => 'product', 'subject_id' => $houseProduct->id, 'created_at' => now()->subSecond()]);
        $siteEntry = AuditLog::create(['actor_type' => 'admin', 'actor_id' => $admin->id, 'actor_name' => $admin->name, 'actor_role' => 'admin', 'area' => 'settings', 'action' => 'homepage_notice.updated', 'summary' => 'Edited notice', 'created_at' => now()->subSeconds(2)]);

        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $entries = collect($this->withToken($token)->getJson('/api/admin/activity-log')->assertOk()->json('entries.data'))->keyBy('id');
        $this->assertSame(['id' => $seller->id, 'name' => 'Acme Fashion'], $entries[$storeEntry->id]['store']);
        $this->assertSame(['id' => null, 'name' => 'Saved House Store', 'house' => true], $entries[$houseEntry->id]['store']);
        $this->assertNull($entries[$siteEntry->id]['store']);
    }

    public function test_settings_save_records_path_and_readable_before_after_values(): void
    {
        $admin = Admin::create(['name' => 'Rewards editor', 'email' => 'activity-settings@example.test', 'password' => 'password123', 'role' => 'admin']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $payload = ['cashback_enabled' => true, 'cashback_percent' => 2, 'cashback_min_order' => 100, 'cashback_max_amount' => 50, 'review_enabled' => true, 'review_amount' => 20, 'referral_enabled' => true, 'referral_amount' => 30];
        $this->withToken($token)->postJson('/api/admin/wallet-rewards', $payload)->assertOk();
        $payload['cashback_percent'] = 3;
        $this->withToken($token)->postJson('/api/admin/wallet-rewards', $payload)->assertOk();

        $entry = AuditLog::query()->where('path', 'api/admin/wallet-rewards')->latest('id')->firstOrFail();
        $this->assertSame('settings.updated', $entry->action);
        $this->assertContains(['label' => 'Wallet rewards · Cashback Percent', 'from' => '2', 'to' => '3'], $entry->changes);
        $this->withToken($token)->getJson('/api/admin/activity-log')->assertOk()->assertJsonPath('entries.data.0.path', 'api/admin/wallet-rewards');
    }

    public function test_notice_reorder_records_a_readable_order_change(): void
    {
        $admin = Admin::create(['name' => 'Homepage editor', 'email' => 'activity-notices@example.test', 'password' => 'password123', 'role' => 'admin']);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $first = HomepageNotice::create(['text' => 'First notice', 'enabled' => true, 'sort_order' => 0]);
        $second = HomepageNotice::create(['text' => 'Second notice', 'enabled' => true, 'sort_order' => 1]);

        $this->withToken($token)->postJson('/api/admin/homepage/notices/reorder', ['ids' => [$second->id, $first->id]])->assertOk();

        $entry = AuditLog::query()->where('path', 'api/admin/homepage/notices/reorder')->latest('id')->firstOrFail();
        $this->assertSame('Changed Homepage notices', $entry->summary);
        $this->assertContains(['label' => 'Order', 'from' => 'First notice, Second notice', 'to' => 'Second notice, First notice'], $entry->changes);
    }
}
