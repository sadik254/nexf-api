<?php

namespace Tests\Unit;

use App\Services\OrderRefundAmounts;
use PHPUnit\Framework\TestCase;

class OrderRefundAmountsTest extends TestCase
{
    public function test_refund_limit_excludes_existing_credits_and_returns(): void
    {
        $service = new OrderRefundAmounts;
        $this->assertSame(30000, $service->remaining(100000, 20000, 50000));
        $this->assertSame(0, $service->remaining(10000, 12000, 0));
    }

    public function test_refund_uses_remaining_withdrawable_money_first(): void
    {
        $service = new OrderRefundAmounts;
        $this->assertSame(['withdrawable' => 30000, 'reward' => 20000], $service->split(50000, 40000, 10000));
        $this->assertSame(['withdrawable' => 10000, 'reward' => 0], $service->split(10000, 40000, 10000));
    }
}
