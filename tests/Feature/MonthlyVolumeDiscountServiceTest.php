<?php

namespace Tests\Feature;

use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\Product;
use App\PurchaseLine;
use App\Transaction;
use App\User;
use App\Utils\MonthlyVolumeDiscountUtil;
use App\Variation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MonthlyVolumeDiscountServiceTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        DB::beginTransaction();
    }

    protected function tearDown(): void
    {
        DB::rollBack();
        parent::tearDown();
    }

    private function getSeedContext(): array
    {
        $business = Business::first();
        $location = $business ? BusinessLocation::where('business_id', $business->id)->first() : null;
        $user = $business ? User::where('business_id', $business->id)->first() : null;
        $supplier = $business ? Contact::where('business_id', $business->id)->whereIn('type', ['supplier', 'both'])->first() : null;
        $variations = $business ? Variation::join('products as p', 'variations.product_id', '=', 'p.id')
            ->where('p.business_id', $business->id)
            ->where('p.enable_stock', 1)
            ->select('variations.*')
            ->take(2)
            ->get() : collect();

        if (! $business || ! $location || ! $user || ! $supplier || $variations->count() < 2) {
            $this->markTestSkipped('Insufficient seed data for monthly volume discount integration test.');
        }

        return [
            'business_id' => (int) $business->id,
            'location_id' => (int) $location->id,
            'user_id' => (int) $user->id,
            'contact_id' => (int) $supplier->id,
            'product_id' => (int) $variations[0]->product_id,
            'variation_id' => (int) $variations[0]->id,
            'second_product_id' => (int) $variations[1]->product_id,
            'second_variation_id' => (int) $variations[1]->id,
        ];
    }

    public function test_retroactive_recalculation_status_scope_settlement_and_future_tier_guard()
    {
        $ctx = $this->getSeedContext();
        $util = new MonthlyVolumeDiscountUtil();
        $monthKey = '2035-01'; // Isolated future month so real historical data never interferes

        // Configure 10% (1-30), 15% (31-80), 20% (81+) on product_id
        $util->syncProductTiers($ctx['business_id'], $ctx['product_id'], [
            ['min_qty' => 1, 'max_qty' => 30, 'discount_percentage' => 10, 'effective_from' => '2035-01-01'],
            ['min_qty' => 31, 'max_qty' => 80, 'discount_percentage' => 15, 'effective_from' => '2035-01-01'],
            ['min_qty' => 81, 'max_qty' => null, 'discount_percentage' => 20, 'effective_from' => '2035-01-01'],
        ], $ctx['user_id']);

        // 1. Jan 5 - Received 20 units @ 1000
        $tx1 = Transaction::create([
            'business_id' => $ctx['business_id'],
            'location_id' => $ctx['location_id'],
            'contact_id' => $ctx['contact_id'],
            'type' => 'purchase',
            'status' => 'received',
            'payment_status' => 'due',
            'transaction_date' => '2035-01-05 10:00:00',
            'total_before_tax' => 20000,
            'final_total' => 20000,
            'created_by' => $ctx['user_id'],
        ]);
        $pl1 = PurchaseLine::create([
            'transaction_id' => $tx1->id,
            'product_id' => $ctx['product_id'],
            'variation_id' => $ctx['variation_id'],
            'quantity' => 20,
            'pp_without_discount' => 1000,
            'base_unit_price' => 1000,
            'purchase_price' => 1000,
            'purchase_price_inc_tax' => 1000,
            'item_tax' => 0,
        ]);

        // Also create an Ordered (non-received) purchase of 100 units — must NOT count toward cumulative qty
        $txOrdered = Transaction::create([
            'business_id' => $ctx['business_id'],
            'location_id' => $ctx['location_id'],
            'contact_id' => $ctx['contact_id'],
            'type' => 'purchase',
            'status' => 'ordered',
            'payment_status' => 'due',
            'transaction_date' => '2035-01-06 10:00:00',
            'total_before_tax' => 100000,
            'final_total' => 100000,
            'created_by' => $ctx['user_id'],
        ]);
        PurchaseLine::create([
            'transaction_id' => $txOrdered->id,
            'product_id' => $ctx['product_id'],
            'variation_id' => $ctx['variation_id'],
            'quantity' => 100,
            'pp_without_discount' => 1000,
            'base_unit_price' => 1000,
            'purchase_price' => 1000,
            'purchase_price_inc_tax' => 1000,
            'item_tax' => 0,
        ]);

        $util->recalculateForAffectedPairs($ctx['business_id'], [
            ['product_id' => $ctx['product_id'], 'month' => $monthKey],
        ]);

        $pl1->refresh();
        $tx1->refresh();
        $this->assertEquals(10.0, (float) $pl1->applied_discount_percentage);
        $this->assertEquals(100.0, (float) $pl1->discount_amount_per_unit);
        $this->assertEquals(900.0, (float) $pl1->final_unit_cost);
        $this->assertEquals(18000.0, (float) $pl1->final_line_total);
        $this->assertEquals(18000.0, (float) $tx1->final_total);
        $this->assertEquals(PurchaseLine::SETTLEMENT_PROVISIONAL, $pl1->settlement_status);

        // Supplier has provisional months -> Pay Due must be blocked
        $this->assertContains($monthKey, $util->getProvisionalMonthsForSupplier($ctx['business_id'], $ctx['contact_id']));
        $this->assertTrue($util->hasProvisionalLinesOnTransaction($tx1->id));

        // 2. Jan 15 - Received 50 units @ 1000 -> cumulative = 70 -> 15% across BOTH tx1 and tx2
        $tx2 = Transaction::create([
            'business_id' => $ctx['business_id'],
            'location_id' => $ctx['location_id'],
            'contact_id' => $ctx['contact_id'],
            'type' => 'purchase',
            'status' => 'received',
            'payment_status' => 'due',
            'transaction_date' => '2035-01-15 10:00:00',
            'total_before_tax' => 50000,
            'final_total' => 50000,
            'created_by' => $ctx['user_id'],
        ]);
        $pl2 = PurchaseLine::create([
            'transaction_id' => $tx2->id,
            'product_id' => $ctx['product_id'],
            'variation_id' => $ctx['variation_id'],
            'quantity' => 50,
            'pp_without_discount' => 1000,
            'base_unit_price' => 1000,
            'purchase_price' => 1000,
            'purchase_price_inc_tax' => 1000,
            'item_tax' => 0,
        ]);

        // Also verify non-tiered second product stays settlement_status = NULL
        $txNonTier = Transaction::create([
            'business_id' => $ctx['business_id'],
            'location_id' => $ctx['location_id'],
            'contact_id' => $ctx['contact_id'],
            'type' => 'purchase',
            'status' => 'received',
            'payment_status' => 'due',
            'transaction_date' => '2035-01-16 10:00:00',
            'total_before_tax' => 5000,
            'final_total' => 5000,
            'created_by' => $ctx['user_id'],
        ]);
        $plNonTier = PurchaseLine::create([
            'transaction_id' => $txNonTier->id,
            'product_id' => $ctx['second_product_id'],
            'variation_id' => $ctx['second_variation_id'],
            'quantity' => 5,
            'pp_without_discount' => 1000,
            'base_unit_price' => 1000,
            'purchase_price' => 1000,
            'purchase_price_inc_tax' => 1000,
            'item_tax' => 0,
        ]);

        $util->recalculateForAffectedPairs($ctx['business_id'], [
            ['product_id' => $ctx['product_id'], 'month' => $monthKey],
            ['product_id' => $ctx['second_product_id'], 'month' => $monthKey],
        ]);

        $pl1->refresh();
        $pl2->refresh();
        $plNonTier->refresh();
        $tx1->refresh();
        $tx2->refresh();

        $this->assertEquals(15.0, (float) $pl1->applied_discount_percentage);
        $this->assertEquals(850.0, (float) $pl1->final_unit_cost);
        $this->assertEquals(17000.0, (float) $pl1->final_line_total);
        $this->assertEquals(17000.0, (float) $tx1->final_total);

        $this->assertEquals(15.0, (float) $pl2->applied_discount_percentage);
        $this->assertEquals(850.0, (float) $pl2->final_unit_cost);
        $this->assertEquals(42500.0, (float) $pl2->final_line_total);
        $this->assertEquals(42500.0, (float) $tx2->final_total);

        // Non-tiered product line remains unrestricted (NULL settlement_status)
        $this->assertNull($plNonTier->settlement_status);
        $this->assertFalse($util->hasProvisionalLinesOnTransaction($txNonTier->id));

        // 3. Monthly Summary & Settlement
        $summary = $util->getMonthlySummary($ctx['business_id'], $monthKey, $ctx['contact_id']);
        $this->assertEquals('OPEN', $summary['status']);
        $this->assertEquals(64500.0, $summary['suppliers'][0]['net_payable']); // 59500 + 5000 non-tiered
        $this->assertEquals(10500.0, $summary['suppliers'][0]['discount_total']);

        $settlement = $util->settleMonth($ctx['business_id'], $monthKey, $ctx['user_id']);
        $this->assertEquals('SETTLED', $settlement->status);

        $pl1->refresh();
        $pl2->refresh();
        $this->assertEquals(PurchaseLine::SETTLEMENT_SETTLED, $pl1->settlement_status);
        $this->assertEquals(PurchaseLine::SETTLEMENT_SETTLED, $pl2->settlement_status);
        $this->assertNotContains($monthKey, $util->getProvisionalMonthsForSupplier($ctx['business_id'], $ctx['contact_id']));

        // Settled month cannot be recalculated/modified
        $blocked = false;
        try {
            $util->ensureMonthOpen($ctx['business_id'], $monthKey);
        } catch (\InvalidArgumentException $e) {
            $blocked = true;
        }
        $this->assertTrue($blocked);

        // Changing tiers for settled month must be rejected, while setting effective_to = Jan 31 + Feb 1 new tiers succeeds
        $tierBlocked = false;
        try {
            $util->syncProductTiers($ctx['business_id'], $ctx['product_id'], [
                ['min_qty' => 1, 'max_qty' => null, 'discount_percentage' => 50, 'effective_from' => '2035-01-01'],
            ], $ctx['user_id']);
        } catch (\InvalidArgumentException $e) {
            $tierBlocked = true;
        }
        $this->assertTrue($tierBlocked);

        $util->syncProductTiers($ctx['business_id'], $ctx['product_id'], [
            ['min_qty' => 1, 'max_qty' => 30, 'discount_percentage' => 10, 'effective_from' => '2035-01-01', 'effective_to' => '2035-01-31'],
            ['min_qty' => 31, 'max_qty' => 80, 'discount_percentage' => 15, 'effective_from' => '2035-01-01', 'effective_to' => '2035-01-31'],
            ['min_qty' => 81, 'max_qty' => null, 'discount_percentage' => 20, 'effective_from' => '2035-01-01', 'effective_to' => '2035-01-31'],
            ['min_qty' => 1, 'max_qty' => null, 'discount_percentage' => 25, 'effective_from' => '2035-02-01', 'effective_to' => null],
        ], $ctx['user_id']);
        $this->assertTrue(true);
    }
}
