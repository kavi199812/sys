<?php

namespace App\Utils;

use App\Contact;
use App\ContactDueOffset;
use App\Transaction;
use App\TransactionPayment;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class DueOffsetUtil
{
    public const METHOD_CONTRA_OFFSET = 'contra_offset';

    /**
     * Get live Supplier Payable Due, Customer Receivable Due, Max Offset, and Provisional status
     * for a single contact configured with type = 'both'.
     *
     * @param  int  $businessId
     * @param  int  $contactId
     * @return array<string, mixed>
     */
    public function getBothContactSummary(int $businessId, int $contactId): array
    {
        $contact = Contact::where('business_id', $businessId)
            ->where('id', $contactId)
            ->firstOrFail();

        if ($contact->type !== 'both') {
            throw new \InvalidArgumentException(__('lang_v1.due_offset_requires_both_contact'));
        }

        $supplierTx = $this->fetchUnpaidTransactions($businessId, $contactId, 'purchase', false);
        $customerTx = $this->fetchUnpaidTransactions($businessId, $contactId, 'sell', false);

        $supplierDue = $this->sumRemainingDue($supplierTx);
        $customerDue = $this->sumRemainingDue($customerTx);
        $provisionalMonths = (new MonthlyVolumeDiscountUtil())->getProvisionalMonthsForSupplier($businessId, $contactId);

        return [
            'contact' => $contact,
            'supplier_due' => round($supplierDue, 4),
            'customer_due' => round($customerDue, 4),
            'max_offset' => round(min($supplierDue, $customerDue), 4),
            'provisional_months' => $provisionalMonths,
            'unpaid_purchase_count' => $supplierTx->count(),
            'unpaid_sell_count' => $customerTx->count(),
        ];
    }

    /**
     * Apply a manual contra offset between a `both` contact's Supplier Due and Customer Due.
     *
     * @param  int  $businessId
     * @param  int  $contactId
     * @param  float  $amount
     * @param  string  $offsetDate
     * @param  string|null  $note
     * @param  int|null  $userId
     * @return \App\ContactDueOffset
     *
     * @throws \InvalidArgumentException
     */
    public function applyOffset(
        int $businessId,
        int $contactId,
        float $amount,
        string $offsetDate,
        ?string $note = null,
        ?int $userId = null
    ): ContactDueOffset {
        $amount = round($amount, 4);
        if ($amount <= 0) {
            throw new \InvalidArgumentException(__('lang_v1.due_offset_amount_positive'));
        }

        return DB::transaction(function () use ($businessId, $contactId, $amount, $offsetDate, $note, $userId) {
            $contact = Contact::where('business_id', $businessId)
                ->where('id', $contactId)
                ->lockForUpdate()
                ->firstOrFail();

            if ($contact->type !== 'both') {
                throw new \InvalidArgumentException(__('lang_v1.due_offset_requires_both_contact'));
            }

            $provisionalMonths = (new MonthlyVolumeDiscountUtil())->getProvisionalMonthsForSupplier($businessId, $contactId);
            if (! empty($provisionalMonths)) {
                throw new \InvalidArgumentException(
                    'Offset blocked: This supplier has unsettled PROVISIONAL monthly volume-discount purchases in: '
                    . implode(', ', $provisionalMonths)
                    . '. Please confirm & settle those month(s) first.'
                );
            }

            $supplierTx = $this->fetchUnpaidTransactions($businessId, $contactId, 'purchase', true);
            $customerTx = $this->fetchUnpaidTransactions($businessId, $contactId, 'sell', true);

            $supplierDue = round($this->sumRemainingDue($supplierTx), 4);
            $customerDue = round($this->sumRemainingDue($customerTx), 4);
            $maxAllowed = round(min($supplierDue, $customerDue), 4);

            if ($amount > $maxAllowed + 0.0001) {
                throw new \InvalidArgumentException(
                    'Offset amount exceeds maximum offsettable due (' . number_format($maxAllowed, 2) . ').'
                );
            }

            $offset = ContactDueOffset::create([
                'business_id' => $businessId,
                'offset_ref_no' => 'DO-PENDING',
                'contact_id' => $contactId,
                'amount' => $amount,
                'offset_date' => $offsetDate,
                'note' => $note ? trim($note) : null,
                'created_by' => $userId,
            ]);

            $offset->offset_ref_no = 'DO-' . str_pad((string) $offset->id, 5, '0', STR_PAD_LEFT);
            $offset->save();

            $transactionUtil = app(TransactionUtil::class);
            $paymentNote = 'Contra / Due Offset #' . $offset->offset_ref_no
                . (! empty($offset->note) ? ' - ' . $offset->note : '');

            $this->distributeOffsetPayments(
                $transactionUtil,
                $supplierTx,
                $amount,
                $offset,
                $offsetDate,
                $paymentNote,
                $userId,
                'debit',
                'purchase_payment'
            );

            $this->distributeOffsetPayments(
                $transactionUtil,
                $customerTx,
                $amount,
                $offset,
                $offsetDate,
                $paymentNote,
                $userId,
                'credit',
                'sell_payment'
            );

            return $offset->fresh(['contact', 'created_by_user', 'payments']);
        });
    }

    /**
     * Reverse and delete a due offset, removing both sides' offset payments and recalculating statuses.
     *
     * @param  int  $businessId
     * @param  int  $offsetId
     * @return void
     */
    public function deleteOffset(int $businessId, int $offsetId): void
    {
        DB::transaction(function () use ($businessId, $offsetId) {
            $offset = ContactDueOffset::where('business_id', $businessId)
                ->lockForUpdate()
                ->findOrFail($offsetId);

            $payments = TransactionPayment::where('business_id', $businessId)
                ->where('due_offset_id', $offset->id)
                ->get();

            $affectedTransactionIds = $payments->pluck('transaction_id')
                ->filter()
                ->unique()
                ->values()
                ->all();

            if ($payments->isNotEmpty()) {
                TransactionPayment::whereIn('id', $payments->pluck('id')->all())->delete();
            }

            $transactionUtil = app(TransactionUtil::class);
            foreach ($affectedTransactionIds as $txId) {
                $transactionUtil->updatePaymentStatus((int) $txId);
            }

            $offset->delete();
        });
    }

    /**
     * Fetch unpaid received purchases or final sales for a contact with optional row-level lock.
     */
    protected function fetchUnpaidTransactions(int $businessId, int $contactId, string $type, bool $lock): Collection
    {
        $query = Transaction::where('business_id', $businessId)
            ->where('contact_id', $contactId)
            ->where('type', $type)
            ->where('payment_status', '!=', 'paid')
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc');

        if ($type === 'purchase') {
            $query->where('status', 'received');
        } elseif ($type === 'sell') {
            $query->where('status', 'final');
        }

        if ($lock) {
            $query->lockForUpdate();
        }

        $transactions = $query->get();
        if ($transactions->isEmpty()) {
            return collect();
        }

        $paidByTx = TransactionPayment::whereIn('transaction_id', $transactions->pluck('id')->all())
            ->select('transaction_id', DB::raw('SUM(IF(is_return = 0, amount, amount * -1)) as paid'))
            ->groupBy('transaction_id')
            ->pluck('paid', 'transaction_id');

        return $transactions->map(function ($tx) use ($paidByTx) {
            $paid = (float) ($paidByTx[$tx->id] ?? 0);
            $due = max(0.0, round((float) $tx->final_total - $paid, 4));
            $tx->setAttribute('_remaining_due', $due);

            return $tx;
        })->filter(function ($tx) {
            return (float) $tx->getAttribute('_remaining_due') > 0.0001;
        })->values();
    }

    protected function sumRemainingDue(Collection $transactions): float
    {
        return (float) $transactions->sum(function ($tx) {
            return (float) $tx->getAttribute('_remaining_due');
        });
    }

    /**
     * Allocate an offset amount FIFO across unpaid transactions on one side (purchase or sell).
     */
    protected function distributeOffsetPayments(
        TransactionUtil $transactionUtil,
        Collection $transactions,
        float $amount,
        ContactDueOffset $offset,
        string $offsetDate,
        string $note,
        ?int $userId,
        string $paymentType,
        string $refPrefixType
    ): void {
        $remaining = round($amount, 4);

        foreach ($transactions as $tx) {
            if ($remaining <= 0.0001) {
                break;
            }

            $due = (float) $tx->getAttribute('_remaining_due');
            if ($due <= 0.0001) {
                continue;
            }

            $applyAmount = round(min($remaining, $due), 4);
            $refCount = $transactionUtil->setAndGetReferenceCount($refPrefixType, $offset->business_id);
            $paymentRefNo = $transactionUtil->generateReferenceNumber($refPrefixType, $refCount, $offset->business_id);

            TransactionPayment::create([
                'transaction_id' => $tx->id,
                'business_id' => $offset->business_id,
                'is_return' => 0,
                'amount' => $applyAmount,
                'method' => self::METHOD_CONTRA_OFFSET,
                'payment_type' => $paymentType,
                'paid_on' => $offsetDate,
                'created_by' => $userId,
                'payment_for' => $offset->contact_id,
                'due_offset_id' => $offset->id,
                'payment_ref_no' => $paymentRefNo,
                'note' => $note,
                'account_id' => null,
            ]);

            $transactionUtil->updatePaymentStatus($tx->id, $tx->final_total);
            $remaining = round($remaining - $applyAmount, 4);
        }

        if ($remaining > 0.01) {
            throw new \InvalidArgumentException('Failed to allocate full due offset amount across unpaid transactions.');
        }
    }
}
