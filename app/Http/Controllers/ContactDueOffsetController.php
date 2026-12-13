<?php

namespace App\Http\Controllers;

use App\Contact;
use App\ContactDueOffset;
use App\Utils\DueOffsetUtil;
use App\Utils\Util;
use Carbon\Carbon;
use Illuminate\Http\Request;

class ContactDueOffsetController extends Controller
{
    protected $commonUtil;

    protected $dueOffsetUtil;

    public function __construct(Util $commonUtil, DueOffsetUtil $dueOffsetUtil)
    {
        $this->commonUtil = $commonUtil;
        $this->dueOffsetUtil = $dueOffsetUtil;
    }

    protected function authorizeOffsetAccess(): void
    {
        $user = auth()->user();
        if (empty($user)) {
            abort(403, 'Unauthorized action.');
        }

        if (
            ! $this->commonUtil->is_admin($user) &&
            ! ($user->can('purchase.payments') && $user->can('sell.payments'))
        ) {
            abort(403, 'Unauthorized action.');
        }
    }

    public function index(Request $request)
    {
        $this->authorizeOffsetAccess();

        $businessId = (int) $request->session()->get('user.business_id');
        $bothContacts = Contact::where('business_id', $businessId)
            ->where('type', 'both')
            ->orderBy('name')
            ->get();

        $contactDropdown = $bothContacts->mapWithKeys(function ($c) {
            $label = $c->name;
            if (! empty($c->supplier_business_name)) {
                $label .= ' (' . $c->supplier_business_name . ')';
            }

            return [$c->id => $label];
        })->all();

        $selectedContactId = (int) $request->query('contact_id', 0);
        if ($selectedContactId > 0 && ! array_key_exists($selectedContactId, $contactDropdown)) {
            $selectedContactId = 0;
        }
        if ($selectedContactId === 0 && ! empty($contactDropdown)) {
            $selectedContactId = (int) array_key_first($contactDropdown);
        }

        $summary = null;
        if ($selectedContactId > 0) {
            $summary = $this->dueOffsetUtil->getBothContactSummary($businessId, $selectedContactId);
        }

        $offsets = ContactDueOffset::where('business_id', $businessId)
            ->with(['contact', 'created_by_user'])
            ->orderByDesc('offset_date')
            ->orderByDesc('id')
            ->paginate(25);

        $defaultOffsetDate = Carbon::now()->format('Y-m-d\TH:i');

        return view('contact_due_offsets.index', compact(
            'contactDropdown',
            'selectedContactId',
            'summary',
            'offsets',
            'defaultOffsetDate'
        ));
    }

    public function summary(Request $request, $contactId)
    {
        $this->authorizeOffsetAccess();

        $businessId = (int) $request->session()->get('user.business_id');

        try {
            $summary = $this->dueOffsetUtil->getBothContactSummary($businessId, (int) $contactId);

            return response()->json([
                'success' => true,
                'supplier_due' => $summary['supplier_due'],
                'customer_due' => $summary['customer_due'],
                'max_offset' => $summary['max_offset'],
                'provisional_months' => $summary['provisional_months'],
                'unpaid_purchase_count' => $summary['unpaid_purchase_count'],
                'unpaid_sell_count' => $summary['unpaid_sell_count'],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'msg' => $e->getMessage(),
            ], 422);
        }
    }

    public function store(Request $request)
    {
        $this->authorizeOffsetAccess();

        $notAllowed = $this->commonUtil->notAllowedInDemo();
        if (! empty($notAllowed)) {
            return $notAllowed;
        }

        $request->validate([
            'contact_id' => 'required|integer',
            'amount' => 'required',
            'offset_date' => 'required|string',
            'note' => 'nullable|string|max:1000',
        ]);

        $businessId = (int) $request->session()->get('user.business_id');
        $contactId = (int) $request->input('contact_id');
        $amount = (float) $this->commonUtil->num_uf($request->input('amount'));

        $rawDate = trim((string) $request->input('offset_date'));
        try {
            if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2}(:\d{2})?)?$/', $rawDate)) {
                $offsetDate = Carbon::parse($rawDate)->toDateTimeString();
            } else {
                $offsetDate = $this->commonUtil->uf_date($rawDate, true);
            }
        } catch (\Throwable $e) {
            $offsetDate = Carbon::now()->toDateTimeString();
        }

        try {
            $this->dueOffsetUtil->applyOffset(
                $businessId,
                $contactId,
                $amount,
                $offsetDate,
                $request->input('note'),
                (int) auth()->id()
            );

            return redirect()
                ->route('due-offsets.index', ['contact_id' => $contactId])
                ->with('status', [
                    'success' => 1,
                    'msg' => __('lang_v1.due_offset_applied_success'),
                ]);
        } catch (\InvalidArgumentException $e) {
            return redirect()
                ->route('due-offsets.index', ['contact_id' => $contactId])
                ->withInput()
                ->with('status', [
                    'success' => 0,
                    'msg' => $e->getMessage(),
                ]);
        } catch (\Throwable $e) {
            \Log::emergency('File:' . $e->getFile() . 'Line:' . $e->getLine() . 'Message:' . $e->getMessage());

            return redirect()
                ->route('due-offsets.index', ['contact_id' => $contactId])
                ->withInput()
                ->with('status', [
                    'success' => 0,
                    'msg' => $e->getMessage(),
                ]);
        }
    }

    public function destroy(Request $request, $id)
    {
        $this->authorizeOffsetAccess();

        $notAllowed = $this->commonUtil->notAllowedInDemo();
        if (! empty($notAllowed)) {
            return $notAllowed;
        }

        $businessId = (int) $request->session()->get('user.business_id');

        try {
            $this->dueOffsetUtil->deleteOffset($businessId, (int) $id);

            $output = [
                'success' => 1,
                'msg' => __('lang_v1.due_offset_deleted_success'),
            ];
        } catch (\Throwable $e) {
            $output = [
                'success' => 0,
                'msg' => $e->getMessage(),
            ];
        }

        if ($request->ajax()) {
            return response()->json($output);
        }

        return redirect()
            ->route('due-offsets.index')
            ->with('status', $output);
    }
}
