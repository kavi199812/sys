<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Cutoff timestamp for legacy test/old sales to purge cleanly while preserving
     * current stock balances of the 71 active products.
     */
    private const OLD_SALES_CUTOFF = '2026-12-03 23:59:59';

    public function up(): void
    {
        DB::transaction(function () {
            $this->removeOldSales();
            $this->removeInactiveProducts();
        });
    }

    public function down(): void
    {
        // Irreversible data cleanup migration.
    }

    private function removeOldSales(): void
    {
        $oldSellTxIds = DB::table('transactions')
            ->whereIn('type', ['sell', 'sell_return'])
            ->where('transaction_date', '<=', self::OLD_SALES_CUTOFF)
            ->pluck('id')
            ->all();

        if (empty($oldSellTxIds)) {
            return;
        }

        // Also include any sell_return linked to those old sells.
        $linkedReturnIds = DB::table('transactions')
            ->where('type', 'sell_return')
            ->whereIn('return_parent_id', $oldSellTxIds)
            ->pluck('id')
            ->all();

        $targetTxIds = array_values(array_unique(array_merge($oldSellTxIds, $linkedReturnIds)));

        $sellLineIds = DB::table('transaction_sell_lines')
            ->whereIn('transaction_id', $targetTxIds)
            ->pluck('id')
            ->all();

        if (! empty($sellLineIds) && Schema::hasTable('sell_line_warranties')) {
            DB::table('sell_line_warranties')->whereIn('sell_line_id', $sellLineIds)->delete();
        }

        if (! empty($sellLineIds) && Schema::hasTable('transaction_sell_lines_purchase_lines')) {
            DB::table('transaction_sell_lines_purchase_lines')->whereIn('sell_line_id', $sellLineIds)->delete();
        }

        if (Schema::hasTable('product_serial_numbers')) {
            $serialIds = DB::table('product_serial_numbers')
                ->where(function ($q) use ($targetTxIds, $sellLineIds) {
                    $q->whereIn('sell_transaction_id', $targetTxIds)
                        ->orWhereIn('return_transaction_id', $targetTxIds);
                    if (! empty($sellLineIds)) {
                        $q->orWhereIn('sell_line_id', $sellLineIds);
                    }
                })
                ->pluck('id')
                ->all();

            if (Schema::hasTable('serial_number_histories')) {
                DB::table('serial_number_histories')
                    ->where(function ($q) use ($targetTxIds, $serialIds) {
                        $q->whereIn('transaction_id', $targetTxIds);
                        if (! empty($serialIds)) {
                            $q->orWhereIn('serial_number_id', $serialIds);
                        }
                    })
                    ->delete();
            }

            // Delete sold test serial records tied to deleted old sales without returning phantom stock.
            if (! empty($serialIds)) {
                DB::table('product_serial_numbers')->whereIn('id', $serialIds)->delete();
            }
        } elseif (Schema::hasTable('serial_number_histories')) {
            DB::table('serial_number_histories')->whereIn('transaction_id', $targetTxIds)->delete();
        }

        $this->deleteTransactionPaymentAndAccountingRows($targetTxIds);

        if (! empty($sellLineIds)) {
            DB::table('transaction_sell_lines')->whereIn('id', $sellLineIds)->delete();
        }

        $this->deleteTransactionsSafely($targetTxIds);
    }

    private function removeInactiveProducts(): void
    {
        $inactiveProductIds = DB::table('products')
            ->where('is_inactive', 1)
            ->pluck('id')
            ->all();

        if (empty($inactiveProductIds)) {
            if (Schema::hasTable('product_locations')) {
                DB::table('product_locations')
                    ->whereNotIn('product_id', DB::table('products')->select('id'))
                    ->delete();
            }

            return;
        }

        $inactiveVariationIds = DB::table('variations')
            ->whereIn('product_id', $inactiveProductIds)
            ->pluck('id')
            ->all();

        // Collect all transaction IDs touching inactive products.
        $candidateTxIds = collect()
            ->merge(DB::table('purchase_lines')->whereIn('product_id', $inactiveProductIds)->pluck('transaction_id'))
            ->merge(DB::table('transaction_sell_lines')->whereIn('product_id', $inactiveProductIds)->pluck('transaction_id'))
            ->merge(DB::table('stock_adjustment_lines')->whereIn('product_id', $inactiveProductIds)->pluck('transaction_id'));

        if (Schema::hasTable('product_serial_numbers')) {
            $candidateTxIds = $candidateTxIds
                ->merge(DB::table('product_serial_numbers')->whereIn('product_id', $inactiveProductIds)->whereNotNull('purchase_transaction_id')->pluck('purchase_transaction_id'))
                ->merge(DB::table('product_serial_numbers')->whereIn('product_id', $inactiveProductIds)->whereNotNull('sell_transaction_id')->pluck('sell_transaction_id'))
                ->merge(DB::table('product_serial_numbers')->whereIn('product_id', $inactiveProductIds)->whereNotNull('return_transaction_id')->pluck('return_transaction_id'));
        }

        $candidateTxIds = $candidateTxIds->filter()->unique()->values()->all();

        // Only delete transactions that do NOT contain any active product lines.
        $exclusiveInactiveTxIds = [];
        if (! empty($candidateTxIds)) {
            $mixedTxIds = collect()
                ->merge(DB::table('purchase_lines')->whereIn('transaction_id', $candidateTxIds)->whereNotIn('product_id', $inactiveProductIds)->pluck('transaction_id'))
                ->merge(DB::table('transaction_sell_lines')->whereIn('transaction_id', $candidateTxIds)->whereNotIn('product_id', $inactiveProductIds)->pluck('transaction_id'))
                ->merge(DB::table('stock_adjustment_lines')->whereIn('transaction_id', $candidateTxIds)->whereNotIn('product_id', $inactiveProductIds)->pluck('transaction_id'))
                ->unique()
                ->all();

            $exclusiveInactiveTxIds = array_values(array_diff($candidateTxIds, $mixedTxIds));
        }

        $inactiveSellLineIds = DB::table('transaction_sell_lines')
            ->whereIn('product_id', $inactiveProductIds)
            ->pluck('id')
            ->all();

        $inactivePurchaseLineIds = DB::table('purchase_lines')
            ->whereIn('product_id', $inactiveProductIds)
            ->pluck('id')
            ->all();

        $inactiveAdjLineIds = DB::table('stock_adjustment_lines')
            ->whereIn('product_id', $inactiveProductIds)
            ->pluck('id')
            ->all();

        if (Schema::hasTable('product_serial_numbers')) {
            $inactiveSerialIds = DB::table('product_serial_numbers')
                ->whereIn('product_id', $inactiveProductIds)
                ->pluck('id')
                ->all();

            if (Schema::hasTable('serial_number_histories')) {
                DB::table('serial_number_histories')
                    ->where(function ($q) use ($inactiveSerialIds, $exclusiveInactiveTxIds) {
                        if (! empty($inactiveSerialIds)) {
                            $q->whereIn('serial_number_id', $inactiveSerialIds);
                        }
                        if (! empty($exclusiveInactiveTxIds)) {
                            if (! empty($inactiveSerialIds)) {
                                $q->orWhereIn('transaction_id', $exclusiveInactiveTxIds);
                            } else {
                                $q->whereIn('transaction_id', $exclusiveInactiveTxIds);
                            }
                        }
                    })
                    ->delete();
            }

            if (! empty($inactiveSerialIds)) {
                DB::table('product_serial_numbers')->whereIn('id', $inactiveSerialIds)->delete();
            }
        }

        if (! empty($inactiveSellLineIds) && Schema::hasTable('sell_line_warranties')) {
            DB::table('sell_line_warranties')->whereIn('sell_line_id', $inactiveSellLineIds)->delete();
        }

        if (Schema::hasTable('transaction_sell_lines_purchase_lines') && (! empty($inactiveSellLineIds) || ! empty($inactivePurchaseLineIds) || ! empty($inactiveAdjLineIds))) {
            DB::table('transaction_sell_lines_purchase_lines')
                ->where(function ($q) use ($inactiveSellLineIds, $inactivePurchaseLineIds, $inactiveAdjLineIds) {
                    $hasCondition = false;
                    if (! empty($inactiveSellLineIds)) {
                        $q->whereIn('sell_line_id', $inactiveSellLineIds);
                        $hasCondition = true;
                    }
                    if (! empty($inactivePurchaseLineIds)) {
                        $hasCondition
                            ? $q->orWhereIn('purchase_line_id', $inactivePurchaseLineIds)
                            : $q->whereIn('purchase_line_id', $inactivePurchaseLineIds);
                        $hasCondition = true;
                    }
                    if (! empty($inactiveAdjLineIds)) {
                        $hasCondition
                            ? $q->orWhereIn('stock_adjustment_line_id', $inactiveAdjLineIds)
                            : $q->whereIn('stock_adjustment_line_id', $inactiveAdjLineIds);
                    }
                })
                ->delete();
        }

        if (! empty($inactiveSellLineIds)) {
            DB::table('transaction_sell_lines')->whereIn('id', $inactiveSellLineIds)->delete();
        }
        if (! empty($inactiveAdjLineIds)) {
            DB::table('stock_adjustment_lines')->whereIn('id', $inactiveAdjLineIds)->delete();
        }
        if (! empty($inactivePurchaseLineIds)) {
            DB::table('purchase_lines')->whereIn('id', $inactivePurchaseLineIds)->delete();
        }

        if (! empty($exclusiveInactiveTxIds)) {
            $this->deleteTransactionPaymentAndAccountingRows($exclusiveInactiveTxIds);
            $this->deleteTransactionsSafely($exclusiveInactiveTxIds);
        }

        // Delete variation_location_details before variations (FK uses ON DELETE RESTRICT).
        if (! empty($inactiveVariationIds)) {
            DB::table('variation_location_details')
                ->whereIn('variation_id', $inactiveVariationIds)
                ->orWhereIn('product_id', $inactiveProductIds)
                ->delete();

            if (Schema::hasTable('variation_group_prices')) {
                DB::table('variation_group_prices')->whereIn('variation_id', $inactiveVariationIds)->delete();
            }
            if (Schema::hasTable('discount_variations')) {
                DB::table('discount_variations')->whereIn('variation_id', $inactiveVariationIds)->delete();
            }
        } else {
            DB::table('variation_location_details')->whereIn('product_id', $inactiveProductIds)->delete();
        }

        DB::table('variations')->whereIn('product_id', $inactiveProductIds)->delete();
        DB::table('product_variations')->whereIn('product_id', $inactiveProductIds)->delete();

        if (Schema::hasTable('product_locations')) {
            DB::table('product_locations')->whereIn('product_id', $inactiveProductIds)->delete();
            DB::table('product_locations')
                ->whereNotIn('product_id', DB::table('products')->select('id'))
                ->delete();
        }
        if (Schema::hasTable('product_racks')) {
            DB::table('product_racks')->whereIn('product_id', $inactiveProductIds)->delete();
        }
        if (Schema::hasTable('item_discount_tiers')) {
            DB::table('item_discount_tiers')->whereIn('product_id', $inactiveProductIds)->delete();
        }
        if (Schema::hasTable('res_product_modifier_sets')) {
            DB::table('res_product_modifier_sets')
                ->whereIn('product_id', $inactiveProductIds)
                ->orWhereIn('modifier_set_id', $inactiveProductIds)
                ->delete();
        }
        if (Schema::hasTable('media')) {
            DB::table('media')
                ->where('model_type', 'App\\Product')
                ->whereIn('model_id', $inactiveProductIds)
                ->delete();
        }

        DB::table('products')->whereIn('id', $inactiveProductIds)->delete();
    }

    private function deleteTransactionPaymentAndAccountingRows(array $txIds): void
    {
        if (empty($txIds)) {
            return;
        }

        if (Schema::hasTable('cash_register_transactions')) {
            DB::table('cash_register_transactions')->whereIn('transaction_id', $txIds)->delete();
        }

        $paymentIds = DB::table('transaction_payments')
            ->whereIn('transaction_id', $txIds)
            ->pluck('id')
            ->all();

        if (Schema::hasTable('account_transactions')) {
            DB::table('account_transactions')
                ->where(function ($q) use ($txIds, $paymentIds) {
                    $q->whereIn('transaction_id', $txIds);
                    if (! empty($paymentIds)) {
                        $q->orWhereIn('transaction_payment_id', $paymentIds);
                    }
                })
                ->delete();
        }

        if (! empty($paymentIds)) {
            DB::table('transaction_payments')->whereIn('parent_id', $paymentIds)->delete();
            DB::table('transaction_payments')->whereIn('id', $paymentIds)->delete();
        }

        if (Schema::hasTable('media')) {
            DB::table('media')
                ->where('model_type', 'App\\Transaction')
                ->whereIn('model_id', $txIds)
                ->delete();
        }
    }

    private function deleteTransactionsSafely(array $txIds): void
    {
        if (empty($txIds)) {
            return;
        }

        // Delete child transactions (returns / purchase transfers) before parent records.
        DB::table('transactions')
            ->whereIn('id', $txIds)
            ->where(function ($q) {
                $q->whereNotNull('return_parent_id')
                    ->orWhereNotNull('transfer_parent_id');
            })
            ->delete();

        DB::table('transactions')->whereIn('id', $txIds)->delete();
    }
};
