<?php

namespace Tests\Feature;

use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\Http\Controllers\ProductController;
use App\Http\Controllers\PurchaseController;
use App\Product;
use App\PurchaseLine;
use App\Transaction;
use App\User;
use App\Utils\MonthlyVolumeDiscountUtil;
use App\Variation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PurchaseMonthlyVolumeIntegrationTest extends TestCase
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

    private function bootstrapSession(): array
    {
        $business = Business::first();
        $location = $business ? BusinessLocation::where('business_id', $business->id)->first() : null;
        $user = $business ? User::where('business_id', $business->id)->first() : null;
        $supplier = $business ? Contact::where('business_id', $business->id)->whereIn('type', ['supplier', 'both'])->first() : null;
        $variation = $business ? Variation::join('products as p', 'variations.product_id', '=', 'p.id')
            ->where('p.business_id', $business->id)
            ->where('p.enable_stock', 1)
            ->where('p.enable_serial_number', 0)
            ->select('variations.*')
            ->first() : null;

        if (! $business || ! $location || ! $user || ! $supplier || ! $variation) {
            $this->markTestSkipped('Insufficient seed data for PurchaseController monthly discount test.');
        }

        $this->actingAs($user);
        $business->currency_precision = 2;
        $business->quantity_precision = 2;
        $business->enable_editing_product_from_purchase = 0;
        $business->enable_inline_tax = 0;
        $business->transaction_edit_days = 365;

        session([
            'user.id' => $user->id,
            'user.business_id' => $business->id,
            'business' => $business,
            'currency' => [
                'id' => $business->currency_id,
                'code' => 'LKR',
                'symbol' => 'Rs ',
                'thousand_separator' => ',',
                'decimal_separator' => '.',
            ],
        ]);

        return [
            'business_id' => (int) $business->id,
            'location_id' => (int) $location->id,
            'user_id' => (int) $user->id,
            'contact_id' => (int) $supplier->id,
            'product_id' => (int) $variation->product_id,
            'variation_id' => (int) $variation->id,
            'date_format' => ($business->date_format ?: 'm/d/Y') . ((int) $business->time_format === 12 ? ' h:i A' : ' H:i'),
        ];
    }

    private function makePurchaseStoreRequest(array $ctx, string $date, string $status, float $qty, float $basePrice, float $paymentAmount = 0.0): Request
    {
        $req = Request::create('/purchases', 'POST', [
            'status' => $status,
            'contact_id' => $ctx['contact_id'],
            'location_id' => $ctx['location_id'],
            'transaction_date' => $date,
            'exchange_rate' => 1,
            'discount_type' => 'none',
            'discount_amount' => 0,
            'tax_id' => null,
            'tax_amount' => 0,
            'shipping_charges' => 0,
            'total_before_tax' => $qty * $basePrice,
            'final_total' => $qty * $basePrice,
            'purchases' => [
                [
                    'product_id' => $ctx['product_id'],
                    'variation_id' => $ctx['variation_id'],
                    'product_unit_id' => Product::find($ctx['product_id'])->unit_id,
                    'quantity' => $qty,
                    'pp_without_discount' => $basePrice,
                    'discount_percent' => 0,
                    'purchase_price' => $basePrice,
                    'purchase_price_inc_tax' => $basePrice,
                    'item_tax' => 0,
                    'purchase_line_tax_id' => null,
                ],
            ],
            'payment' => [
                [
                    'amount' => $paymentAmount,
                    'method' => 'cash',
                    'paid_on' => $date,
                ],
            ],
        ]);
        $req->setLaravelSession(app('session')->driver());
        app()->instance('request', $req);

        return $req;
    }

    public function test_purchase_store_update_status_change_and_destroy_trigger_monthly_recalculation()
    {
        $ctx = $this->bootstrapSession();
        $util = new MonthlyVolumeDiscountUtil();
        $controller = app(PurchaseController::class);
        $monthKey = '2036-03';

        $util->syncProductTiers($ctx['business_id'], $ctx['product_id'], [
            ['min_qty' => 1, 'max_qty' => 30, 'discount_percentage' => 10, 'effective_from' => '2036-03-01'],
            ['min_qty' => 31, 'max_qty' => 80, 'discount_percentage' => 15, 'effective_from' => '2036-03-01'],
            ['min_qty' => 81, 'max_qty' => null, 'discount_percentage' => 20, 'effective_from' => '2036-03-01'],
        ], $ctx['user_id']);

        $date5 = \Carbon\Carbon::create(2036, 3, 5, 10, 0)->format($ctx['date_format']);
        $date6 = \Carbon\Carbon::create(2036, 3, 6, 10, 0)->format($ctx['date_format']);
        $date15 = \Carbon\Carbon::create(2036, 3, 15, 10, 0)->format($ctx['date_format']);

        // 1. Purchase 1: Received 20 units @ 1000 -> 10%
        $req1 = $this->makePurchaseStoreRequest($ctx, $date5, 'received', 20, 1000);
        $controller->store($req1);
        $this->assertEquals(1, session('status')['success'] ?? null, session('status')['msg'] ?? 'store failed');
        $tx1 = Transaction::where('business_id', $ctx['business_id'])
            ->where('type', 'purchase')
            ->orderBy('id', 'desc')
            ->first();
        $pl1 = $tx1->purchase_lines()->first();

        $this->assertEquals(10.0, (float) $pl1->applied_discount_percentage);
        $this->assertEquals(900.0, (float) $pl1->final_unit_cost);
        $this->assertEquals(18000.0, (float) $tx1->final_total);
        $this->assertEquals('PROVISIONAL', $pl1->settlement_status);

        // 2. Trying to store a received provisional purchase with upfront payment > 0 must be blocked
        $txCountBefore = Transaction::where('business_id', $ctx['business_id'])->count();
        $reqPaid = $this->makePurchaseStoreRequest($ctx, $date6, 'received', 5, 1000, 100);
        $controller->store($reqPaid);
        $this->assertEquals($txCountBefore, Transaction::where('business_id', $ctx['business_id'])->count());
        $this->assertEquals(0, session('status')['success']);

        // 3. Purchase 2: Ordered 50 units @ 1200 (must NOT trigger 15% yet)
        $req2 = $this->makePurchaseStoreRequest($ctx, $date15, 'ordered', 50, 1200);
        $controller->store($req2);
        $this->assertEquals(1, session('status')['success'] ?? null, session('status')['msg'] ?? 'store2 failed');
        $tx2 = Transaction::where('business_id', $ctx['business_id'])
            ->where('type', 'purchase')
            ->orderBy('id', 'desc')
            ->first();
        $pl1->refresh();
        $this->assertEquals(10.0, (float) $pl1->applied_discount_percentage);

        // 4. Transition Purchase 2 from 'ordered' -> 'received' via updateStatus -> BOTH jump to 15% (using respective base_unit_price!)
        $statusReq = Request::create('/purchases/update-status', 'POST', [
            'purchase_id' => $tx2->id,
            'status' => 'received',
        ]);
        $statusReq->setLaravelSession(app('session')->driver());
        app()->instance('request', $statusReq);
        $statusRes = $controller->updateStatus($statusReq);
        $this->assertEquals(1, $statusRes['success']);

        $pl1->refresh();
        $tx1->refresh();
        $pl2 = $tx2->purchase_lines()->first();
        $tx2->refresh();

        $this->assertEquals(15.0, (float) $pl1->applied_discount_percentage);
        $this->assertEquals(850.0, (float) $pl1->final_unit_cost);
        $this->assertEquals(17000.0, (float) $tx1->final_total);

        // tx2 had base_unit_price = 1200 -> 15% off = 1020 * 50 = 51,000
        $this->assertEquals(1200.0, (float) $pl2->base_unit_price);
        $this->assertEquals(15.0, (float) $pl2->applied_discount_percentage);
        $this->assertEquals(1020.0, (float) $pl2->final_unit_cost);
        $this->assertEquals(51000.0, (float) $tx2->final_total);

        // 5. Delete Purchase 2 -> Purchase 1 automatically drops back to 10% (900 * 20 = 18,000)
        $delReq = Request::create('/purchases/' . $tx2->id, 'DELETE', [], [], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
        $delReq->setLaravelSession(app('session')->driver());
        app()->instance('request', $delReq);
        $delRes = $controller->destroy($tx2->id);
        $this->assertTrue($delRes['success']);

        $pl1->refresh();
        $tx1->refresh();
        $this->assertEquals(10.0, (float) $pl1->applied_discount_percentage);
        $this->assertEquals(900.0, (float) $pl1->final_unit_cost);
        $this->assertEquals(18000.0, (float) $tx1->final_total);

        // 6. Settle month and verify delete is now blocked
        $util->settleMonth($ctx['business_id'], $monthKey, $ctx['user_id']);
        $delLockedRes = $controller->destroy($tx1->id);
        $this->assertFalse($delLockedRes['success']);
        $this->assertStringContainsString('SETTLED', $delLockedRes['msg']);
    }

    public function test_product_controller_store_and_update_with_discount_tiers()
    {
        $ctx = $this->bootstrapSession();
        $productCtrl = app(ProductController::class);
        $baseProduct = Product::findOrFail($ctx['product_id']);

        $storeReq = Request::create('/products', 'POST', [
            'name' => 'Test SYS Product ' . uniqid(),
            'unit_id' => $baseProduct->unit_id,
            'barcode_type' => 'C128',
            'tax_type' => 'exclusive',
            'type' => 'single',
            'enable_stock' => 1,
            'enable_serial_number' => 1,
            'single_dpp' => '1000',
            'single_dpp_inc_tax' => '1000',
            'profit_percent' => '25',
            'single_dsp' => '1250',
            'single_dsp_inc_tax' => '1250',
            'discount_tiers' => [
                ['min_qty' => '1', 'max_qty' => '30', 'discount_percentage' => '10', 'effective_from' => '2026-12-01', 'effective_to' => ''],
                ['min_qty' => '31', 'max_qty' => '80', 'discount_percentage' => '15', 'effective_from' => '2026-12-01', 'effective_to' => ''],
                ['min_qty' => '81', 'max_qty' => '', 'discount_percentage' => '20', 'effective_from' => '2026-12-01', 'effective_to' => ''],
            ],
        ]);
        $storeReq->setLaravelSession(app('session')->driver());
        app()->instance('request', $storeReq);

        $productCtrl->store($storeReq);
        $this->assertEquals(1, session('status')['success'] ?? null, session('status')['msg'] ?? 'product store failed');

        $created = Product::where('business_id', $ctx['business_id'])->with('discount_tiers')->orderBy('id', 'desc')->first();
        $this->assertCount(3, $created->discount_tiers);
    }
}
