<?php

namespace Tests\Feature;

use App\Business;
use App\BusinessLocation;
use App\Product;
use App\ProductSerialNumber;
use App\PurchaseLine;
use App\Transaction;
use App\TransactionSellLine;
use App\User;
use App\Utils\CostAllocationUtil;
use App\Utils\SerialNumberUtil;
use App\Variation;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SerialAndCostAllocationTest extends TestCase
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
        if (! $business) {
            $this->markTestSkipped('No business record in database for integration test.');
        }

        $location = BusinessLocation::where('business_id', $business->id)->first();
        $secondLocation = BusinessLocation::where('business_id', $business->id)->where('id', '!=', optional($location)->id)->first();
        $user = User::where('business_id', $business->id)->first();
        $variation = Variation::join('products as p', 'variations.product_id', '=', 'p.id')
            ->where('p.business_id', $business->id)
            ->where('p.enable_stock', 1)
            ->select('variations.*')
            ->first();

        if (! $location || ! $user || ! $variation) {
            $this->markTestSkipped('Insufficient seed data (location/user/variation) for integration test.');
        }

        return [
            'business_id' => (int) $business->id,
            'location_id' => (int) $location->id,
            'second_location_id' => $secondLocation ? (int) $secondLocation->id : (int) $location->id + 9999,
            'user_id' => (int) $user->id,
            'product_id' => (int) $variation->product_id,
            'variation_id' => (int) $variation->id,
        ];
    }

    public function test_serial_number_lifecycle_purchase_sell_guard_return_transfer_and_purchase_return()
    {
        $ctx = $this->getSeedContext();
        $serialUtil = new SerialNumberUtil();

        // 1. Purchase stock-in of 2 serialized units
        $purchaseTx = Transaction::create([
            'business_id' => $ctx['business_id'],
            'location_id' => $ctx['location_id'],
            'type' => 'purchase',
            'status' => 'received',
            'transaction_date' => now(),
            'total_before_tax' => 20000,
            'final_total' => 20000,
            'created_by' => $ctx['user_id'],
        ]);

        $purchaseLine = PurchaseLine::create([
            'transaction_id' => $purchaseTx->id,
            'product_id' => $ctx['product_id'],
            'variation_id' => $ctx['variation_id'],
            'quantity' => 2,
            'pp_without_discount' => 10000,
            'purchase_price' => 10000,
            'purchase_price_inc_tax' => 10000,
            'item_tax' => 0,
        ]);

        $sn1 = 'TEST-SN-' . uniqid() . '-1';
        $sn2 = 'TEST-SN-' . uniqid() . '-2';

        $created = $serialUtil->addStockSerials(
            $ctx['business_id'],
            $ctx['location_id'],
            $purchaseLine,
            [$sn1, $sn2],
            $ctx['user_id']
        );
        $this->assertCount(2, $created);

        // 2. Duplicate serial insertion must fail
        $duplicateBlocked = false;
        try {
            $serialUtil->addStockSerials($ctx['business_id'], $ctx['location_id'], $purchaseLine, [$sn1, 'EXTRA'], $ctx['user_id']);
        } catch (\InvalidArgumentException $e) {
            $duplicateBlocked = true;
        }
        $this->assertTrue($duplicateBlocked);

        // 3. Sell 1 unit ($sn1)
        $sellTx = Transaction::create([
            'business_id' => $ctx['business_id'],
            'location_id' => $ctx['location_id'],
            'type' => 'sell',
            'status' => 'final',
            'transaction_date' => now(),
            'total_before_tax' => 12500,
            'final_total' => 12500,
            'created_by' => $ctx['user_id'],
        ]);

        $sellLine = TransactionSellLine::create([
            'transaction_id' => $sellTx->id,
            'product_id' => $ctx['product_id'],
            'variation_id' => $ctx['variation_id'],
            'quantity' => 1,
            'unit_price' => 12500,
            'unit_price_inc_tax' => 12500,
            'item_tax' => 0,
        ]);

        $serialUtil->sellSerials($ctx['business_id'], $ctx['location_id'], $sellTx, $sellLine, [$sn1], $ctx['user_id']);

        $record1 = ProductSerialNumber::where('serial_number', $sn1)->first();
        $this->assertEquals(ProductSerialNumber::STATUS_SOLD, $record1->status);
        $this->assertEquals($sellTx->id, $record1->sell_transaction_id);

        // 4. Selling already-sold $sn1 again must fail
        $resellBlocked = false;
        try {
            $serialUtil->sellSerials($ctx['business_id'], $ctx['location_id'], $sellTx, $sellLine, [$sn1], $ctx['user_id']);
        } catch (\InvalidArgumentException $e) {
            $resellBlocked = true;
        }
        $this->assertTrue($resellBlocked);

        // 5. Deleting purchase line while $sn1 is sold must fail
        $deleteBlocked = false;
        try {
            $serialUtil->deletePurchaseLinesSerials([$purchaseLine->id], $ctx['location_id']);
        } catch (\InvalidArgumentException $e) {
            $deleteBlocked = true;
        }
        $this->assertTrue($deleteBlocked);

        // 6. Transfer remaining in-stock $sn2 to another location
        $serialUtil->transferSerials(
            $ctx['business_id'],
            $ctx['location_id'],
            $ctx['second_location_id'],
            $ctx['product_id'],
            $ctx['variation_id'],
            [$sn2],
            1,
            $sellTx->id,
            $ctx['user_id']
        );
        $record2 = ProductSerialNumber::where('serial_number', $sn2)->first();
        $this->assertEquals($ctx['second_location_id'], $record2->location_id);

        // 7. Sell Return of $sn1 restores it back to in_stock
        $sellReturnTx = Transaction::create([
            'business_id' => $ctx['business_id'],
            'location_id' => $ctx['location_id'],
            'type' => 'sell_return',
            'status' => 'final',
            'return_parent_id' => $sellTx->id,
            'transaction_date' => now(),
            'total_before_tax' => 12500,
            'final_total' => 12500,
            'created_by' => $ctx['user_id'],
        ]);
        $serialUtil->returnSoldSerials($sellReturnTx, $sellLine, [$sn1], 1, $ctx['user_id']);

        $record1->refresh();
        $this->assertEquals(ProductSerialNumber::STATUS_IN_STOCK, $record1->status);
        $this->assertNull($record1->sell_transaction_id);
        $this->assertGreaterThanOrEqual(2, $record1->histories()->count());

        // 8. Purchase Return of $sn1 marks it returned_to_supplier
        $purchaseReturnTx = Transaction::create([
            'business_id' => $ctx['business_id'],
            'location_id' => $ctx['location_id'],
            'type' => 'purchase_return',
            'status' => 'final',
            'return_parent_id' => $purchaseTx->id,
            'transaction_date' => now(),
            'total_before_tax' => 10000,
            'final_total' => 10000,
            'created_by' => $ctx['user_id'],
        ]);
        $serialUtil->returnPurchaseSerials($purchaseReturnTx, $purchaseLine, [$sn1], 1, $ctx['user_id']);

        $record1->refresh();
        $this->assertEquals(ProductSerialNumber::STATUS_RETURNED_TO_SUPPLIER, $record1->status);
    }

    public function test_conditional_cost_allocation_on_persisted_purchase_transaction()
    {
        $ctx = $this->getSeedContext();
        $allocUtil = new CostAllocationUtil();

        // Case A: Purchase with NO free items -> untouched
        $normalPurchase = Transaction::create([
            'business_id' => $ctx['business_id'],
            'location_id' => $ctx['location_id'],
            'type' => 'purchase',
            'status' => 'received',
            'transaction_date' => now(),
            'total_before_tax' => 5000,
            'final_total' => 5000,
            'created_by' => $ctx['user_id'],
        ]);

        $normalLine = PurchaseLine::create([
            'transaction_id' => $normalPurchase->id,
            'product_id' => $ctx['product_id'],
            'variation_id' => $ctx['variation_id'],
            'quantity' => 2,
            'pp_without_discount' => 2500,
            'purchase_price' => 2500,
            'purchase_price_inc_tax' => 2500,
            'item_tax' => 0,
            'is_free' => 0,
        ]);

        $this->assertFalse($allocUtil->applyToTransaction($normalPurchase));
        $normalPurchase->refresh();
        $normalLine->refresh();
        $this->assertFalse((bool) $normalPurchase->cost_allocation_applied);
        $this->assertEquals(2500.0, (float) $normalLine->purchase_price_inc_tax);
        $this->assertNull($normalLine->allocated_unit_cost);

        // Case B: Purchase WITH a free item -> proportional allocation applied with zero drift
        $promoPurchase = Transaction::create([
            'business_id' => $ctx['business_id'],
            'location_id' => $ctx['location_id'],
            'type' => 'purchase',
            'status' => 'received',
            'transaction_date' => now(),
            'total_before_tax' => 10000,
            'final_total' => 10000,
            'created_by' => $ctx['user_id'],
        ]);

        $paidLine = PurchaseLine::create([
            'transaction_id' => $promoPurchase->id,
            'product_id' => $ctx['product_id'],
            'variation_id' => $ctx['variation_id'],
            'quantity' => 1,
            'pp_without_discount' => 10000,
            'purchase_price' => 10000,
            'purchase_price_inc_tax' => 10000,
            'item_tax' => 0,
            'is_free' => 0,
            'original_pp_without_discount' => 10000,
            'original_purchase_price' => 10000,
            'original_purchase_price_inc_tax' => 10000,
        ]);

        $freeLine = PurchaseLine::create([
            'transaction_id' => $promoPurchase->id,
            'product_id' => $ctx['product_id'],
            'variation_id' => $ctx['variation_id'],
            'quantity' => 2,
            'pp_without_discount' => 0,
            'purchase_price' => 0,
            'purchase_price_inc_tax' => 0,
            'item_tax' => 0,
            'is_free' => 1,
            'reference_unit_cost' => 1250,
            'original_pp_without_discount' => 0,
            'original_purchase_price' => 0,
            'original_purchase_price_inc_tax' => 0,
        ]);

        // Paid ref = 10,000; Free ref = 2 * 1,250 = 2,500; Total ref = 12,500; Ratio = 10,000 / 12,500 = 0.8
        // Paid allocated = 8,000 (unit 8,000); Free allocated = 2,000 (unit 1,000)
        $this->assertTrue($allocUtil->applyToTransaction($promoPurchase));
        $promoPurchase->refresh();
        $paidLine->refresh();
        $freeLine->refresh();

        $this->assertTrue((bool) $promoPurchase->cost_allocation_applied);
        $this->assertTrue((bool) $promoPurchase->has_free_items);
        $this->assertEquals(8000.0, (float) $paidLine->purchase_price_inc_tax);
        $this->assertEquals(1000.0, (float) $freeLine->purchase_price_inc_tax);
        $this->assertEquals(10000.0, (float) $allocUtil->getEditableLinePrices($paidLine)['purchase_price_inc_tax']);
        $this->assertEquals(0.0, (float) $allocUtil->getEditableLinePrices($freeLine)['purchase_price_inc_tax']);
        $this->assertEquals(10000.0, (float) $paidLine->allocated_line_total + (float) $freeLine->allocated_line_total);

        // Case C: Removing free item on edit clears allocation metadata cleanly
        $freeLine->delete();
        $this->assertFalse($allocUtil->applyToTransaction($promoPurchase));
        $promoPurchase->refresh();
        $this->assertFalse((bool) $promoPurchase->cost_allocation_applied);
        $this->assertNull($promoPurchase->cost_allocation_meta);
    }
}
