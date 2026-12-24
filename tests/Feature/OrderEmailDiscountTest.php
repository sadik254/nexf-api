<?php

namespace Tests\Feature;

use App\Mail\OrderNotificationMail;
use App\Models\Coupon;
use App\Models\CouponRedemption;
use App\Models\Order;
use App\Models\OrderStoreGroup;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OrderEmailDiscountTest extends TestCase
{
    use RefreshDatabase;

    private function order(float $discount, ?string $code): Order
    {
        return Order::create([
            'order_number' => 'EMAIL-DISCOUNT', 'status' => 'pending', 'payment_status' => 'unpaid',
            'subtotal' => 500, 'discount_total' => $discount, 'coupon_code' => $code, 'total' => 500 - $discount,
            'shipping_name' => 'Customer', 'shipping_phone' => '01700000000', 'shipping_address' => 'Dhaka',
        ]);
    }

    private function redeem(Order $order, string $code, ?string $name, bool $automatic, float $amount, string $kind = 'order'): void
    {
        $coupon = Coupon::create(['code' => $code, 'name' => $name, 'is_automatic' => $automatic, 'is_active' => true, 'discount_type' => 'fixed', 'discount_value' => $amount, 'discount_kind' => $kind]);
        CouponRedemption::create(['coupon_id' => $coupon->id, 'order_id' => $order->id, 'coupon_code' => $code, 'coupon_name' => $name, 'is_automatic' => $automatic, 'order_subtotal' => 500, 'discount_amount' => $amount]);
    }

    private function html(Order $order, string $audience = 'customer'): string
    {
        return (new OrderNotificationMail($order->fresh(), 'Order received', 'Thanks.', $audience))->render();
    }

    public function test_automatic_discount_shows_its_name_and_never_its_code(): void
    {
        $order = $this->order(50, 'AUTO-ABC');
        $this->redeem($order, 'AUTO-ABC', 'Winter offer', true, 50);
        OrderStoreGroup::create(['order_id' => $order->id, 'store_name' => 'NEXF', 'subtotal' => 500, 'discount_share' => 50, 'shipping_charge' => 0]);
        foreach (['customer', 'seller'] as $audience) {
            $html = $this->html($order, $audience);
            $this->assertStringContainsString('Winter offer', $html);
            $this->assertStringNotContainsString('AUTO-ABC', $html);
        }
    }

    public function test_each_discount_gets_its_own_line_and_free_delivery_none(): void
    {
        $order = $this->order(100, 'NEW50');
        $this->redeem($order, 'NEW50', 'Welcome', false, 50);
        $this->redeem($order, 'AUTO-SHIP', 'Free delivery', true, 80, 'shipping');
        $this->redeem($order, 'AUTO-ABC', 'Winter offer', true, 30);
        $this->assertSame([
            ['label' => 'Coupon (NEW50)', 'amount' => 50.0],
            ['label' => 'Winter offer', 'amount' => 30.0],
            ['label' => 'Discount', 'amount' => 20.0],
        ], $order->fresh()->discountLines());
        $this->assertStringNotContainsString('AUTO-', $this->html($order));
    }

    public function test_unnamed_or_unresolved_automatic_discount_never_exposes_its_code(): void
    {
        $order = $this->order(50, 'AUTO-ABC');
        $this->redeem($order, 'AUTO-ABC', null, true, 50);
        $this->assertSame([['label' => 'Discount', 'amount' => 50.0]], $order->fresh()->discountLines());
        $this->assertStringNotContainsString('AUTO-ABC', $this->html($order));
        $order->couponRedemptions()->delete();
        $this->assertStringNotContainsString('AUTO-ABC', $this->html($order));
    }

    public function test_older_order_without_redemptions_keeps_its_typed_code(): void
    {
        $this->assertStringContainsString('Coupon (OLD10)', $this->html($this->order(10, 'OLD10')));
    }
}
