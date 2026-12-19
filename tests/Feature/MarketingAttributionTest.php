<?php

namespace Tests\Feature;

use App\Models\Admin;
use App\Models\Customer;
use App\Models\MarketingGroup;
use App\Models\Order;
use App\Models\OrderMarketingAttribution;
use App\Models\OrderMarketingDelivery;
use App\Models\PaymentMethod;
use App\Models\Product;
use App\Models\ProductCategory;
use App\Models\ProductLot;
use App\Models\Seller;
use App\Models\ShippingMethod;
use App\Services\MetaConversionsApiService;
use App\Services\TikTokEventsApiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class MarketingAttributionTest extends TestCase
{
    use RefreshDatabase;

    public function test_activity_log_records_token_changes_without_plaintext_or_ciphertext(): void
    {
        $admin = Admin::create(['name' => 'Owner', 'email' => 'pixel-audit@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;
        $input = ['name' => 'Pixel group', 'pixel_id' => '123456789', 'tiktok_pixel_id' => 'ABC123', 'is_active' => true, 'includes_house' => true, 'seller_ids' => []];
        $id = $this->withToken($token)->postJson('/api/admin/marketing-groups', [...$input, 'capi_access_token' => 'meta-secret-value', 'tiktok_access_token' => 'tiktok-secret-value'])->assertCreated()->json('id');
        $group = MarketingGroup::findOrFail($id);
        $ciphertexts = [$group->getRawOriginal('capi_access_token'), $group->getRawOriginal('tiktok_access_token')];
        $this->withToken($token)->postJson("/api/admin/marketing-groups/{$id}", [...$input, 'capi_access_token' => 'new-meta-secret', 'clear_tiktok_access_token' => true])->assertOk();

        $logs = \App\Models\AuditLog::where('subject_type', 'marketing_group')->where('subject_id', $id)->orderBy('id')->get();
        $this->assertCount(2, $logs);
        $encoded = $logs->toJson();
        foreach (['meta-secret-value', 'tiktok-secret-value', 'new-meta-secret', ...$ciphertexts, MarketingGroup::findOrFail($id)->getRawOriginal('capi_access_token')] as $secret) {
            $this->assertStringNotContainsString($secret, $encoded);
        }
        $changes = collect($logs->last()->changes)->keyBy('label');
        $this->assertSame(['label' => 'Conversions API token', 'from' => null, 'to' => 'Changed'], $changes['Conversions API token']);
        $this->assertSame(['label' => 'TikTok access token', 'from' => null, 'to' => 'Removed'], $changes['TikTok access token']);
    }

    public function test_checkout_freezes_a_house_group_purchase_from_saved_order_amounts(): void
    {
        $customer = Customer::create(['name' => 'Pixel buyer', 'email' => 'pixel@example.test', 'password' => 'password123']);
        $category = ProductCategory::create(['name' => 'Pixels', 'slug' => 'pixels']);
        $product = Product::create(['category_id' => $category->id, 'name' => 'Pixel product', 'slug' => 'pixel-product', 'product_type' => 'simple', 'status' => 'active', 'default_selling_price' => 100]);
        ProductLot::create(['product_id' => $product->id, 'lot_number' => 'PIXEL-1', 'buying_price' => 40, 'selling_price' => 100, 'quantity' => 2, 'quantity_remaining' => 2]);
        $payment = PaymentMethod::create(['name' => 'Cash on Delivery', 'code' => 'cod', 'is_active' => true]);
        $shipping = ShippingMethod::create(['name' => 'Outside Dhaka', 'code' => 'outside_dhaka', 'charge' => 20, 'currency' => 'BDT', 'is_active' => true]);
        $group = MarketingGroup::create(['name' => 'NEXF', 'pixel_id' => '1234567890', 'includes_house' => true, 'is_active' => true]);
        $token = $customer->createToken('test', ['customer:basic'])->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/customers/orders', [
            'items' => [['product_id' => $product->id, 'quantity' => 1]],
            'payment_method_id' => $payment->id, 'shipping_method_id' => $shipping->id,
            'shipping_name' => 'Pixel buyer', 'shipping_phone' => '01712345678', 'shipping_address' => 'Dhaka',
            'marketing' => ['consent' => true, 'event_ids' => [(string) $group->id => 'purchase-test-1'], 'ttp' => 'ttp-cookie', 'ttclid' => 'tiktok-click-id'],
        ])->assertCreated();

        $response->assertJsonPath('marketing_attributions.0.group_id', $group->id)
            ->assertJsonPath('marketing_attributions.0.event_id', 'purchase-test-1')
            ->assertJsonPath('marketing_attributions.0.value', 120)
            ->assertJsonPath('marketing_attributions.0.contents.0.id', (string) $product->id);
        $this->assertDatabaseHas('order_marketing_attributions', ['marketing_group_id' => $group->id, 'event_id' => 'purchase-test-1', 'value' => 120, 'status' => 'browser_only']);
        $this->assertSame('ttp-cookie', OrderMarketingAttribution::query()->where('event_id', 'purchase-test-1')->firstOrFail()->browser_context['ttp']);
        $this->assertSame('tiktok-click-id', OrderMarketingAttribution::query()->where('event_id', 'purchase-test-1')->firstOrFail()->browser_context['ttclid']);
    }

    public function test_ad_pixel_groups_accept_tiktok_google_and_a_main_store(): void
    {
        $admin = Admin::create(['name' => 'Owner', 'email' => 'pixels-owner@example.test', 'password' => 'password123', 'role' => 'super_admin', 'is_active' => true]);
        $seller = Seller::create(['seller_name' => 'Pixel store owner', 'store_name' => 'Pixel Store', 'store_slug' => 'pixel-store', 'email' => 'pixel-store@example.test', 'password' => 'password123', 'kyc_type' => 'nid', 'kyc_number' => '1', 'kyc_document_url' => 'https://example.test/id', 'product_category' => 'Clothing', 'status' => 'approved', 'is_active' => true]);
        $token = $admin->createToken('test', ['admin'])->plainTextToken;

        $this->withToken($token)->postJson('/api/admin/marketing-groups', [
            'name' => 'TikTok and Google', 'pixel_id' => null, 'tiktok_pixel_id' => 'C4ABCDEFGH1234567890', 'tiktok_access_token' => 'tiktok-secret',
            'google_ads_id' => 'AW-123456789', 'google_purchase_label' => 'purchase_label-1', 'main_seller_id' => $seller->id,
            'is_active' => true, 'includes_house' => false, 'seller_ids' => [$seller->id],
        ])->assertCreated()->assertJsonPath('pixel_id', null)->assertJsonPath('tiktok_pixel_id', 'C4ABCDEFGH1234567890')
            ->assertJsonPath('has_tiktok_access_token', true)->assertJsonPath('google_ads_id', 'AW-123456789')
            ->assertJsonPath('main_seller_id', $seller->id);

        $this->getJson('/api/marketing/pixels')->assertOk()->assertJsonPath('0.tiktok_pixel_id', 'C4ABCDEFGH1234567890')
            ->assertJsonPath('0.google_ads_id', 'AW-123456789')->assertJsonMissing(['tiktok_access_token']);

        $this->withToken($token)->postJson('/api/admin/marketing-groups', [
            'name' => 'No platform', 'pixel_id' => null, 'tiktok_pixel_id' => null, 'google_ads_id' => null, 'google_purchase_label' => null,
            'is_active' => true, 'includes_house' => true, 'seller_ids' => [],
        ])->assertUnprocessable()->assertJsonValidationErrors('pixel_id');
    }

    public function test_tiktok_events_api_uses_its_own_delivery_state_and_frozen_purchase_value(): void
    {
        $group = MarketingGroup::create(['name' => 'TikTok', 'tiktok_pixel_id' => 'C4ABCDEFGH1234567890', 'tiktok_access_token' => 'tiktok-secret', 'includes_house' => true, 'is_active' => true]);
        $order = Order::create(['order_number' => 'NEXF-TIKTOK', 'status' => 'pending', 'subtotal' => 100, 'total' => 120, 'shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_email' => 'buyer@example.test', 'shipping_address' => 'Dhaka']);
        $attribution = OrderMarketingAttribution::create([
            'order_id' => $order->id, 'marketing_group_id' => $group->id, 'marketing_group_name' => $group->name, 'pixel_id' => null,
            'event_id' => 'tiktok-event-1', 'value' => 120, 'currency' => 'BDT',
            'contents' => [['id' => '42', 'quantity' => 2, 'item_price' => 60]],
            'browser_context' => ['ttp' => 'ttp-cookie', 'ttclid' => 'click-id', 'event_source_url' => 'https://nexf.test/thanks', 'client_ip_address' => '127.0.0.1', 'client_user_agent' => 'Test browser'],
            'status' => 'pending', 'next_attempt_at' => now(),
        ]);
        OrderMarketingDelivery::create(['order_marketing_attribution_id' => $attribution->id, 'platform' => 'tiktok', 'status' => 'pending', 'next_attempt_at' => now()]);
        Http::fake(['https://business-api.tiktok.com/*' => Http::response(['code' => 0, 'message' => 'OK'])]);

        $this->assertSame(1, app(TikTokEventsApiService::class)->sendDue());

        Http::assertSent(fn ($request) => $request->url() === 'https://business-api.tiktok.com/open_api/v1.3/event/track/'
            && $request['event_source'] === 'web' && $request['event_source_id'] === 'C4ABCDEFGH1234567890'
            && $request['data'][0]['event'] === 'CompletePayment' && $request['data'][0]['event_id'] === 'tiktok-event-1'
            && $request['data'][0]['properties']['value'] === 120.0 && $request->hasHeader('Access-Token', 'tiktok-secret'));
        $this->assertDatabaseHas('order_marketing_deliveries', ['order_marketing_attribution_id' => $attribution->id, 'platform' => 'tiktok', 'status' => 'sent']);
        $this->assertDatabaseHas('order_marketing_attributions', ['id' => $attribution->id, 'status' => 'sent']);
    }

    public function test_meta_delivery_stays_independent_from_tiktok_delivery(): void
    {
        $group = MarketingGroup::create(['name' => 'Both', 'pixel_id' => '1234567890', 'capi_access_token' => 'meta-secret', 'tiktok_pixel_id' => 'C4ABCDEFGH1234567890', 'tiktok_access_token' => 'tiktok-secret', 'includes_house' => true, 'is_active' => true]);
        $order = Order::create(['order_number' => 'NEXF-META', 'status' => 'pending', 'subtotal' => 100, 'total' => 100, 'shipping_name' => 'Buyer', 'shipping_phone' => '01712345678', 'shipping_email' => 'buyer@example.test', 'shipping_address' => 'Dhaka']);
        $attribution = OrderMarketingAttribution::create(['order_id' => $order->id, 'marketing_group_id' => $group->id, 'marketing_group_name' => 'Both', 'pixel_id' => '1234567890', 'event_id' => 'both-event-1', 'value' => 100, 'currency' => 'BDT', 'contents' => [], 'status' => 'pending', 'next_attempt_at' => now()]);
        OrderMarketingDelivery::create(['order_marketing_attribution_id' => $attribution->id, 'platform' => 'meta', 'status' => 'pending', 'next_attempt_at' => now()]);
        OrderMarketingDelivery::create(['order_marketing_attribution_id' => $attribution->id, 'platform' => 'tiktok', 'status' => 'pending', 'next_attempt_at' => now()]);
        Http::fake(['https://graph.facebook.com/*' => Http::response(['events_received' => 1])]);

        $this->assertSame(1, app(MetaConversionsApiService::class)->sendDue());

        $this->assertDatabaseHas('order_marketing_deliveries', ['order_marketing_attribution_id' => $attribution->id, 'platform' => 'meta', 'status' => 'sent']);
        $this->assertDatabaseHas('order_marketing_deliveries', ['order_marketing_attribution_id' => $attribution->id, 'platform' => 'tiktok', 'status' => 'pending']);
        $this->assertDatabaseHas('order_marketing_attributions', ['id' => $attribution->id, 'status' => 'pending']);
    }
}
