<?php

namespace App\Http\Controllers;

use App\Contact;
use App\Utils\MonthlyVolumeDiscountUtil;
use Illuminate\Http\Request;

class MonthlySettlementController extends Controller
{
    /**
     * Display the Monthly Discount Settlement & Supplier Payable summary screen.
     */
    public function index(Request $request)
    {
        if (! auth()->user()->can('purchase.view') && ! auth()->user()->can('purchase.payments') && ! auth()->user()->can('purchase.update')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = (int) $request->session()->get('user.business_id');
        $month = (string) $request->input('month', date('Y-m'));
        if (! preg_match('/^\d{4}-\d{2}$/', $month)) {
            $month = date('Y-m');
        }

        $contact_id = $request->filled('contact_id') ? (int) $request->input('contact_id') : null;

        $monthlyUtil = new MonthlyVolumeDiscountUtil();
        $summary = $monthlyUtil->getMonthlySummary($business_id, $month, $contact_id);
        $suppliers = Contact::suppliersDropdown($business_id, false);

        return view('monthly_settlements.index', compact('summary', 'month', 'contact_id', 'suppliers'));
    }

    /**
     * Confirm and lock (SETTLE) a calendar month's discounts and payables.
     */
    public function settle(Request $request)
    {
        if (! auth()->user()->can('purchase.update') && ! auth()->user()->can('purchase.payments') && ! auth()->user()->can('purchase.create')) {
            abort(403, 'Unauthorized action.');
        }

        $request->validate([
            'month' => ['required', 'regex:/^\d{4}-\d{2}$/'],
        ]);

        $business_id = (int) $request->session()->get('user.business_id');
        $month = (string) $request->input('month');

        try {
            $monthlyUtil = new MonthlyVolumeDiscountUtil();
            $monthlyUtil->settleMonth($business_id, $month, auth()->id());

            return redirect()
                ->route('monthly-settlements.index', ['month' => $month])
                ->with('status', [
                    'success' => 1,
                    'msg' => "Month {$month} has been settled and locked. Supplier payables are ready for month-end payment.",
                ]);
        } catch (\InvalidArgumentException $e) {
            return redirect()
                ->route('monthly-settlements.index', ['month' => $month])
                ->with('status', [
                    'success' => 0,
                    'msg' => $e->getMessage(),
                ]);
        } catch (\Exception $e) {
            \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());

            return redirect()
                ->route('monthly-settlements.index', ['month' => $month])
                ->with('status', [
                    'success' => 0,
                    'msg' => __('messages.something_went_wrong'),
                ]);
        }
    }
}
