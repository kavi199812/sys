<?php

namespace Tests\Unit;

use App\Utils\CostAllocationUtil;
use Tests\TestCase;

class CostAllocationUtilTest extends TestCase
{
    public function test_returns_unmodified_when_no_free_items_exist()
    {
        $util = new CostAllocationUtil();

        $lines = [
            [
                'id' => 1,
                'quantity' => 2,
                'is_free' => false,
                'pp_without_discount' => 1000.0,
                'purchase_price' => 1000.0,
                'purchase_price_inc_tax' => 1000.0,
                'item_tax' => 0.0,
                'reference_unit_cost' => 1000.0,
            ],
            [
                'id' => 2,
                'quantity' => 5,
                'is_free' => false,
                'pp_without_discount' => 200.0,
                'purchase_price' => 200.0,
                'purchase_price_inc_tax' => 200.0,
                'item_tax' => 0.0,
                'reference_unit_cost' => 200.0,
            ],
        ];

        $result = $util->calculateAllocation($lines);

        $this->assertFalse($result['applied']);
        $this->assertNull($result['meta']);
        $this->assertEquals(1000.0, $result['lines'][0]['purchase_price_inc_tax']);
        $this->assertEquals(200.0, $result['lines'][1]['purchase_price_inc_tax']);
    }

    public function test_allocates_cost_proportionally_when_free_items_exist()
    {
        $util = new CostAllocationUtil();

        // Paid: 1 Laptop @ 80,000 = 80,000
        // Free: 2 Routers with reference cost 10,000 each = 20,000 reference value
        // Total Reference Value = 100,000; Actual Paid = 80,000 -> Ratio = 0.8
        // Expected Laptop allocated = 64,000 (unit 64,000)
        // Expected Router allocated = 16,000 (unit 8,000)
        $lines = [
            [
                'id' => 10,
                'quantity' => 1,
                'is_free' => false,
                'pp_without_discount' => 80000.0,
                'purchase_price' => 80000.0,
                'purchase_price_inc_tax' => 80000.0,
                'item_tax' => 0.0,
                'reference_unit_cost' => 80000.0,
            ],
            [
                'id' => 11,
                'quantity' => 2,
                'is_free' => true,
                'pp_without_discount' => 0.0,
                'purchase_price' => 0.0,
                'purchase_price_inc_tax' => 0.0,
                'item_tax' => 0.0,
                'reference_unit_cost' => 10000.0,
            ],
        ];

        $result = $util->calculateAllocation($lines);

        $this->assertTrue($result['applied']);
        $this->assertEquals(80000.0, $result['meta']['actual_purchase_total_inc_tax']);
        $this->assertEquals(100000.0, $result['meta']['total_reference_value']);

        $this->assertEquals(64000.0, $result['lines'][0]['allocated_line_total']);
        $this->assertEquals(64000.0, $result['lines'][0]['purchase_price_inc_tax']);
        $this->assertEquals(80000.0, $result['lines'][0]['original_purchase_price_inc_tax']);

        $this->assertEquals(16000.0, $result['lines'][1]['allocated_line_total']);
        $this->assertEquals(8000.0, $result['lines'][1]['allocated_unit_cost']);
        $this->assertEquals(8000.0, $result['lines'][1]['purchase_price_inc_tax']);
        $this->assertEquals(0.0, $result['lines'][1]['original_purchase_price_inc_tax']);
    }

    public function test_eliminates_rounding_drift_across_repeating_proportions()
    {
        $util = new CostAllocationUtil();

        // Actual paid = 100.00; 3 lines of equal reference value (100 each -> total ref 300)
        $lines = [
            [
                'id' => 1,
                'quantity' => 1,
                'is_free' => false,
                'pp_without_discount' => 100.0,
                'purchase_price' => 100.0,
                'purchase_price_inc_tax' => 100.0,
                'item_tax' => 0.0,
                'reference_unit_cost' => 100.0,
            ],
            [
                'id' => 2,
                'quantity' => 1,
                'is_free' => true,
                'pp_without_discount' => 0.0,
                'purchase_price' => 0.0,
                'purchase_price_inc_tax' => 0.0,
                'item_tax' => 0.0,
                'reference_unit_cost' => 100.0,
            ],
            [
                'id' => 3,
                'quantity' => 1,
                'is_free' => true,
                'pp_without_discount' => 0.0,
                'purchase_price' => 0.0,
                'purchase_price_inc_tax' => 0.0,
                'item_tax' => 0.0,
                'reference_unit_cost' => 100.0,
            ],
        ];

        $result = $util->calculateAllocation($lines, 4);

        $sum = 0.0;
        foreach ($result['lines'] as $line) {
            $sum += $line['allocated_line_total'];
        }

        $this->assertEquals(100.0, round($sum, 4));
    }

    public function test_handles_all_free_items_without_division_by_zero()
    {
        $util = new CostAllocationUtil();

        $lines = [
            [
                'id' => 1,
                'quantity' => 3,
                'is_free' => true,
                'pp_without_discount' => 0.0,
                'purchase_price' => 0.0,
                'purchase_price_inc_tax' => 0.0,
                'item_tax' => 0.0,
                'reference_unit_cost' => 500.0,
            ],
        ];

        $result = $util->calculateAllocation($lines);

        $this->assertTrue($result['applied']);
        $this->assertEquals(0.0, $result['lines'][0]['allocated_line_total']);
        $this->assertEquals(0.0, $result['lines'][0]['allocated_unit_cost']);
    }
}
