<?php

namespace App\Utils;

use App\ItemDiscountTier;
use App\MonthlyDiscountSettlement;
use App\PurchaseLine;
use App\TaxRate;
use App\Transaction;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class MonthlyVolumeDiscountUtil extends Util
{
    /**
     * Convert a date string or Carbon instance into YYYY-MM month key.
     *
     * @param  string|\Carbon\CarbonInterface  $date
     * @return string
     */
    public function toMonthKey($date): string
    {
        return Carbon::parse($date)->format('Y-m');
    }

    /**
     * Return [startDateTime, endDateTime] bounds for a YYYY-MM calendar month.
     *
     * @param  string  $monthKey
     * @return array{0: string, 1: string}
     */
    public function getMonthBounds(string $monthKey): array
    {
        $start = Carbon::createFromFormat('Y-m-d', $monthKey . '-01')->startOfDay();
        $end = $start->copy()->endOfMonth()->endOfDay();

        return [$start->toDateTimeString(), $end->toDateTimeString()];
    }

    /**
     * Check whether the given YYYY-MM month is already SETTLED for a business.
     *
     * @param  int  $businessId
     * @param  string  $monthKey
     * @return bool
     */
    public function isMonthSettled(int $businessId, string $monthKey): bool
    {
        return MonthlyDiscountSettlement::where('business_id', $businessId)
            ->where('settlement_month', $monthKey)
            ->where('status', MonthlyDiscountSettlement::STATUS_SETTLED)
            ->exists();
    }

    /**
     * Guard against creating, editing, or deleting purchases in a settled month.
     *
     * @param  int  $businessId
     * @param  string  $monthKey
     * @param  string  $action
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public function ensureMonthOpen(int $businessId, string $monthKey, string $action = 'modify purchases'): void
    {
        if ($this->isMonthSettled($businessId, $monthKey)) {
            throw new \InvalidArgumentException(
                "Month {$monthKey} is already SETTLED and locked. Cannot {$action} in a settled month."
            );
        }
    }

    /**
     * Validate and normalize submitted tier rows for an item.
     * Rejects invalid numbers/dates, multiple open-ended tiers, overlapping qty ranges, and gaps.
     *
     * @param  array  $rawTiers
     * @return array<int, array{min_qty: float, max_qty: ?float, discount_percentage: float, effective_from: string, effective_to: ?string}>
     *
     * @throws \InvalidArgumentException
     */
    public function validateAndNormalizeTiers(array $rawTiers): array
    {
        $normalized = [];

        foreach ($rawTiers as $idx => $row) {
            $minRaw = trim((string) ($row['min_qty'] ?? ''));
            $maxRaw = trim((string) ($row['max_qty'] ?? ''));
            $discRaw = trim((string) ($row['discount_percentage'] ?? ''));
            $fromRaw = trim((string) ($row['effective_from'] ?? ''));
            $toRaw = trim((string) ($row['effective_to'] ?? ''));

            // Skip completely blank repeater rows
            if ($minRaw === '' && $maxRaw === '' && $discRaw === '' && $fromRaw === '' && $toRaw === '') {
                continue;
            }

            if ($minRaw === '' || ! is_numeric($minRaw)) {
                throw new \InvalidArgumentException('Tier #' . ($idx + 1) . ': Minimum quantity is required and must be numeric.');
            }
            $minQty = round((float) $minRaw, 4);
            if ($minQty <= 0) {
                throw new \InvalidArgumentException('Tier #' . ($idx + 1) . ': Minimum quantity must be greater than 0.');
            }

            $maxQty = null;
            if ($maxRaw !== '') {
                if (! is_numeric($maxRaw)) {
                    throw new \InvalidArgumentException('Tier #' . ($idx + 1) . ': Maximum quantity must be numeric or blank for open-ended.');
                }
                $maxQty = round((float) $maxRaw, 4);
                if ($maxQty < $minQty) {
                    throw new \InvalidArgumentException('Tier #' . ($idx + 1) . ': Maximum quantity cannot be less than minimum quantity.');
                }
            }

            if ($discRaw === '' || ! is_numeric($discRaw)) {
                throw new \InvalidArgumentException('Tier #' . ($idx + 1) . ': Discount percentage is required.');
            }
            $discPct = round((float) $discRaw, 4);
            if ($discPct < 0 || $discPct > 100) {
                throw new \InvalidArgumentException('Tier #' . ($idx + 1) . ': Discount percentage must be between 0 and 100.');
            }

            if ($fromRaw === '') {
                throw new \InvalidArgumentException('Tier #' . ($idx + 1) . ': Effective From date is required.');
            }
            try {
                $effectiveFrom = Carbon::parse($fromRaw)->format('Y-m-d');
            } catch (\Exception $e) {
                throw new \InvalidArgumentException('Tier #' . ($idx + 1) . ': Invalid Effective From date.');
            }

            $effectiveTo = null;
            if ($toRaw !== '') {
                try {
                    $effectiveTo = Carbon::parse($toRaw)->format('Y-m-d');
                } catch (\Exception $e) {
                    throw new \InvalidArgumentException('Tier #' . ($idx + 1) . ': Invalid Effective To date.');
                }
                if ($effectiveTo < $effectiveFrom) {
                    throw new \InvalidArgumentException('Tier #' . ($idx + 1) . ': Effective To date cannot be earlier than Effective From date.');
                }
            }

            $normalized[] = [
                'min_qty' => $minQty,
                'max_qty' => $maxQty,
                'discount_percentage' => $discPct,
                'effective_from' => $effectiveFrom,
                'effective_to' => $effectiveTo,
            ];
        }

        if (empty($normalized)) {
            return [];
        }

        // Partition by atomic effective date boundaries to verify no overlaps or quantity gaps exist
        // on any active date covered by the configured tiers.
        $boundaries = [];
        foreach ($normalized as $t) {
            $boundaries[$t['effective_from']] = $t['effective_from'];
            if ($t['effective_to'] !== null) {
                $nextDay = Carbon::createFromFormat('Y-m-d', $t['effective_to'])->addDay()->format('Y-m-d');
                $boundaries[$nextDay] = $nextDay;
            }
        }
        $datesToCheck = array_values($boundaries);
        sort($datesToCheck);

        foreach ($datesToCheck as $checkDate) {
            $active = [];
            foreach ($normalized as $t) {
                if ($t['effective_from'] <= $checkDate && ($t['effective_to'] === null || $t['effective_to'] >= $checkDate)) {
                    $active[] = $t;
                }
            }

            if (count($active) <= 1) {
                continue;
            }

            usort($active, function ($a, $b) {
                if ($a['min_qty'] == $b['min_qty']) {
                    $aMax = $a['max_qty'] ?? PHP_FLOAT_MAX;
                    $bMax = $b['max_qty'] ?? PHP_FLOAT_MAX;

                    return $aMax <=> $bMax;
                }

                return $a['min_qty'] <=> $b['min_qty'];
            });

            $openEndedCount = 0;
            foreach ($active as $tier) {
                if ($tier['max_qty'] === null) {
                    $openEndedCount++;
                }
            }
            if ($openEndedCount > 1) {
                throw new \InvalidArgumentException("Multiple open-ended tiers overlap on {$checkDate}. Only the highest tier may have a blank Max Qty.");
            }

            for ($i = 1; $i < count($active); $i++) {
                $prev = $active[$i - 1];
                $curr = $active[$i];

                if ($prev['max_qty'] === null || $curr['min_qty'] <= $prev['max_qty']) {
                    throw new \InvalidArgumentException(
                        "Overlapping quantity range detected on {$checkDate}: [{$prev['min_qty']} - " . ($prev['max_qty'] ?? '∞') . "] overlaps [{$curr['min_qty']} - " . ($curr['max_qty'] ?? '∞') . '].'
                    );
                }

                // Allow integer step (+1) or fractional boundary (<= 1), reject larger gaps (e.g. 30 -> 35)
                if (($curr['min_qty'] - $prev['max_qty']) > 1.0001) {
                    throw new \InvalidArgumentException(
                        "Quantity gap detected on {$checkDate} between {$prev['max_qty']} and {$curr['min_qty']}."
                    );
                }
            }
        }

        usort($normalized, function ($a, $b) {
            $cmp = strcmp($a['effective_from'], $b['effective_from']);

            return $cmp !== 0 ? $cmp : ($a['min_qty'] <=> $b['min_qty']);
        });

        return $normalized;
    }

    /**
     * Save discount tiers for a product while ensuring already-settled months stay untouched.
     *
     * @param  int  $businessId
     * @param  int  $productId
     * @param  array  $rawTiers
     * @param  int|null  $userId
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public function syncProductTiers(int $businessId, int $productId, array $rawTiers, ?int $userId = null): void
    {
        $normalized = $this->validateAndNormalizeTiers($rawTiers);

        $existingTiers = ItemDiscountTier::forBusiness($businessId)
            ->forProduct($productId)
            ->orderBy('effective_from', 'asc')
            ->orderBy('min_qty', 'asc')
            ->get();

        $settledMonths = MonthlyDiscountSettlement::forBusiness($businessId)
            ->where('status', MonthlyDiscountSettlement::STATUS_SETTLED)
            ->pluck('settlement_month')
            ->all();

        foreach ($settledMonths as $monthKey) {
            $monthStart = $monthKey . '-01';
            $monthEnd = Carbon::createFromFormat('Y-m-d', $monthStart)->endOfMonth()->format('Y-m-d');

            $beforeSignature = $this->tiersSnapshotForWindow($existingTiers, $monthStart, $monthEnd);
            $afterSignature = $this->tiersSnapshotForWindow(collect($normalized)->map(function ($t) {
                return (object) $t;
            }), $monthStart, $monthEnd);

            if ($beforeSignature !== $afterSignature) {
                throw new \InvalidArgumentException(
                    "Cannot modify discount tiers effective during settled month {$monthKey}. Set a future Effective From date for new tiers instead."
                );
            }
        }

        ItemDiscountTier::forBusiness($businessId)
            ->forProduct($productId)
            ->delete();

        foreach ($normalized as $tier) {
            ItemDiscountTier::create([
                'business_id' => $businessId,
                'product_id' => $productId,
                'min_qty' => $tier['min_qty'],
                'max_qty' => $tier['max_qty'],
                'discount_percentage' => $tier['discount_percentage'],
                'effective_from' => $tier['effective_from'],
                'effective_to' => $tier['effective_to'],
                'created_by' => $userId,
            ]);
        }
    }

    /**
     * Get the active discount tiers for an item within a calendar month (YYYY-MM).
     * If multiple effective batches overlap the month, the most recent effective_from wins.
     *
     * @param  int  $businessId
     * @param  int  $productId
     * @param  string  $monthKey
     * @return \Illuminate\Support\Collection
     */
    public function getActiveTiersForMonth(int $businessId, int $productId, string $monthKey): Collection
    {
        $monthStart = $monthKey . '-01';
        $monthEnd = Carbon::createFromFormat('Y-m-d', $monthStart)->endOfMonth()->format('Y-m-d');

        $tiers = ItemDiscountTier::forBusiness($businessId)
            ->forProduct($productId)
            ->effectiveForWindow($monthStart, $monthEnd)
            ->orderBy('effective_from', 'desc')
            ->orderBy('min_qty', 'asc')
            ->get();

        if ($tiers->isEmpty()) {
            return collect();
        }

        $latestEffectiveFrom = $tiers->first()->effective_from->format('Y-m-d');

        return $tiers->filter(function ($tier) use ($latestEffectiveFrom) {
            return $tier->effective_from->format('Y-m-d') === $latestEffectiveFrom;
        })->sortBy('min_qty')->values();
    }

    /**
     * Resolve matching tier details for a given cumulative quantity.
     *
     * @param  \Illuminate\Support\Collection  $tiers
     * @param  float  $cumulativeQty
     * @return array{matched: bool, tier_id: ?int, discount_percentage: float}
     */
    public function resolveDiscountTier(Collection $tiers, float $cumulativeQty): array
    {
        if ($cumulativeQty <= 0 || $tiers->isEmpty()) {
            return [
                'matched' => false,
                'tier_id' => null,
                'discount_percentage' => 0.0,
            ];
        }

        foreach ($tiers as $tier) {
            $min = (float) $tier->min_qty;
            $max = $tier->max_qty !== null ? (float) $tier->max_qty : null;
            if ($cumulativeQty >= $min && ($max === null || $cumulativeQty <= $max)) {
                return [
                    'matched' => true,
                    'tier_id' => isset($tier->id) ? (int) $tier->id : null,
                    'discount_percentage' => (float) $tier->discount_percentage,
                ];
            }
        }

        return [
            'matched' => false,
            'tier_id' => null,
            'discount_percentage' => 0.0,
        ];
    }

    /**
     * Pure calculation of line discount & net costs from tax-exclusive base_unit_price.
     *
     * @param  float  $baseUnitPrice
     * @param  float  $quantity
     * @param  float  $discountPercentage
     * @param  float  $taxPercent
     * @param  int  $precision
     * @return array{
     *     discount_amount_per_unit: float,
     *     final_unit_cost: float,
     *     discount_amount_line: float,
     *     final_line_total: float,
     *     item_tax: float,
     *     purchase_price_inc_tax: float
     * }
     */
    public function calculateLineDiscount(
        float $baseUnitPrice,
        float $quantity,
        float $discountPercentage,
        float $taxPercent = 0.0,
        int $precision = 4
    ): array {
        $baseUnitPrice = max(0.0, round($baseUnitPrice, $precision));
        $quantity = max(0.0, $quantity);
        $discountPercentage = max(0.0, min(100.0, $discountPercentage));

        $discountPerUnit = round($baseUnitPrice * ($discountPercentage / 100.0), $precision);
        $finalUnitCost = round(max(0.0, $baseUnitPrice - $discountPerUnit), $precision);
        $discountLine = round($discountPerUnit * $quantity, $precision);
        $finalLineTotal = round($finalUnitCost * $quantity, $precision);

        $itemTax = $taxPercent > 0 ? round($finalUnitCost * ($taxPercent / 100.0), $precision) : 0.0;
        $priceIncTax = round($finalUnitCost + $itemTax, $precision);

        return [
            'discount_amount_per_unit' => $discountPerUnit,
            'final_unit_cost' => $finalUnitCost,
            'discount_amount_line' => $discountLine,
            'final_line_total' => $finalLineTotal,
            'item_tax' => $itemTax,
            'purchase_price_inc_tax' => $priceIncTax,
        ];
    }

    /**
     * Get the current received cumulative quantity for an item in YYYY-MM (excluding free lines).
     *
     * @param  int  $businessId
     * @param  int  $productId
     * @param  string  $monthKey
     * @param  int|null  $excludePurchaseTransactionId
     * @return float
     */
    public function getProductMonthlyCumulativeQty(
        int $businessId,
        int $productId,
        string $monthKey,
        ?int $excludePurchaseTransactionId = null
    ): float {
        [$start, $end] = $this->getMonthBounds($monthKey);

        $query = PurchaseLine::join('transactions as t', 't.id', '=', 'purchase_lines.transaction_id')
            ->where('t.business_id', $businessId)
            ->where('t.type', 'purchase')
            ->where('t.status', 'received')
            ->whereBetween('t.transaction_date', [$start, $end])
            ->where('purchase_lines.product_id', $productId)
            ->where(function ($q) {
                $q->whereNull('purchase_lines.is_free')
                    ->orWhere('purchase_lines.is_free', 0);
            });

        if ($excludePurchaseTransactionId !== null) {
            $query->where('t.id', '!=', $excludePurchaseTransactionId);
        }

        return (float) $query->sum('purchase_lines.quantity');
    }

    /**
     * Recalculate monthly volume discounts retroactively across all purchases of affected (product_id, YYYY-MM) pairs.
     * Must be executed inside DB::transaction().
     *
     * @param  int  $businessId
     * @param  array<int, array{product_id: int, month: string}>  $productMonthPairs
     * @param  \App\Utils\TransactionUtil|null  $transactionUtil
     * @return array<int, int>  List of affected Transaction IDs
     */
    public function recalculateForAffectedPairs(
        int $businessId,
        array $productMonthPairs,
        ?TransactionUtil $transactionUtil = null
    ): array {
        $uniquePairs = [];
        foreach ($productMonthPairs as $pair) {
            $pid = (int) ($pair['product_id'] ?? 0);
            $month = (string) ($pair['month'] ?? '');
            if ($pid <= 0 || $month === '') {
                continue;
            }
            $uniquePairs[$pid . ':' . $month] = ['product_id' => $pid, 'month' => $month];
        }

        if (empty($uniquePairs)) {
            return [];
        }

        // Verify all affected months are OPEN before making mutations
        $monthsChecked = [];
        foreach ($uniquePairs as $pair) {
            if (! isset($monthsChecked[$pair['month']])) {
                $this->ensureMonthOpen($businessId, $pair['month'], 'recalculate purchases');
                $monthsChecked[$pair['month']] = true;
            }
        }

        $taxRatesCache = TaxRate::where('business_id', $businessId)->pluck('amount', 'id');
        $affectedTransactionIds = [];

        foreach ($uniquePairs as $pair) {
            $productId = $pair['product_id'];
            $monthKey = $pair['month'];
            [$start, $end] = $this->getMonthBounds($monthKey);

            $allLines = PurchaseLine::with(['transaction'])
                ->whereHas('transaction', function ($q) use ($businessId, $start, $end) {
                    $q->where('business_id', $businessId)
                        ->where('type', 'purchase')
                        ->whereBetween('transaction_date', [$start, $end]);
                })
                ->where('product_id', $productId)
                ->where(function ($q) {
                    $q->whereNull('is_free')->orWhere('is_free', 0);
                })
                ->get();

            if ($allLines->isEmpty()) {
                continue;
            }

            $tiers = $this->getActiveTiersForMonth($businessId, $productId, $monthKey);
            $hasTiers = $tiers->isNotEmpty();

            $receivedLines = $allLines->filter(function ($pl) {
                return $pl->transaction && $pl->transaction->status === 'received';
            });
            $nonReceivedLines = $allLines->filter(function ($pl) {
                return $pl->transaction && $pl->transaction->status !== 'received';
            });

            $cumulativeQty = (float) $receivedLines->sum('quantity');
            $matchedTier = $this->resolveDiscountTier($tiers, $cumulativeQty);
            $discountPct = $hasTiers ? $matchedTier['discount_percentage'] : 0.0;

            foreach ($receivedLines as $pl) {
                $baseUnitPrice = $pl->base_unit_price !== null
                    ? (float) $pl->base_unit_price
                    : (float) $pl->pp_without_discount;

                if (! $hasTiers) {
                    // Product has no volume tiers: only reset if it previously held provisional/volume values
                    if ($pl->settlement_status !== null || $pl->applied_discount_percentage !== null) {
                        $lineDiscountPct = (float) $pl->discount_percent;
                        $calc = $this->calculateLineDiscount(
                            $baseUnitPrice,
                            (float) $pl->quantity,
                            $lineDiscountPct,
                            $pl->tax_id ? (float) ($taxRatesCache->get($pl->tax_id) ?? 0.0) : 0.0
                        );
                        $pl->applied_discount_percentage = null;
                        $pl->discount_amount_per_unit = null;
                        $pl->discount_amount_line = null;
                        $pl->final_unit_cost = null;
                        $pl->final_line_total = null;
                        $pl->settlement_status = null;
                        $pl->purchase_price = $calc['final_unit_cost'];
                        $pl->item_tax = $calc['item_tax'];
                        $pl->purchase_price_inc_tax = $calc['purchase_price_inc_tax'];
                        $pl->original_pp_without_discount = $baseUnitPrice;
                        $pl->original_purchase_price = $calc['final_unit_cost'];
                        $pl->original_purchase_price_inc_tax = $calc['purchase_price_inc_tax'];
                        $pl->save();
                        $affectedTransactionIds[$pl->transaction_id] = $pl->transaction_id;
                    }
                    continue;
                }

                $taxPct = $pl->tax_id ? (float) ($taxRatesCache->get($pl->tax_id) ?? 0.0) : 0.0;
                $calc = $this->calculateLineDiscount($baseUnitPrice, (float) $pl->quantity, $discountPct, $taxPct);

                $pl->base_unit_price = round($baseUnitPrice, 4);
                $pl->applied_discount_percentage = round($discountPct, 4);
                $pl->discount_amount_per_unit = $calc['discount_amount_per_unit'];
                $pl->discount_amount_line = $calc['discount_amount_line'];
                $pl->final_unit_cost = $calc['final_unit_cost'];
                $pl->final_line_total = $calc['final_line_total'];
                $pl->settlement_status = PurchaseLine::SETTLEMENT_PROVISIONAL;

                // Keep standard UltimatePOS fields synced so totals, views & supplier payable reflect net cost
                $pl->pp_without_discount = $pl->base_unit_price;
                $pl->discount_percent = $pl->applied_discount_percentage;
                $pl->purchase_price = $calc['final_unit_cost'];
                $pl->item_tax = $calc['item_tax'];
                $pl->purchase_price_inc_tax = $calc['purchase_price_inc_tax'];
                $pl->original_pp_without_discount = $pl->base_unit_price;
                $pl->original_purchase_price = $calc['final_unit_cost'];
                $pl->original_purchase_price_inc_tax = $calc['purchase_price_inc_tax'];
                $pl->save();

                $affectedTransactionIds[$pl->transaction_id] = $pl->transaction_id;
            }

            // Reset any non-received purchases (e.g. switched from received back to pending)
            foreach ($nonReceivedLines as $pl) {
                if (! $hasTiers && $pl->settlement_status === null && $pl->applied_discount_percentage === null) {
                    continue;
                }
                if ($pl->settlement_status === null && (float) ($pl->applied_discount_percentage ?? 0) === 0.0 && $pl->base_unit_price === null) {
                    continue;
                }

                $baseUnitPrice = $pl->base_unit_price !== null
                    ? (float) $pl->base_unit_price
                    : (float) $pl->pp_without_discount;
                $taxPct = $pl->tax_id ? (float) ($taxRatesCache->get($pl->tax_id) ?? 0.0) : 0.0;
                $calc = $this->calculateLineDiscount($baseUnitPrice, (float) $pl->quantity, 0.0, $taxPct);

                $pl->base_unit_price = round($baseUnitPrice, 4);
                $pl->applied_discount_percentage = $hasTiers ? 0.0 : null;
                $pl->discount_amount_per_unit = $hasTiers ? 0.0 : null;
                $pl->discount_amount_line = $hasTiers ? 0.0 : null;
                $pl->final_unit_cost = $hasTiers ? $calc['final_unit_cost'] : null;
                $pl->final_line_total = $hasTiers ? $calc['final_line_total'] : null;
                $pl->settlement_status = null;

                if ($hasTiers) {
                    $pl->pp_without_discount = $pl->base_unit_price;
                    $pl->discount_percent = 0.0;
                }
                $pl->purchase_price = $calc['final_unit_cost'];
                $pl->item_tax = $calc['item_tax'];
                $pl->purchase_price_inc_tax = $calc['purchase_price_inc_tax'];
                $pl->original_pp_without_discount = $pl->base_unit_price ?? $pl->pp_without_discount;
                $pl->original_purchase_price = $calc['final_unit_cost'];
                $pl->original_purchase_price_inc_tax = $calc['purchase_price_inc_tax'];
                $pl->save();

                $affectedTransactionIds[$pl->transaction_id] = $pl->transaction_id;
            }
        }

        if (! empty($affectedTransactionIds)) {
            $util = $transactionUtil ?: new TransactionUtil();
            $costAllocUtil = new CostAllocationUtil();

            $transactions = Transaction::whereIn('id', array_values($affectedTransactionIds))
                ->with(['purchase_lines'])
                ->get();

            foreach ($transactions as $tx) {
                if ($tx->has_free_items) {
                    $costAllocUtil->applyToTransaction($tx);
                    $tx->load('purchase_lines');
                }
                $this->recalculateTransactionTotals($tx, $taxRatesCache, $util);
            }
        }

        return array_values($affectedTransactionIds);
    }

    /**
     * Recalculate Transaction total_before_tax, tax_amount, final_total, and payment_status from its purchase_lines.
     *
     * @param  \App\Transaction  $transaction
     * @param  \Illuminate\Support\Collection|null  $taxRatesCache
     * @param  \App\Utils\TransactionUtil|null  $transactionUtil
     * @return void
     */
    public function recalculateTransactionTotals(
        Transaction $transaction,
        ?Collection $taxRatesCache = null,
        ?TransactionUtil $transactionUtil = null
    ): void {
        $lines = $transaction->relationLoaded('purchase_lines')
            ? $transaction->purchase_lines
            : $transaction->purchase_lines()->get();

        $totalBeforeTax = 0.0;
        foreach ($lines as $pl) {
            if (! empty($pl->is_free)) {
                $totalBeforeTax += ((float) $pl->quantity * (float) $pl->purchase_price_inc_tax);
            } else {
                $totalBeforeTax += ((float) $pl->quantity * (float) $pl->purchase_price_inc_tax);
            }
        }
        $totalBeforeTax = round($totalBeforeTax, 4);

        $discountAmount = 0.0;
        if ($transaction->discount_type === 'percentage') {
            $discountAmount = round($totalBeforeTax * ((float) $transaction->discount_amount / 100.0), 4);
        } elseif ($transaction->discount_type === 'fixed') {
            $discountAmount = round((float) $transaction->discount_amount, 4);
        }

        $taxAmount = 0.0;
        if (! empty($transaction->tax_id)) {
            $taxPct = $taxRatesCache
                ? (float) ($taxRatesCache->get($transaction->tax_id) ?? 0.0)
                : (float) (TaxRate::where('id', $transaction->tax_id)->value('amount') ?? 0.0);
            $taxAmount = round(max(0.0, $totalBeforeTax - $discountAmount) * ($taxPct / 100.0), 4);
        }

        $extras = (float) ($transaction->shipping_charges ?? 0)
            + (float) ($transaction->additional_expense_value_1 ?? 0)
            + (float) ($transaction->additional_expense_value_2 ?? 0)
            + (float) ($transaction->additional_expense_value_3 ?? 0)
            + (float) ($transaction->additional_expense_value_4 ?? 0);

        $finalTotal = round(max(0.0, $totalBeforeTax - $discountAmount + $taxAmount + $extras), 4);

        $transaction->total_before_tax = $totalBeforeTax;
        $transaction->tax_amount = $taxAmount;
        $transaction->final_total = $finalTotal;
        $transaction->save();

        if ($transactionUtil) {
            $transactionUtil->updatePaymentStatus($transaction->id, $transaction->final_total);
        }
    }

    /**
     * Build the per-item and per-supplier summary for a given YYYY-MM calendar month.
     *
     * @param  int  $businessId
     * @param  string  $monthKey
     * @param  int|null  $contactId
     * @return array
     */
    public function getMonthlySummary(int $businessId, string $monthKey, ?int $contactId = null): array
    {
        [$start, $end] = $this->getMonthBounds($monthKey);

        $settlement = MonthlyDiscountSettlement::forBusiness($businessId)
            ->where('settlement_month', $monthKey)
            ->first();

        $txQuery = Transaction::where('business_id', $businessId)
            ->where('type', 'purchase')
            ->where('status', 'received')
            ->whereBetween('transaction_date', [$start, $end])
            ->with(['contact', 'purchase_lines.product', 'payment_lines'])
            ->orderBy('transaction_date', 'asc')
            ->orderBy('id', 'asc');

        if ($contactId !== null) {
            $txQuery->where('contact_id', $contactId);
        }

        $transactions = $txQuery->get();

        $itemsMap = [];
        $suppliersMap = [];
        $totalProvisionalLines = 0;
        $totalSettledLines = 0;

        foreach ($transactions as $tx) {
            $supplierId = (int) $tx->contact_id;
            $supplierName = $tx->contact
                ? trim(($tx->contact->supplier_business_name ? $tx->contact->supplier_business_name . ' - ' : '') . $tx->contact->name)
                : 'Unknown Supplier';

            if (! isset($suppliersMap[$supplierId])) {
                $suppliersMap[$supplierId] = [
                    'contact_id' => $supplierId,
                    'supplier_name' => $supplierName,
                    'gross_total' => 0.0,
                    'discount_total' => 0.0,
                    'net_payable' => 0.0,
                    'total_paid' => 0.0,
                    'balance_due' => 0.0,
                    'has_provisional_lines' => false,
                    'transaction_count' => 0,
                    'transactions' => [],
                ];
            }

            $txGross = 0.0;
            $txDiscount = 0.0;
            $txHasProvisional = false;

            foreach ($tx->purchase_lines as $pl) {
                $qty = (float) $pl->quantity;
                $isFree = ! empty($pl->is_free);
                $baseUnit = $isFree
                    ? 0.0
                    : ($pl->base_unit_price !== null ? (float) $pl->base_unit_price : (float) $pl->pp_without_discount);
                $lineDiscount = $isFree ? 0.0 : (float) ($pl->discount_amount_line ?? 0.0);
                $lineNet = $isFree ? 0.0 : ($pl->final_line_total !== null ? (float) $pl->final_line_total : ($qty * (float) $pl->purchase_price));
                $lineStatus = $pl->settlement_status;

                if ($lineStatus === PurchaseLine::SETTLEMENT_PROVISIONAL) {
                    $totalProvisionalLines++;
                    $txHasProvisional = true;
                } elseif ($lineStatus === PurchaseLine::SETTLEMENT_SETTLED) {
                    $totalSettledLines++;
                }

                $txGross += ($baseUnit * $qty);
                $txDiscount += $lineDiscount;

                if (! $isFree && $pl->product) {
                    $pid = (int) $pl->product_id;
                    if (! isset($itemsMap[$pid])) {
                        $itemsMap[$pid] = [
                            'product_id' => $pid,
                            'product_name' => $pl->product->name,
                            'sku' => $pl->product->sku,
                            'total_qty' => 0.0,
                            'applied_discount_percentage' => (float) ($pl->applied_discount_percentage ?? 0.0),
                            'base_total' => 0.0,
                            'discount_total' => 0.0,
                            'net_total' => 0.0,
                            'has_tiers' => $lineStatus !== null,
                            'settlement_status' => $lineStatus ?? 'NONE',
                            'purchases' => [],
                        ];
                    }

                    $itemsMap[$pid]['total_qty'] += $qty;
                    $itemsMap[$pid]['applied_discount_percentage'] = max(
                        $itemsMap[$pid]['applied_discount_percentage'],
                        (float) ($pl->applied_discount_percentage ?? 0.0)
                    );
                    $itemsMap[$pid]['base_total'] += ($baseUnit * $qty);
                    $itemsMap[$pid]['discount_total'] += $lineDiscount;
                    $itemsMap[$pid]['net_total'] += $lineNet;
                    if ($lineStatus === PurchaseLine::SETTLEMENT_PROVISIONAL) {
                        $itemsMap[$pid]['settlement_status'] = PurchaseLine::SETTLEMENT_PROVISIONAL;
                    }
                    $itemsMap[$pid]['purchases'][] = [
                        'transaction_id' => $tx->id,
                        'ref_no' => $tx->ref_no,
                        'transaction_date' => $tx->transaction_date,
                        'supplier_name' => $supplierName,
                        'quantity' => $qty,
                        'base_unit_price' => round($baseUnit, 4),
                        'applied_discount_percentage' => (float) ($pl->applied_discount_percentage ?? 0.0),
                        'final_unit_cost' => round((float) ($pl->final_unit_cost ?? $pl->purchase_price), 4),
                        'final_line_total' => round($lineNet, 4),
                        'settlement_status' => $lineStatus,
                    ];
                }
            }

            $txNetPayable = (float) $tx->final_total;
            $txPaid = (float) $tx->payment_lines->sum('amount');

            $suppliersMap[$supplierId]['gross_total'] += round($txGross + ($txNetPayable - ($txGross - $txDiscount)), 4);
            $suppliersMap[$supplierId]['discount_total'] += round($txDiscount, 4);
            $suppliersMap[$supplierId]['net_payable'] += $txNetPayable;
            $suppliersMap[$supplierId]['total_paid'] += $txPaid;
            $suppliersMap[$supplierId]['balance_due'] += max(0.0, $txNetPayable - $txPaid);
            $suppliersMap[$supplierId]['transaction_count']++;
            if ($txHasProvisional) {
                $suppliersMap[$supplierId]['has_provisional_lines'] = true;
            }
            $suppliersMap[$supplierId]['transactions'][] = [
                'id' => $tx->id,
                'ref_no' => $tx->ref_no,
                'transaction_date' => $tx->transaction_date,
                'final_total' => round($txNetPayable, 4),
                'paid' => round($txPaid, 4),
                'payment_status' => $tx->payment_status,
                'has_provisional_lines' => $txHasProvisional,
            ];
        }

        foreach ($itemsMap as &$item) {
            $item['total_qty'] = round($item['total_qty'], 4);
            $item['base_total'] = round($item['base_total'], 4);
            $item['discount_total'] = round($item['discount_total'], 4);
            $item['net_total'] = round($item['net_total'], 4);
        }
        unset($item);

        foreach ($suppliersMap as &$sup) {
            $sup['gross_total'] = round($sup['gross_total'], 4);
            $sup['discount_total'] = round($sup['discount_total'], 4);
            $sup['net_payable'] = round($sup['net_payable'], 4);
            $sup['total_paid'] = round($sup['total_paid'], 4);
            $sup['balance_due'] = round($sup['balance_due'], 4);
        }
        unset($sup);

        return [
            'month' => $monthKey,
            'status' => $settlement ? $settlement->status : MonthlyDiscountSettlement::STATUS_OPEN,
            'settlement' => $settlement,
            'provisional_line_count' => $totalProvisionalLines,
            'settled_line_count' => $totalSettledLines,
            'items' => array_values($itemsMap),
            'suppliers' => array_values($suppliersMap),
        ];
    }

    /**
     * Confirm and permanently settle (lock) a calendar month YYYY-MM.
     *
     * @param  int  $businessId
     * @param  string  $monthKey
     * @param  int|null  $userId
     * @return \App\MonthlyDiscountSettlement
     *
     * @throws \InvalidArgumentException
     */
    public function settleMonth(int $businessId, string $monthKey, ?int $userId = null): MonthlyDiscountSettlement
    {
        return DB::transaction(function () use ($businessId, $monthKey, $userId) {
            $this->ensureMonthOpen($businessId, $monthKey, 'settle');

            [$start, $end] = $this->getMonthBounds($monthKey);

            // Recompute every received item in this month before locking
            $productIds = PurchaseLine::join('transactions as t', 't.id', '=', 'purchase_lines.transaction_id')
                ->where('t.business_id', $businessId)
                ->where('t.type', 'purchase')
                ->where('t.status', 'received')
                ->whereBetween('t.transaction_date', [$start, $end])
                ->distinct()
                ->pluck('purchase_lines.product_id');

            $pairs = [];
            foreach ($productIds as $pid) {
                $pairs[] = ['product_id' => (int) $pid, 'month' => $monthKey];
            }
            if (! empty($pairs)) {
                $this->recalculateForAffectedPairs($businessId, $pairs);
            }

            // Transition all PROVISIONAL purchase lines of received purchases in this month to SETTLED
            PurchaseLine::join('transactions as t', 't.id', '=', 'purchase_lines.transaction_id')
                ->where('t.business_id', $businessId)
                ->where('t.type', 'purchase')
                ->where('t.status', 'received')
                ->whereBetween('t.transaction_date', [$start, $end])
                ->where('purchase_lines.settlement_status', PurchaseLine::SETTLEMENT_PROVISIONAL)
                ->update(['purchase_lines.settlement_status' => PurchaseLine::SETTLEMENT_SETTLED]);

            $summary = $this->getMonthlySummary($businessId, $monthKey);

            return MonthlyDiscountSettlement::updateOrCreate(
                [
                    'business_id' => $businessId,
                    'settlement_month' => $monthKey,
                ],
                [
                    'status' => MonthlyDiscountSettlement::STATUS_SETTLED,
                    'settled_at' => Carbon::now(),
                    'settled_by' => $userId,
                    'summary_meta' => [
                        'item_count' => count($summary['items']),
                        'supplier_count' => count($summary['suppliers']),
                        'items' => $summary['items'],
                        'suppliers' => $summary['suppliers'],
                    ],
                ]
            );
        });
    }

    /**
     * Check whether a supplier has any purchase lines still marked PROVISIONAL (strict block for Pay Due).
     * Purchases containing only items without monthly discount tiers (settlement_status = NULL) return empty.
     *
     * @param  int  $businessId
     * @param  int  $contactId
     * @return array<int, string>  Sorted unique YYYY-MM months containing PROVISIONAL purchases
     */
    public function getProvisionalMonthsForSupplier(int $businessId, int $contactId): array
    {
        $dates = PurchaseLine::join('transactions as t', 't.id', '=', 'purchase_lines.transaction_id')
            ->where('t.business_id', $businessId)
            ->where('t.contact_id', $contactId)
            ->where('t.type', 'purchase')
            ->where('t.payment_status', '!=', 'paid')
            ->where('purchase_lines.settlement_status', PurchaseLine::SETTLEMENT_PROVISIONAL)
            ->pluck('t.transaction_date');

        $months = [];
        foreach ($dates as $dt) {
            $m = $this->toMonthKey($dt);
            $months[$m] = $m;
        }
        sort($months);

        return array_values($months);
    }

    /**
     * Check whether a specific purchase transaction has any PROVISIONAL volume-discount lines.
     *
     * @param  int  $transactionId
     * @return bool
     */
    public function hasProvisionalLinesOnTransaction(int $transactionId): bool
    {
        return PurchaseLine::where('transaction_id', $transactionId)
            ->where('settlement_status', PurchaseLine::SETTLEMENT_PROVISIONAL)
            ->exists();
    }

    /**
     * Recalculate all OPEN calendar months containing received purchases for a given item.
     * Useful when an item's discount tiers are modified.
     *
     * @param  int  $businessId
     * @param  int  $productId
     * @param  \App\Utils\TransactionUtil|null  $transactionUtil
     * @return void
     */
    public function recalculateOpenMonthsForProduct(
        int $businessId,
        int $productId,
        ?TransactionUtil $transactionUtil = null
    ): void {
        $dates = PurchaseLine::join('transactions as t', 't.id', '=', 'purchase_lines.transaction_id')
            ->where('t.business_id', $businessId)
            ->where('t.type', 'purchase')
            ->where('t.status', 'received')
            ->where('purchase_lines.product_id', $productId)
            ->pluck('t.transaction_date');

        if ($dates->isEmpty()) {
            return;
        }

        $settledMonths = MonthlyDiscountSettlement::forBusiness($businessId)
            ->where('status', MonthlyDiscountSettlement::STATUS_SETTLED)
            ->pluck('settlement_month')
            ->flip()
            ->all();

        $pairs = [];
        foreach ($dates as $dt) {
            $monthKey = $this->toMonthKey($dt);
            if (! isset($settledMonths[$monthKey])) {
                $pairs[$monthKey] = ['product_id' => $productId, 'month' => $monthKey];
            }
        }

        if (! empty($pairs)) {
            $this->recalculateForAffectedPairs($businessId, array_values($pairs), $transactionUtil);
        }
    }

    /**
     * Build comparable tier signature for a date window to protect settled months from tier edits.
     *
     * @param  \Illuminate\Support\Collection  $tiers
     * @param  string  $windowStart
     * @param  string  $windowEnd
     * @return array
     */
    protected function tiersSnapshotForWindow(Collection $tiers, string $windowStart, string $windowEnd): array
    {
        $filtered = $tiers->filter(function ($t) use ($windowStart, $windowEnd) {
            $from = $t->effective_from instanceof Carbon ? $t->effective_from->format('Y-m-d') : (string) $t->effective_from;
            $to = $t->effective_to instanceof Carbon ? $t->effective_to->format('Y-m-d') : ($t->effective_to !== null ? (string) $t->effective_to : null);

            return $from <= $windowEnd && ($to === null || $to >= $windowStart);
        });

        if ($filtered->isEmpty()) {
            return [];
        }

        $latestFrom = $filtered->max(function ($t) {
            return $t->effective_from instanceof Carbon ? $t->effective_from->format('Y-m-d') : (string) $t->effective_from;
        });

        return $filtered->filter(function ($t) use ($latestFrom) {
            $from = $t->effective_from instanceof Carbon ? $t->effective_from->format('Y-m-d') : (string) $t->effective_from;

            return $from === $latestFrom;
        })->sortBy('min_qty')->values()->map(function ($t) {
            return [
                'min' => round((float) $t->min_qty, 4),
                'max' => $t->max_qty !== null ? round((float) $t->max_qty, 4) : null,
                'pct' => round((float) $t->discount_percentage, 4),
            ];
        })->all();
    }
}
