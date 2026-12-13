<?php

namespace Tests\Feature;

use App\Business;
use App\BusinessLocation;
use App\Contact;
use App\ContactDueOffset;
use App\ItemDiscountTier;
use App\PurchaseLine;
use App\Transaction;
use App\TransactionPayment;
use App\User;
use App\Utils\DueOffsetUtil;
use App\Utils\MonthlyVolumeDiscountUtil;
use App\Variation;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\URL;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class ContactDueOffsetTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        URL::forceRootUrl('http://localhost');
        $_SERVER['REMOTE_ADDR'] = $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
        $_SERVER['HTTP_USER_AGENT'] = $_SERVER['HTTP_USER_AGENT'] ?? 'PHPUnit';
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
        $variation = $business ? Variation::join('products as p', 'variations.product_id', '=', 'p.id')
            ->where('p.business_id', $business->id)
            ->select('variations.*')
            ->first() : null;

        if (! $business || ! $location || ! $user || ! $variation) {
            $this->markTestSkipped('Insufficient seed data for DueOffset test.');
        }

        $adminRole = Role::firstOrCreate(['name' => 'Admin#' . $business->id, 'guard_name' => 'web']);
        if (! $user->hasRole($adminRole->name)) {
            $user->assignRole($adminRole->name);
        }

        $this->actingAs($user);

        $bothContact = Contact::create([
            'business_id' => $business->id,
            'type' => 'both',
            'name' => 'Both Partner Co ' . uniqid(),
            'supplier_business_name' => 'Partner Electronics',
            'contact_id' => 'BOTH-' . uniqid(),
            'mobile' => '0770000111',
            'created_by' => $user->id,
        ]);

        return [$business, $location, $user, $variation, $bothContact];
    }

    public function test_apply_and_reverse_contra_offset_updates_purchase_and_sell_dues_and_blocks_half_delete()
    {
        [$business, $location, $user, $variation, $bothContact] = $this->seedContext();
        $util = app(DueOffsetUtil::class);

        $p1 = Transaction::create([
            'business_id' => $business->id,
            'location_id' => $location->id,
            'type' => 'purchase',
            'status' => 'received',
            'payment_status' => 'due',
            'contact_id' => $bothContact->id,
            'ref_no' => 'PO-OFF-1',
            'transaction_date' => '2026-12-01 10:00:00',
            'total_before_tax' => 6000,
            'final_total' => 6000,
            'created_by' => $user->id,
        ]);

        $p2 = Transaction::create([
            'business_id' => $business->id,
            'location_id' => $location->id,
            'type' => 'purchase',
            'status' => 'received',
            'payment_status' => 'due',
            'contact_id' => $bothContact->id,
            'ref_no' => 'PO-OFF-2',
            'transaction_date' => '2026-12-02 10:00:00',
            'total_before_tax' => 4000,
            'final_total' => 4000,
            'created_by' => $user->id,
        ]);

        $s1 = Transaction::create([
            'business_id' => $business->id,
            'location_id' => $location->id,
            'type' => 'sell',
            'status' => 'final',
            'payment_status' => 'due',
            'contact_id' => $bothContact->id,
            'invoice_no' => 'INV-OFF-1',
            'transaction_date' => '2026-12-03 10:00:00',
            'total_before_tax' => 7500,
            'final_total' => 7500,
            'created_by' => $user->id,
        ]);

        // Verify live summary endpoint
        $summaryRes = $this->actingAs($user)
            ->getJson(route('due-offsets.summary', [$bothContact->id]));
        $summaryRes->assertStatus(200)
            ->assertJson([
                'success' => true,
                'supplier_due' => 10000,
                'customer_due' => 7500,
                'max_offset' => 7500,
            ]);

        // Over-offset should fail
        try {
            $util->applyOffset($business->id, $bothContact->id, 8000, '2026-12-10 12:00:00', 'Too high', $user->id);
            $this->fail('Expected over-offset to throw InvalidArgumentException.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('7,500.00', $e->getMessage());
        }

        // Apply Rs. 7,000 contra offset -> P1 paid (6,000), P2 partial (1,000), S1 partial (7,000)
        $offset = $util->applyOffset($business->id, $bothContact->id, 7000, '2026-12-10 12:00:00', 'Monthly contra', $user->id);

        $this->assertStringStartsWith('DO-', $offset->offset_ref_no);
        $this->assertEquals(7000.0, $offset->amount);
        $this->assertEquals('paid', $p1->fresh()->payment_status);
        $this->assertEquals('partial', $p2->fresh()->payment_status);
        $this->assertEquals('partial', $s1->fresh()->payment_status);

        $payments = TransactionPayment::where('due_offset_id', $offset->id)->get();
        $this->assertCount(3, $payments);
        foreach ($payments as $tp) {
            $this->assertEquals('contra_offset', $tp->method);
            $this->assertNull($tp->account_id);
        }

        // Single-side deletion via TransactionPaymentController must be blocked
        $delSingle = $this->actingAs($user)
            ->withHeaders(['X-Requested-With' => 'XMLHttpRequest'])
            ->delete(action([\App\Http\Controllers\TransactionPaymentController::class, 'destroy'], [$payments->first()->id]));
        $delSingle->assertStatus(200)
            ->assertJson(['success' => false]);

        // Ledger and View Payments show Contra / Due Offset cleanly
        $ledgerRes = $this->actingAs($user)
            ->get('/contacts/ledger?contact_id=' . $bothContact->id . '&start_date=2026-12-01&end_date=2026-12-31&format=format_1');
        $ledgerRes->assertStatus(200);
        $ledgerRes->assertSee('Contra / Due Offset');

        // Contact View displays Due Offsets (Contra) button for 'both' contact
        $contactShowRes = $this->actingAs($user)
            ->withHeaders(['X-Requested-With' => ''])
            ->get('/contacts/' . $bothContact->id);
        $contactShowRes->assertStatus(200);
        $contactShowRes->assertSee('Due Offsets (Contra)');

        // Due Offsets UI page loads and lists the offset
        $indexRes = $this->actingAs($user)
            ->withHeaders(['X-Requested-With' => ''])
            ->get(route('due-offsets.index', ['contact_id' => $bothContact->id]));
        $indexRes->assertStatus(200);
        $indexRes->assertSee($offset->offset_ref_no);

        // Reverse via DELETE /due-offsets/{id}
        $revRes = $this->actingAs($user)
            ->withHeaders(['X-Requested-With' => ''])
            ->delete(route('due-offsets.destroy', [$offset->id]));
        $revRes->assertRedirect(route('due-offsets.index'));

        $this->assertNull(ContactDueOffset::find($offset->id));
        $this->assertEquals(0, TransactionPayment::where('due_offset_id', $offset->id)->count());
        $this->assertEquals('due', $p1->fresh()->payment_status);
        $this->assertEquals('due', $p2->fresh()->payment_status);
        $this->assertEquals('due', $s1->fresh()->payment_status);
    }

    public function test_offset_blocks_non_both_contacts_and_provisional_monthly_discount_suppliers()
    {
        [$business, $location, $user, $variation, $bothContact] = $this->seedContext();
        $util = app(DueOffsetUtil::class);

        $customerOnly = Contact::create([
            'business_id' => $business->id,
            'type' => 'customer',
            'name' => 'Customer Only ' . uniqid(),
            'contact_id' => 'CUST-' . uniqid(),
            'mobile' => '0770000222',
            'created_by' => $user->id,
        ]);

        try {
            $util->getBothContactSummary($business->id, $customerOnly->id);
            $this->fail('Expected non-both contact to be rejected.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('Both', $e->getMessage());
        }

        // Configure tier on product and add PROVISIONAL purchase for $bothContact
        ItemDiscountTier::create([
            'business_id' => $business->id,
            'product_id' => $variation->product_id,
            'min_qty' => 1,
            'max_qty' => null,
            'discount_percentage' => 10,
            'effective_from' => '2026-12-01',
            'effective_to' => null,
            'created_by' => $user->id,
        ]);

        $provPurchase = Transaction::create([
            'business_id' => $business->id,
            'location_id' => $location->id,
            'type' => 'purchase',
            'status' => 'received',
            'payment_status' => 'due',
            'contact_id' => $bothContact->id,
            'ref_no' => 'PO-PROV-1',
            'transaction_date' => '2026-12-05 10:00:00',
            'total_before_tax' => 9000,
            'final_total' => 9000,
            'created_by' => $user->id,
        ]);

        PurchaseLine::create([
            'transaction_id' => $provPurchase->id,
            'product_id' => $variation->product_id,
            'variation_id' => $variation->id,
            'quantity' => 10,
            'pp_without_discount' => 1000,
            'discount_percent' => 10,
            'purchase_price' => 900,
            'purchase_price_inc_tax' => 900,
            'base_unit_price' => 1000,
            'applied_discount_percentage' => 10,
            'discount_amount_per_unit' => 100,
            'discount_amount_line' => 1000,
            'final_unit_cost' => 900,
            'final_line_total' => 9000,
            'settlement_status' => 'PROVISIONAL',
        ]);

        Transaction::create([
            'business_id' => $business->id,
            'location_id' => $location->id,
            'type' => 'sell',
            'status' => 'final',
            'payment_status' => 'due',
            'contact_id' => $bothContact->id,
            'invoice_no' => 'INV-PROV-1',
            'transaction_date' => '2026-12-06 10:00:00',
            'total_before_tax' => 5000,
            'final_total' => 5000,
            'created_by' => $user->id,
        ]);

        try {
            $util->applyOffset($business->id, $bothContact->id, 1000, '2026-12-10 12:00:00', null, $user->id);
            $this->fail('Expected PROVISIONAL purchase to block contra offset.');
        } catch (\InvalidArgumentException $e) {
            $this->assertStringContainsString('PROVISIONAL', $e->getMessage());
            $this->assertStringContainsString('2026-12', $e->getMessage());
        }

        // Settle 2026-12, then offset succeeds
        app(MonthlyVolumeDiscountUtil::class)->settleMonth($business->id, '2026-12', $user->id);
        $offset = $util->applyOffset($business->id, $bothContact->id, 2000, '2026-12-31 12:00:00', 'Settled month offset', $user->id);
        $this->assertEquals(2000.0, $offset->amount);
    }
}
