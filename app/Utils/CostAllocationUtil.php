<?php

namespace App\Utils;

use App\PurchaseLine;
use App\Transaction;

class CostAllocationUtil extends Util
{
    /**
     * Pure calculation for conditional proportional cost allocation.
     *
     * Rules:
     * - If NO line has is_free = true, returns applied=false and leaves all lines untouched.
     * - If >= 1 line has is_free = true, allocates the paid purchase total proportionally
     *   across all lines based on each line's reference value (qty * reference_unit_cost),
     *   applying a deterministic rounding adjustment to eliminate cent/decimal drift.
     *
     * @param  array  $lines  Each element: [
     *                        'id' => mixed,
     *                        'quantity' => float,
     *                        'is_free' => bool,
     *                        'pp_without_discount' => float,
     *                        'purchase_price' => float,
     *                        'purchase_price_inc_tax' => float,
     *                        'item_tax' => float,
     *                        'reference_unit_cost' => float|null,
     *                        ]
     * @param  int  $precision
     * @return array{applied: bool, lines: array, meta: array|null}
     */
    public function calculateAllocation(array $lines, int $precision = 4): array
    {
        $hasFreeItems = false;
        foreach ($lines as $line) {
            if (! empty($line['is_free'])) {
                $hasFreeItems = true;
                break;
            }
        }

        if (! $hasFreeItems) {
            return [
                'applied' => false,
                'lines' => $lines,
                'meta' => null,
            ];
        }

        $actualTotalInc = 0.0;
        $actualTotalEx = 0.0;
        $totalRefValue = 0.0;

        $prepared = [];
        foreach ($lines as $idx => $line) {
            $qty = (float) ($line['quantity'] ?? 0);
            $isFree = ! empty($line['is_free']);

            $origPpWithoutDiscount = (float) ($line['pp_without_discount'] ?? 0);
            $origEx = (float) ($line['purchase_price'] ?? 0);
            $origInc = (float) ($line['purchase_price_inc_tax'] ?? 0);

            if ($isFree) {
                $origPpWithoutDiscount = 0.0;
                $origEx = 0.0;
                $origInc = 0.0;
                $refUnit = max(0.0, (float) ($line['reference_unit_cost'] ?? 0));
            } else {
                $actualTotalInc += ($origInc * $qty);
                $actualTotalEx += ($origEx * $qty);
                $refUnit = $origInc > 0 ? $origInc : max(0.0, (float) ($line['reference_unit_cost'] ?? 0));
            }

            $refLineTotal = $refUnit * $qty;
            $totalRefValue += $refLineTotal;

            $prepared[$idx] = array_merge($line, [
                'is_free' => $isFree,
                'quantity' => $qty,
                'reference_unit_cost' => round($refUnit, $precision),
                'original_pp_without_discount' => round($origPpWithoutDiscount, $precision),
                'original_purchase_price' => round($origEx, $precision),
                'original_purchase_price_inc_tax' => round($origInc, $precision),
                '_ref_line_total' => $refLineTotal,
            ]);
        }

        $actualTotalInc = round($actualTotalInc, $precision);
        $actualTotalEx = round($actualTotalEx, $precision);

        // Guard against zero actual cost or zero total reference value
        if ($actualTotalInc <= 0 || $totalRefValue <= 0) {
            foreach ($prepared as $idx => $line) {
                $prepared[$idx]['allocated_line_total'] = 0.0;
                $prepared[$idx]['allocated_unit_cost'] = 0.0;
                $prepared[$idx]['purchase_price_inc_tax'] = 0.0;
                $prepared[$idx]['purchase_price'] = 0.0;
                $prepared[$idx]['pp_without_discount'] = 0.0;
                $prepared[$idx]['item_tax'] = 0.0;
                unset($prepared[$idx]['_ref_line_total']);
            }

            return [
                'applied' => true,
                'lines' => $prepared,
                'meta' => [
                    'actual_purchase_total_inc_tax' => $actualTotalInc,
                    'actual_purchase_total_ex_tax' => $actualTotalEx,
                    'total_reference_value' => round($totalRefValue, $precision),
                    'allocation_ratio' => 0.0,
                    'rounding_adjustment_inc_tax' => 0.0,
                    'rounding_adjustment_ex_tax' => 0.0,
                ],
            ];
        }

        $sumAllocatedInc = 0.0;
        $sumAllocatedEx = 0.0;
        $largestIdx = null;
        $largestRefTotal = -1.0;

        foreach ($prepared as $idx => $line) {
            $refTotal = $line['_ref_line_total'];
            if ($refTotal > $largestRefTotal) {
                $largestRefTotal = $refTotal;
                $largestIdx = $idx;
            }

            $share = $refTotal / $totalRefValue;
            $lineAllocInc = round($actualTotalInc * $share, $precision);
            $lineAllocEx = round($actualTotalEx * $share, $precision);

            $prepared[$idx]['_alloc_inc_total'] = $lineAllocInc;
            $prepared[$idx]['_alloc_ex_total'] = $lineAllocEx;

            $sumAllocatedInc += $lineAllocInc;
            $sumAllocatedEx += $lineAllocEx;
        }

        // Eliminate any rounding drift on line totals by adjusting the largest reference line
        $roundingDiffInc = round($actualTotalInc - $sumAllocatedInc, $precision);
        $roundingDiffEx = round($actualTotalEx - $sumAllocatedEx, $precision);

        if ($largestIdx !== null) {
            $prepared[$largestIdx]['_alloc_inc_total'] = round(
                $prepared[$largestIdx]['_alloc_inc_total'] + $roundingDiffInc,
                $precision
            );
            $prepared[$largestIdx]['_alloc_ex_total'] = round(
                $prepared[$largestIdx]['_alloc_ex_total'] + $roundingDiffEx,
                $precision
            );
        }

        foreach ($prepared as $idx => $line) {
            $qty = $line['quantity'];
            $allocIncTotal = $line['_alloc_inc_total'];
            $allocExTotal = $line['_alloc_ex_total'];

            $unitInc = $qty > 0 ? round($allocIncTotal / $qty, $precision) : 0.0;
            $unitEx = $qty > 0 ? round($allocExTotal / $qty, $precision) : 0.0;
            $unitTax = max(0.0, round($unitInc - $unitEx, $precision));

            $prepared[$idx]['allocated_line_total'] = $allocIncTotal;
            $prepared[$idx]['allocated_unit_cost'] = $unitInc;
            $prepared[$idx]['purchase_price_inc_tax'] = $unitInc;
            $prepared[$idx]['purchase_price'] = $unitEx;
            $prepared[$idx]['pp_without_discount'] = $unitEx;
            $prepared[$idx]['item_tax'] = $unitTax;

            unset(
                $prepared[$idx]['_ref_line_total'],
                $prepared[$idx]['_alloc_inc_total'],
                $prepared[$idx]['_alloc_ex_total']
            );
        }

        return [
            'applied' => true,
            'lines' => $prepared,
            'meta' => [
                'actual_purchase_total_inc_tax' => $actualTotalInc,
                'actual_purchase_total_ex_tax' => $actualTotalEx,
                'total_reference_value' => round($totalRefValue, $precision),
                'allocation_ratio' => round($actualTotalInc / $totalRefValue, 6),
                'rounding_adjustment_inc_tax' => $roundingDiffInc,
                'rounding_adjustment_ex_tax' => $roundingDiffEx,
            ],
        ];
    }

    /**
     * Conditionally apply cost allocation to a persisted purchase Transaction.
     * Should be called inside DB::transaction() after createOrUpdatePurchaseLines().
     *
     * @param  \App\Transaction  $transaction
     * @return bool  Whether allocation was applied
     */
    public function applyToTransaction(Transaction $transaction): bool
    {
        $purchaseLines = $transaction->purchase_lines()->with('variations')->get();

        if ($purchaseLines->isEmpty()) {
            $this->clearTransactionAllocationMeta($transaction);

            return false;
        }

        $inputLines = [];
        foreach ($purchaseLines as $pl) {
            $defaultRef = 0.0;
            if ($pl->variations) {
                $defaultRef = (float) ($pl->variations->dpp_inc_tax ?: $pl->variations->default_purchase_price ?: 0);
            }

            $refCost = $pl->reference_unit_cost !== null && (float) $pl->reference_unit_cost > 0
                ? (float) $pl->reference_unit_cost
                : $defaultRef;

            // Use original_* when available so re-running remains idempotent
            $ppWithoutDiscount = $pl->original_pp_without_discount !== null
                ? (float) $pl->original_pp_without_discount
                : (float) $pl->pp_without_discount;
            $purchasePrice = $pl->original_purchase_price !== null
                ? (float) $pl->original_purchase_price
                : (float) $pl->purchase_price;
            $purchasePriceIncTax = $pl->original_purchase_price_inc_tax !== null
                ? (float) $pl->original_purchase_price_inc_tax
                : (float) $pl->purchase_price_inc_tax;

            $inputLines[] = [
                'id' => $pl->id,
                'quantity' => (float) $pl->quantity,
                'is_free' => (bool) $pl->is_free,
                'pp_without_discount' => $ppWithoutDiscount,
                'purchase_price' => $purchasePrice,
                'purchase_price_inc_tax' => $purchasePriceIncTax,
                'item_tax' => (float) $pl->item_tax,
                'reference_unit_cost' => $refCost,
            ];
        }

        $result = $this->calculateAllocation($inputLines);

        if (! $result['applied']) {
            // Ensure no stale allocation metadata remains if free items were removed on edit
            foreach ($purchaseLines as $pl) {
                if ($pl->allocated_unit_cost !== null || $pl->original_purchase_price !== null) {
                    $pl->is_free = false;
                    $pl->reference_unit_cost = null;
                    $pl->original_pp_without_discount = null;
                    $pl->original_purchase_price = null;
                    $pl->original_purchase_price_inc_tax = null;
                    $pl->allocated_unit_cost = null;
                    $pl->allocated_line_total = null;
                    $pl->save();
                }
            }
            $this->clearTransactionAllocationMeta($transaction);

            return false;
        }

        $linesById = $purchaseLines->keyBy('id');
        foreach ($result['lines'] as $allocated) {
            /** @var PurchaseLine|null $pl */
            $pl = $linesById->get($allocated['id']);
            if (! $pl) {
                continue;
            }

            $pl->is_free = $allocated['is_free'];
            $pl->reference_unit_cost = $allocated['reference_unit_cost'];
            $pl->original_pp_without_discount = $allocated['original_pp_without_discount'];
            $pl->original_purchase_price = $allocated['original_purchase_price'];
            $pl->original_purchase_price_inc_tax = $allocated['original_purchase_price_inc_tax'];
            $pl->allocated_unit_cost = $allocated['allocated_unit_cost'];
            $pl->allocated_line_total = $allocated['allocated_line_total'];

            // Write effective unit cost into standard columns so UltimatePOS COGS & Profit/Loss use it
            $pl->purchase_price = $allocated['purchase_price'];
            $pl->purchase_price_inc_tax = $allocated['purchase_price_inc_tax'];
            $pl->item_tax = $allocated['item_tax'];
            $pl->save();
        }

        $transaction->has_free_items = true;
        $transaction->cost_allocation_applied = true;
        $transaction->cost_allocation_meta = $result['meta'];
        $transaction->save();

        return true;
    }

    /**
     * Return original pre-allocation prices for displaying/editing a purchase line safely.
     *
     * @param  \App\PurchaseLine  $line
     * @return array
     */
    public function getEditableLinePrices(PurchaseLine $line): array
    {
        if ($line->original_purchase_price_inc_tax !== null) {
            return [
                'pp_without_discount' => (float) $line->original_pp_without_discount,
                'purchase_price' => (float) $line->original_purchase_price,
                'purchase_price_inc_tax' => (float) $line->original_purchase_price_inc_tax,
            ];
        }

        return [
            'pp_without_discount' => (float) $line->pp_without_discount,
            'purchase_price' => (float) $line->purchase_price,
            'purchase_price_inc_tax' => (float) $line->purchase_price_inc_tax,
        ];
    }

    protected function clearTransactionAllocationMeta(Transaction $transaction): void
    {
        if ($transaction->has_free_items || $transaction->cost_allocation_applied || $transaction->cost_allocation_meta !== null) {
            $transaction->has_free_items = false;
            $transaction->cost_allocation_applied = false;
            $transaction->cost_allocation_meta = null;
            $transaction->save();
        }
    }
}
