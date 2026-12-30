<?php

namespace Tests\Unit;

use App\Services\PartialDeliveryAccountingService;
use PHPUnit\Framework\TestCase;

class PartialDeliveryAccountingTest extends TestCase
{
    public function test_allocates_proportionally_and_preserves_every_paisa(): void
    {
        $allocation = (new PartialDeliveryAccountingService)->allocate(73001, [10 => 10000, 20 => 20000, 30 => 30000]);
        $this->assertSame([10 => 12167, 20 => 24334, 30 => 36500], $allocation);
        $this->assertSame(73001, array_sum($allocation));
    }

    public function test_zero_and_empty_weights_do_not_invent_sales(): void
    {
        $service = new PartialDeliveryAccountingService;
        $this->assertSame([10 => 0], $service->allocate(100, [10 => 0]));
        $this->assertSame([10 => 0], $service->allocate(0, [10 => 100]));
    }

    public function test_large_amounts_do_not_overflow_during_allocation(): void
    {
        $allocation = (new PartialDeliveryAccountingService)->allocate(900000000000, [1 => 500000000000, 2 => 500000000000]);
        $this->assertSame([1 => 450000000000, 2 => 450000000000], $allocation);
    }
}
