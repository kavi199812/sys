<?php

namespace Tests\Unit;

use App\ItemDiscountTier;
use App\Utils\MonthlyVolumeDiscountUtil;
use Tests\TestCase;

class MonthlyVolumeDiscountUtilTest extends TestCase
{
    public function test_validates_contiguous_tiers_with_open_ended_top_tier()
    {
        $util = new MonthlyVolumeDiscountUtil();

        $normalized = $util->validateAndNormalizeTiers([
            ['min_qty' => '31', 'max_qty' => '80', 'discount_percentage' => '15', 'effective_from' => '2026-01-01', 'effective_to' => ''],
            ['min_qty' => '1', 'max_qty' => '30', 'discount_percentage' => '10', 'effective_from' => '2026-01-01', 'effective_to' => ''],
            ['min_qty' => '81', 'max_qty' => '', 'discount_percentage' => '20', 'effective_from' => '2026-01-01', 'effective_to' => ''],
        ]);

        $this->assertCount(3, $normalized);
        $this->assertEquals(1.0, $normalized[0]['min_qty']);
        $this->assertEquals(30.0, $normalized[0]['max_qty']);
        $this->assertEquals(10.0, $normalized[0]['discount_percentage']);
        $this->assertEquals(81.0, $normalized[2]['min_qty']);
        $this->assertNull($normalized[2]['max_qty']);
    }

    public function test_rejects_overlapping_quantity_ranges()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Overlapping quantity range');

        $util = new MonthlyVolumeDiscountUtil();
        $util->validateAndNormalizeTiers([
            ['min_qty' => 1, 'max_qty' => 30, 'discount_percentage' => 10, 'effective_from' => '2026-01-01'],
            ['min_qty' => 30, 'max_qty' => 80, 'discount_percentage' => 15, 'effective_from' => '2026-01-01'],
        ]);
    }

    public function test_rejects_gap_in_quantity_ranges()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Quantity gap detected');

        $util = new MonthlyVolumeDiscountUtil();
        $util->validateAndNormalizeTiers([
            ['min_qty' => 1, 'max_qty' => 30, 'discount_percentage' => 10, 'effective_from' => '2026-01-01'],
            ['min_qty' => 35, 'max_qty' => 80, 'discount_percentage' => 15, 'effective_from' => '2026-01-01'],
        ]);
    }

    public function test_rejects_multiple_open_ended_tiers_in_same_date_range()
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('Multiple open-ended tiers');

        $util = new MonthlyVolumeDiscountUtil();
        $util->validateAndNormalizeTiers([
            ['min_qty' => 1, 'max_qty' => null, 'discount_percentage' => 10, 'effective_from' => '2026-01-01'],
            ['min_qty' => 31, 'max_qty' => null, 'discount_percentage' => 15, 'effective_from' => '2026-01-01'],
        ]);
    }

    public function test_resolves_tiers_and_calculates_line_discount_before_tax()
    {
        $util = new MonthlyVolumeDiscountUtil();

        $tiers = collect([
            new ItemDiscountTier(['min_qty' => 1, 'max_qty' => 30, 'discount_percentage' => 10]),
            new ItemDiscountTier(['min_qty' => 31, 'max_qty' => 80, 'discount_percentage' => 15]),
            new ItemDiscountTier(['min_qty' => 81, 'max_qty' => null, 'discount_percentage' => 20]),
        ]);

        $this->assertEquals(10.0, $util->resolveDiscountTier($tiers, 20)['discount_percentage']);
        $this->assertEquals(15.0, $util->resolveDiscountTier($tiers, 70)['discount_percentage']);
        $this->assertEquals(20.0, $util->resolveDiscountTier($tiers, 150)['discount_percentage']);

        // Tax-exclusive base = 1000, qty = 50, discount = 15%, tax = 10%
        $calc = $util->calculateLineDiscount(1000.0, 50.0, 15.0, 10.0);
        $this->assertEquals(150.0, $calc['discount_amount_per_unit']);
        $this->assertEquals(850.0, $calc['final_unit_cost']);
        $this->assertEquals(7500.0, $calc['discount_amount_line']);
        $this->assertEquals(42500.0, $calc['final_line_total']);
        $this->assertEquals(85.0, $calc['item_tax']);
        $this->assertEquals(935.0, $calc['purchase_price_inc_tax']);
    }
}
