<?php

namespace Tests\Unit;

use App\Models\OrderStoreGroup;
use App\Services\ParcelSaleValueService;
use PHPUnit\Framework\TestCase;

class ParcelSaleValueTest extends TestCase
{
    public function test_unknown_partial_amount_is_not_guessed(): void
    {
        $group = new OrderStoreGroup(['delivery_result' => 'partial', 'prepaid_amount' => 20, 'collected_amount' => null]);
        $this->assertNull((new ParcelSaleValueService)->grossPaisa($group));
    }

    public function test_partial_excludes_recovered_debt_and_not_received_is_not_a_sale(): void
    {
        $service = new ParcelSaleValueService;
        $group = new OrderStoreGroup(['delivery_result' => 'partial', 'prepaid_amount' => 50, 'collected_amount' => 830, 'previous_balance' => 100]);
        $group->setRelation('order', null);
        $this->assertSame(78000, $service->grossPaisa($group));
        $group->delivery_result = 'not_received';
        $this->assertSame(0, $service->grossPaisa($group));
    }
}
