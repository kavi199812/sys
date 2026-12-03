<?php

namespace App\Http\Controllers;

use App\BusinessLocation;
use App\Product;
use App\ProductSerialNumber;
use App\Utils\SerialNumberUtil;
use Illuminate\Http\Request;

class SerialNumberController extends Controller
{
    /**
     * Serial number lookup and search page.
     */
    public function index(Request $request)
    {
        if (! auth()->user()->can('product.view') && ! auth()->user()->can('sell.view') && ! auth()->user()->can('purchase.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');
        $search = $request->input('q');
        $filters = [
            'status' => $request->input('status'),
            'location_id' => $request->input('location_id'),
            'product_id' => $request->input('product_id'),
        ];

        $serialUtil = new SerialNumberUtil();
        $serials = $serialUtil->searchSerials($business_id, $search, $filters, 25);

        $locations = BusinessLocation::forDropdown($business_id, true);
        $products = Product::where('business_id', $business_id)
            ->where('enable_serial_number', 1)
            ->orderBy('name')
            ->pluck('name', 'id');

        $statuses = [
            ProductSerialNumber::STATUS_IN_STOCK => 'In Stock',
            ProductSerialNumber::STATUS_SOLD => 'Sold',
            ProductSerialNumber::STATUS_RETURNED_TO_SUPPLIER => 'Returned to Supplier',
            ProductSerialNumber::STATUS_ADJUSTED => 'Adjusted',
        ];

        return view('serial_numbers.index', compact('serials', 'locations', 'products', 'statuses', 'search', 'filters'));
    }

    /**
     * Show detailed status, purchase, sale, warranty, and audit timeline for a serial number.
     */
    public function show(Request $request, $id)
    {
        if (! auth()->user()->can('product.view') && ! auth()->user()->can('sell.view') && ! auth()->user()->can('purchase.view')) {
            abort(403, 'Unauthorized action.');
        }

        $business_id = $request->session()->get('user.business_id');

        $serial = ProductSerialNumber::with([
            'product.warranty',
            'variation.product_variation',
            'location',
            'purchase_transaction.contact',
            'purchase_line',
            'sell_transaction.contact',
            'sell_line.warranties',
            'return_transaction',
            'histories.from_location',
            'histories.to_location',
            'histories.transaction',
            'histories.creator',
        ])
            ->where('business_id', $business_id)
            ->findOrFail($id);

        return view('serial_numbers.show', compact('serial'));
    }

    /**
     * AJAX endpoint returning available serial numbers for POS / Direct Sell / Stock Transfer selection.
     */
    public function getAvailableSerials(Request $request)
    {
        $business_id = $request->session()->get('user.business_id');
        $location_id = (int) $request->input('location_id');
        $variation_id = (int) $request->input('variation_id');
        $search = $request->input('q');
        $sell_transaction_id = (int) $request->input('sell_transaction_id', 0);

        $query = ProductSerialNumber::where('business_id', $business_id)
            ->where('variation_id', $variation_id)
            ->where(function ($q) use ($location_id, $sell_transaction_id) {
                $q->where(function ($sq) use ($location_id) {
                    $sq->where('location_id', $location_id)
                        ->where('status', ProductSerialNumber::STATUS_IN_STOCK);
                });

                // When editing an existing final sale, include serials already attached to that sale
                if ($sell_transaction_id > 0) {
                    $q->orWhere(function ($eq) use ($sell_transaction_id) {
                        $eq->where('sell_transaction_id', $sell_transaction_id)
                            ->where('status', ProductSerialNumber::STATUS_SOLD);
                    });
                }
            });

        if (! empty($search)) {
            $query->where('serial_number', 'like', '%' . trim($search) . '%');
        }

        $serials = $query->orderBy('id', 'asc')
            ->limit(200)
            ->get(['id', 'serial_number', 'status', 'purchase_transaction_id', 'created_at']);

        return response()->json([
            'success' => true,
            'serials' => $serials,
        ]);
    }
}
