<?php

namespace Tests\Feature;

use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\Http\Controllers\MonthlySettlementController;
use App\Http\Controllers\TransactionPaymentController;
use App\PurchaseLine;
use App\Transaction;
use App\User;
use App\Utils\MonthlyVolumeDiscountUtil;
use App\Variation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class MonthlySettlementFlowTest extends TestCase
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

    private function seedContext(): array
    {
        $business = Business::first();
        $location = $business ? BusinessLocation::where('business_id', $business->id)->first() : null;
        $user = $business ? User::where('business_id', $business->id)->first() : null;
        $suppliers = $business ? Contact::where('business_id', $business->id)->whereIn('type', ['supplier', 'both'])->take(2)->get() : collect();
        $variations = $business ? Variation::join('products as p', 'variations.product_id', '=', 'p.id')
            ->where('p.business_id', $business->id)
            ->where('p.enable_stock', 1)
            ->select('variations.*')
            ->take(2)
            ->get() : collect();

        if (! $business || ! $location || ! $user || $suppliers->isEmpty() || $variations->count() < 2) {
            $this->markTestSkipped('Insufficient seed data for monthly settlement flow test.');
        }

        $business->currency_precision = 2;
        $business->quantity_precision = 2;
        $_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = $_SERVER['HTTP_USER_AGENT'] ?? 'PHPUnit';

        $this->actingAs($user);
        session([
            'user.id' => $user->id,
            'user.business_id' => $business->id,
            'business.id' => $business->id,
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
            'business' => $business,
            'business_id' => (int) $business->id,
            'location_id' => (int) $location->id,
            'user_id' => (int) $user->id,
            'supplier1_id' => (int) $suppliers[0]->id,
            'supplier2_id' => $suppliers->count() > 1 ? (int) $suppliers[1]->id : null,
            'product_id' => (int) $variations[0]->product_id,
            'variation_id' => (int) $variations[0]->id,
            'non_tier_product_id' => (int) $variations[1]->product_id,
            'non_tier_variation_id' => (int) $variations[1]->id,
        ];
    }

    public function test_strict_payment_block_settlement_and_month_end_payment()
    {
        $ctx = $this->seedContext();
        $util = new MonthlyVolumeDiscountUtil();
        $settlementCtrl = app(MonthlySettlementController::class);
        $paymentCtrl = app(TransactionPaymentController::class);
        $monthKey = '2036-04';

        // Configure tiers on product_id ONLY (not on non_tier_product_id)
        $util->syncProductTiers($ctx['business_id'], $ctx['product_id'], [
            ['min_qty' => 1, 'max_qty' => 30, 'discount_percentage' => 10, 'effective_from' => '2036-04-01'],
            ['min_qty' => 31, 'max_qty' => null, 'discount_percentage' => 20, 'effective_from' => '2036-04-01'],
        ], $ctx['user_id']);

        // Create Received purchase for supplier1 (20 * 1000 = 20,000 -> 10% -> net 18,000 PROVISIONAL)
        $txProv = Transaction::create([
            'business_id' => $ctx['business_id'],
            'location_id' => $ctx['location_id'],
            'contact_id' => $ctx['supplier1_id'],
            'ref_no' => 'PO-SETTLE-1',
            'type' => 'purchase',
            'status' => 'received',
            'payment_status' => 'due',
            'transaction_date' => '2036-04-10 10:00:00',
            'total_before_tax' => 20000,
            'final_total' => 20000,
            'created_by' => $ctx['user_id'],
        ]);
        PurchaseLine::create([
            'transaction_id' => $txProv->id,
            'product_id' => $ctx['product_id'],
            'variation_id' => $ctx['variation_id'],
            'quantity' => 20,
            'pp_without_discount' => 1000,
            'base_unit_price' => 1000,
            'purchase_price' => 1000,
            'purchase_price_inc_tax' => 1000,
            'item_tax' => 0,
        ]);

        $util->recalculateForAffectedPairs($ctx['business_id'], [
            ['product_id' => $ctx['product_id'], 'month' => $monthKey],
        ]);
        $txProv->refresh();
        $this->assertEquals(18000.0, (float) $txProv->final_total);

        // 1. addPayment AJAX must be strictly blocked while PROVISIONAL
        $addReq = Request::create('/payments/add_payment/' . $txProv->id, 'GET', [], [], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
        $addReq->setLaravelSession(app('session')->driver());
        app()->instance('request', $addReq);
        $addJson = json_decode($paymentCtrl->addPayment($txProv->id), true);
        $this->assertEquals('provisional_blocked', $addJson['status']);

        // 1b. getPayContactDue modal also displays Payment Blocked warning while PROVISIONAL
        $payModalReq = Request::create('/payments/pay-contact-due/' . $ctx['supplier1_id'], 'GET', ['type' => 'purchase'], [], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
        $payModalReq->setLaravelSession(app('session')->driver());
        app()->instance('request', $payModalReq);
        $payModalHtml = $paymentCtrl->getPayContactDue($ctx['supplier1_id'])->render();
        $this->assertStringContainsString('Payment Blocked', $payModalHtml);
        $this->assertStringContainsString($monthKey, $payModalHtml);

        // 2. postPayContactDue must be strictly blocked while PROVISIONAL
        $payDate = \Carbon\Carbon::create(2036, 4, 30, 17, 0)->format(($ctx['business']->date_format ?: 'm/d/Y') . ((int) $ctx['business']->time_format === 12 ? ' h:i A' : ' H:i'));
        $payDueReq = Request::create('/payments/pay-contact-due', 'POST', [
            'contact_id' => $ctx['supplier1_id'],
            'due_payment_type' => 'purchase',
            'amount' => '18000',
            'method' => 'cash',
            'paid_on' => $payDate,
        ]);
        $payDueReq->setLaravelSession(app('session')->driver());
        app()->instance('request', $payDueReq);
        $paymentCtrl->postPayContactDue($payDueReq);
        $this->assertFalse(session('status')['success']);
        $this->assertStringContainsString('2036-04', session('status')['msg']);

        // 3. Non-tiered purchase for a supplier without PROVISIONAL lines MUST stay payable!
        if ($ctx['supplier2_id']) {
            $txStd = Transaction::create([
                'business_id' => $ctx['business_id'],
                'location_id' => $ctx['location_id'],
                'contact_id' => $ctx['supplier2_id'],
                'ref_no' => 'PO-STD-1',
                'type' => 'purchase',
                'status' => 'received',
                'payment_status' => 'due',
                'transaction_date' => '2036-04-12 10:00:00',
                'total_before_tax' => 3000,
                'final_total' => 3000,
                'created_by' => $ctx['user_id'],
            ]);
            PurchaseLine::create([
                'transaction_id' => $txStd->id,
                'product_id' => $ctx['non_tier_product_id'],
                'variation_id' => $ctx['non_tier_variation_id'],
                'quantity' => 3,
                'pp_without_discount' => 1000,
                'base_unit_price' => 1000,
                'purchase_price' => 1000,
                'purchase_price_inc_tax' => 1000,
                'item_tax' => 0,
                'settlement_status' => null,
            ]);
            $addStdReq = Request::create('/payments/add_payment/' . $txStd->id, 'GET', [], [], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
            $addStdReq->setLaravelSession(app('session')->driver());
            app()->instance('request', $addStdReq);
            $addStdJson = json_decode($paymentCtrl->addPayment($txStd->id), true);
            $this->assertEquals('due', $addStdJson['status']);
        }

        // 4. Settle month via MonthlySettlementController::settle
        $settleReq = Request::create('/monthly-settlements/settle', 'POST', ['month' => $monthKey]);
        $settleReq->setLaravelSession(app('session')->driver());
        app()->instance('request', $settleReq);
        $settlementCtrl->settle($settleReq);
        $this->assertEquals(1, session('status')['success']);

        // Render Monthly Settlement screen cleanly
        $idxReq = Request::create('/monthly-settlements', 'GET', ['month' => $monthKey]);
        $idxReq->setLaravelSession(app('session')->driver());
        app()->instance('request', $idxReq);
        $viewHtml = $settlementCtrl->index($idxReq)->render();
        $this->assertStringContainsString('SETTLED', $viewHtml);
        $this->assertStringContainsString('18000', $viewHtml);

        // 5. After settling, addPayment is now unblocked ('due')!
        $addAfterReq = Request::create('/payments/add_payment/' . $txProv->id, 'GET', [], [], [], ['HTTP_X-Requested-With' => 'XMLHttpRequest']);
        $addAfterReq->setLaravelSession(app('session')->driver());
        app()->instance('request', $addAfterReq);
        $addAfterJson = json_decode($paymentCtrl->addPayment($txProv->id), true);
        $this->assertEquals('due', $addAfterJson['status']);
    }
}
