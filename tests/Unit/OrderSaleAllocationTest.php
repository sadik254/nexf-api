<?php

namespace Tests\Unit;

use App\Models\Order;
use App\Models\OrderItem;
use App\Models\OrderStoreGroup;
use App\Services\OrderSaleAllocationService;
use Tests\TestCase;

class OrderSaleAllocationTest extends TestCase
{
    public function test_unaffected_parcel_keeps_original_item_price_when_another_is_not_received(): void
    {
        $order = new Order(['total' => 1800]);
        $delivered = new OrderStoreGroup(['subtotal' => 1000, 'discount_share' => 100, 'shipping_charge' => 0, 'status' => 'delivered']); $delivered->id = 1;
        $failed = new OrderStoreGroup(['subtotal' => 1000, 'discount_share' => 100, 'shipping_charge' => 0, 'status' => 'cancelled', 'delivery_result' => 'not_received']); $failed->id = 2;
        $item = new OrderItem(['line_subtotal' => 1000, 'fulfillment_status' => 'delivered']); $item->id = 1;
        $delivered->setRelation('items', collect([$item])); $failed->setRelation('items', collect());
        $order->setRelation('storeGroups', collect([$delivered, $failed]));
        $allocation = app(OrderSaleAllocationService::class)->allocate($order);
        $this->assertSame(100000, $allocation['items'][1]);
        $this->assertSame(90000, $allocation['total']);
    }
    public function test_partial_sale_is_allocated_proportionally_and_preserves_paisa(): void
    {
        $order = new Order(['total' => 1000, 'refunded_amount' => 100]);
        $group = new OrderStoreGroup(['subtotal' => 900, 'shipping_charge' => 100, 'delivery_result' => 'partial', 'collected_amount' => 700]);
        $group->id = 4;
        $first = new OrderItem(['line_subtotal' => 300, 'fulfillment_status' => 'delivered']); $first->id = 1;
        $second = new OrderItem(['line_subtotal' => 600, 'fulfillment_status' => 'delivered']); $second->id = 2;
        $group->setRelation('items', collect([$first, $second]));
        $order->setRelation('storeGroups', collect([$group]));
        $allocation = app(OrderSaleAllocationService::class)->allocate($order);
        $this->assertSame([1 => 16667, 2 => 33333], $allocation['items']);
        $this->assertSame(10000, $allocation['shipping'][4]);
        $this->assertFalse($allocation['unknown']);
        $group->collected_amount = null;
        $allocation = app(OrderSaleAllocationService::class)->allocate($order);
        $this->assertTrue($allocation['unknown']);
        $this->assertSame(0, array_sum($allocation['items']));
    }

    public function test_refund_affects_partial_parcel_and_unknown_does_not_hold_delivered_parcel(): void
    {
        $order = new Order(['total' => 1000, 'refunded_amount' => 100]);
        $partial = new OrderStoreGroup(['subtotal' => 400, 'shipping_charge' => 0, 'delivery_result' => 'partial', 'collected_amount' => 400]); $partial->id = 1;
        $regular = new OrderStoreGroup(['subtotal' => 600, 'shipping_charge' => 0]); $regular->id = 2;
        $first = new OrderItem(['line_subtotal' => 400, 'fulfillment_status' => 'delivered']); $first->id = 1;
        $second = new OrderItem(['line_subtotal' => 600, 'fulfillment_status' => 'delivered']); $second->id = 2;
        $partial->setRelation('items', collect([$first]));
        $regular->setRelation('items', collect([$second]));
        $order->setRelation('storeGroups', collect([$partial, $regular]));
        $allocation = app(OrderSaleAllocationService::class)->allocate($order);
        $this->assertSame([1 => 30000, 2 => 60000], $allocation['items']);
        $partial->collected_amount = null;
        $allocation = app(OrderSaleAllocationService::class)->allocate($order);
        $this->assertTrue($allocation['unknown']);
        $this->assertSame([1 => 0, 2 => 60000], $allocation['items']);
        $order->refunded_amount = 0;
        $allocation = app(OrderSaleAllocationService::class)->allocate($order);
        $this->assertSame([1 => 0, 2 => 60000], $allocation['items']);
        $this->assertSame([1], $allocation['pending_groups']);
    }

    public function test_refund_does_not_move_from_a_not_received_parcel_to_another_parcel(): void
    {
        $order = new Order(['total' => 900, 'refunded_amount' => 100]);
        $cancelled = new OrderStoreGroup(['status' => 'cancelled', 'delivery_result' => 'not_received']); $cancelled->id = 1;
        $partial = new OrderStoreGroup(['subtotal' => 500, 'shipping_charge' => 0, 'status' => 'delivered', 'delivery_result' => 'partial', 'collected_amount' => 300]); $partial->id = 2;
        $item = new OrderItem(['line_subtotal' => 500, 'fulfillment_status' => 'delivered']); $item->id = 2;
        $cancelled->setRelation('items', collect()); $partial->setRelation('items', collect([$item]));
        $order->setRelation('storeGroups', collect([$cancelled, $partial]));
        $order->setRelation('refundParcels', collect([new \App\Models\OrderRefundParcel(['store_group_id' => 1, 'amount' => 100])]));
        $allocation = app(OrderSaleAllocationService::class)->allocate($order);
        $this->assertSame(30000, $allocation['items'][2]);
        $this->assertSame(30000, $allocation['total']);
    }
}
