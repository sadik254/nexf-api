<?php

namespace Tests\Unit;

use App\Services\CourierDeliveryResultService;
use PHPUnit\Framework\TestCase;

class CourierDeliveryResultTest extends TestCase
{
    public function test_partial_uses_manually_collected_amount_and_actual_delivery_limit(): void
    {
        $service = new CourierDeliveryResultService;
        $this->assertSame('not_received', $service->classify('partial_delivered', 0, 13000, 13000));
        $this->assertSame('partial', $service->classify('partial_delivered', 0, 13001, 13000));
        $this->assertSame('partial', $service->classify('partial_delivered', 1, 0, 13000));
        $this->assertSame('partial', $service->classify('partial_delivered', 0, null, 13000));
        $this->assertSame('not_received', $service->classify('cancelled', 0, null, 13000));
        $this->assertNull($service->classify('approval_pending', 0, 0, 13000));
        $this->assertNull($service->classify('delivered', 0, 0, 13000));
    }
}
