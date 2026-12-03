<?php

namespace App\Utils;

use App\Product;
use App\ProductSerialNumber;
use App\PurchaseLine;
use App\SerialNumberHistory;
use App\Transaction;
use App\TransactionSellLine;
use Carbon\Carbon;
use Illuminate\Support\Collection;

class SerialNumberUtil extends Util
{
    /**
     * Parse raw serial input (array or newline/comma/semicolon-separated string) into trimmed non-empty strings.
     *
     * @param  array|string|null  $raw
     * @return array
     */
    public function parseSerialInput($raw): array
    {
        if (empty($raw)) {
            return [];
        }

        if (is_string($raw)) {
            $items = preg_split('/[\r\n,;]+/', $raw);
        } elseif (is_array($raw)) {
            $items = $raw;
        } else {
            return [];
        }

        $parsed = [];
        foreach ($items as $item) {
            $trimmed = trim((string) $item);
            if ($trimmed !== '') {
                $parsed[] = $trimmed;
            }
        }

        return $parsed;
    }

    /**
     * Validate that serial list has whole-number quantity match and no duplicates (case-insensitive).
     *
     * @param  array  $serials
     * @param  float  $expectedQty
     * @param  string  $productLabel
     * @return array  Normalized unique serial strings
     *
     * @throws \InvalidArgumentException
     */
    public function validateSerialList(array $serials, float $expectedQty, string $productLabel = ''): array
    {
        $prefix = $productLabel !== '' ? "{$productLabel}: " : '';

        if ($expectedQty <= 0 || abs($expectedQty - round($expectedQty)) > 0.0001) {
            throw new \InvalidArgumentException("{$prefix}Serial-tracked products require a positive whole-number quantity (got {$expectedQty}).");
        }

        $expectedInt = (int) round($expectedQty);
        $clean = $this->parseSerialInput($serials);

        if (count($clean) !== $expectedInt) {
            throw new \InvalidArgumentException("{$prefix}Expected {$expectedInt} serial number(s), but received " . count($clean) . '.');
        }

        $seen = [];
        $duplicates = [];
        foreach ($clean as $serial) {
            if (mb_strlen($serial) > 191) {
                throw new \InvalidArgumentException("{$prefix}Serial number '{$serial}' exceeds 191 characters.");
            }
            $key = mb_strtolower($serial);
            if (isset($seen[$key])) {
                $duplicates[] = $serial;
            }
            $seen[$key] = true;
        }

        if (! empty($duplicates)) {
            $dupList = implode(', ', array_unique($duplicates));
            throw new \InvalidArgumentException("{$prefix}Duplicate serial number(s) entered: {$dupList}");
        }

        return $clean;
    }

    /**
     * Check whether a product has strict serial number tracking enabled.
     *
     * @param  int  $productId
     * @return bool
     */
    public function isProductSerialTracked(int $productId): bool
    {
        return (bool) Product::where('id', $productId)->value('enable_serial_number');
    }

    /**
     * Create serial numbers for a newly received stock-in (purchase or opening_stock).
     *
     * @param  int  $businessId
     * @param  int  $locationId
     * @param  \App\PurchaseLine  $purchaseLine
     * @param  array  $serials
     * @param  int|null  $userId
     * @param  string  $sourceType
     * @return \Illuminate\Support\Collection
     *
     * @throws \InvalidArgumentException
     */
    public function addStockSerials(
        int $businessId,
        int $locationId,
        PurchaseLine $purchaseLine,
        array $serials,
        ?int $userId = null,
        string $sourceType = ProductSerialNumber::SOURCE_PURCHASE
    ): Collection {
        $product = $purchaseLine->product;
        $productLabel = $product ? $product->name : "Product #{$purchaseLine->product_id}";
        $cleanSerials = $this->validateSerialList($serials, (float) $purchaseLine->quantity, $productLabel);

        $existing = ProductSerialNumber::where('business_id', $businessId)
            ->where('product_id', $purchaseLine->product_id)
            ->whereIn('serial_number', $cleanSerials)
            ->pluck('serial_number')
            ->all();

        if (! empty($existing)) {
            throw new \InvalidArgumentException("{$productLabel}: Serial number(s) already exist in system: " . implode(', ', $existing));
        }

        $action = $sourceType === ProductSerialNumber::SOURCE_OPENING_STOCK ? 'opening_stock' : 'purchased';
        $created = collect();

        foreach ($cleanSerials as $serial) {
            $record = ProductSerialNumber::create([
                'business_id' => $businessId,
                'location_id' => $locationId,
                'product_id' => $purchaseLine->product_id,
                'variation_id' => $purchaseLine->variation_id,
                'serial_number' => $serial,
                'status' => ProductSerialNumber::STATUS_IN_STOCK,
                'source_type' => $sourceType,
                'purchase_transaction_id' => $purchaseLine->transaction_id,
                'purchase_line_id' => $purchaseLine->id,
                'created_by' => $userId,
            ]);

            $this->recordHistory(
                $businessId,
                $record->id,
                $action,
                $purchaseLine->transaction_id,
                null,
                $locationId,
                null,
                ProductSerialNumber::STATUS_IN_STOCK,
                null,
                $userId
            );

            $created->push($record);
        }

        return $created;
    }

    /**
     * Synchronize serial numbers on a purchase line during Purchase create/edit/status change.
     *
     * @param  \App\Transaction  $transaction
     * @param  \App\PurchaseLine  $purchaseLine
     * @param  array  $rawSerials
     * @param  int|null  $userId
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public function syncPurchaseLineSerials(
        Transaction $transaction,
        PurchaseLine $purchaseLine,
        array $rawSerials,
        ?int $userId = null
    ): void {
        $existingSerials = ProductSerialNumber::where('purchase_line_id', $purchaseLine->id)->get();

        // If purchase is not received yet, do not hold active in-stock serials
        if ($transaction->status !== 'received') {
            $this->ensureAllInStockOrEmpty($existingSerials, 'changing purchase status away from received');
            if ($existingSerials->isNotEmpty()) {
                ProductSerialNumber::whereIn('id', $existingSerials->pluck('id'))->delete();
            }

            return;
        }

        $product = $purchaseLine->product;
        $productLabel = $product ? $product->name : "Product #{$purchaseLine->product_id}";
        $cleanSerials = $this->validateSerialList($rawSerials, (float) $purchaseLine->quantity, $productLabel);

        // If no serials existed before, simply add all
        if ($existingSerials->isEmpty()) {
            $this->addStockSerials(
                (int) $transaction->business_id,
                (int) $transaction->location_id,
                $purchaseLine,
                $cleanSerials,
                $userId,
                ProductSerialNumber::SOURCE_PURCHASE
            );

            return;
        }

        $desiredByKey = [];
        foreach ($cleanSerials as $s) {
            $desiredByKey[mb_strtolower($s)] = $s;
        }

        foreach ($existingSerials as $record) {
            $key = mb_strtolower($record->serial_number);
            // Block removing any serial that is already sold, transferred out, or returned
            if (! isset($desiredByKey[$key]) && $record->status !== ProductSerialNumber::STATUS_IN_STOCK) {
                throw new \InvalidArgumentException(
                    "{$productLabel}: Serial '{$record->serial_number}' cannot be removed because its status is '{$record->status}'."
                );
            }
            if (! isset($desiredByKey[$key]) && (int) $record->location_id !== (int) $transaction->location_id) {
                throw new \InvalidArgumentException(
                    "{$productLabel}: Serial '{$record->serial_number}' cannot be removed because it was moved to another location."
                );
            }
        }

        $this->applySerialDiff(
            (int) $transaction->business_id,
            (int) $transaction->location_id,
            $purchaseLine,
            $existingSerials,
            $desiredByKey,
            ProductSerialNumber::SOURCE_PURCHASE,
            'purchased',
            $userId
        );
    }

    /**
     * Synchronize only the remaining in-stock serial numbers on an Opening Stock purchase line.
     * Already sold/returned serials on that line remain untouched.
     *
     * @param  int  $businessId
     * @param  int  $locationId
     * @param  \App\PurchaseLine  $purchaseLine
     * @param  array|string  $rawInStockSerials
     * @param  float  $expectedInStockQty
     * @param  int|null  $userId
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public function syncOpeningStockInStockSerials(
        int $businessId,
        int $locationId,
        PurchaseLine $purchaseLine,
        $rawInStockSerials,
        float $expectedInStockQty,
        ?int $userId = null
    ): void {
        $existingInStock = ProductSerialNumber::where('purchase_line_id', $purchaseLine->id)
            ->where('status', ProductSerialNumber::STATUS_IN_STOCK)
            ->where('location_id', $locationId)
            ->get();

        if ($expectedInStockQty == 0.0) {
            if ($existingInStock->isNotEmpty()) {
                ProductSerialNumber::whereIn('id', $existingInStock->pluck('id'))->delete();
            }

            return;
        }

        $product = $purchaseLine->product;
        $productLabel = $product ? $product->name : "Product #{$purchaseLine->product_id}";
        $cleanSerials = $this->validateSerialList($this->parseSerialInput($rawInStockSerials), $expectedInStockQty, $productLabel);

        $desiredByKey = [];
        foreach ($cleanSerials as $s) {
            $desiredByKey[mb_strtolower($s)] = $s;
        }

        $this->applySerialDiff(
            $businessId,
            $locationId,
            $purchaseLine,
            $existingInStock,
            $desiredByKey,
            ProductSerialNumber::SOURCE_OPENING_STOCK,
            'opening_stock',
            $userId
        );
    }

    protected function applySerialDiff(
        int $businessId,
        int $locationId,
        PurchaseLine $purchaseLine,
        Collection $existingSerials,
        array $desiredByKey,
        string $sourceType,
        string $action,
        ?int $userId = null
    ): void {
        $product = $purchaseLine->product;
        $productLabel = $product ? $product->name : "Product #{$purchaseLine->product_id}";

        $existingByKey = [];
        $toDeleteIds = [];
        foreach ($existingSerials as $record) {
            $key = mb_strtolower($record->serial_number);
            $existingByKey[$key] = $record;
            if (! isset($desiredByKey[$key])) {
                $toDeleteIds[] = $record->id;
            }
        }

        if (! empty($toDeleteIds)) {
            ProductSerialNumber::whereIn('id', $toDeleteIds)->delete();
        }

        $toAdd = [];
        foreach ($desiredByKey as $key => $serial) {
            if (! isset($existingByKey[$key])) {
                $toAdd[] = $serial;
            }
        }

        if (! empty($toAdd)) {
            $conflicts = ProductSerialNumber::where('business_id', $businessId)
                ->where('product_id', $purchaseLine->product_id)
                ->whereIn('serial_number', $toAdd)
                ->pluck('serial_number')
                ->all();

            if (! empty($conflicts)) {
                throw new \InvalidArgumentException(
                    "{$productLabel}: Serial number(s) already exist in system: " . implode(', ', $conflicts)
                );
            }

            foreach ($toAdd as $serial) {
                $record = ProductSerialNumber::create([
                    'business_id' => $businessId,
                    'location_id' => $locationId,
                    'product_id' => $purchaseLine->product_id,
                    'variation_id' => $purchaseLine->variation_id,
                    'serial_number' => $serial,
                    'status' => ProductSerialNumber::STATUS_IN_STOCK,
                    'source_type' => $sourceType,
                    'purchase_transaction_id' => $purchaseLine->transaction_id,
                    'purchase_line_id' => $purchaseLine->id,
                    'created_by' => $userId,
                ]);

                $this->recordHistory(
                    $businessId,
                    $record->id,
                    $action,
                    (int) $purchaseLine->transaction_id,
                    null,
                    $locationId,
                    null,
                    ProductSerialNumber::STATUS_IN_STOCK,
                    null,
                    $userId
                );
            }
        }
    }

    /**
     * Remove serials linked to deleted purchase lines, blocking if any serial is already sold or moved.
     *
     * @param  iterable  $purchaseLineIds
     * @param  int|null  $locationId
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public function deletePurchaseLinesSerials(iterable $purchaseLineIds, ?int $locationId = null): void
    {
        $ids = collect($purchaseLineIds)->filter()->all();
        if (empty($ids)) {
            return;
        }

        $serials = ProductSerialNumber::whereIn('purchase_line_id', $ids)->get();
        if ($serials->isEmpty()) {
            return;
        }

        $this->ensureAllInStockOrEmpty($serials, 'deleting purchase', $locationId);
        ProductSerialNumber::whereIn('id', $serials->pluck('id'))->delete();
    }

    /**
     * Reserve/sell selected serial numbers for a finalized sell line using row-level DB locks.
     *
     * @param  int  $businessId
     * @param  int  $locationId
     * @param  \App\Transaction  $sellTransaction
     * @param  \App\TransactionSellLine  $sellLine
     * @param  array|string  $rawSerials
     * @param  int|null  $userId
     * @return \Illuminate\Support\Collection
     *
     * @throws \InvalidArgumentException
     */
    public function sellSerials(
        int $businessId,
        int $locationId,
        Transaction $sellTransaction,
        TransactionSellLine $sellLine,
        $rawSerials,
        ?int $userId = null
    ): Collection {
        $product = $sellLine->product;
        $productLabel = $product ? $product->name : "Product #{$sellLine->product_id}";
        $cleanSerials = $this->validateSerialList($this->parseSerialInput($rawSerials), (float) $sellLine->quantity, $productLabel);

        // Lock matching available serials at this location to prevent race conditions
        $matched = ProductSerialNumber::where('business_id', $businessId)
            ->where('location_id', $locationId)
            ->where('product_id', $sellLine->product_id)
            ->where('variation_id', $sellLine->variation_id)
            ->where('status', ProductSerialNumber::STATUS_IN_STOCK)
            ->whereIn('serial_number', $cleanSerials)
            ->lockForUpdate()
            ->get();

        $matchedMap = [];
        foreach ($matched as $record) {
            $matchedMap[mb_strtolower($record->serial_number)] = $record;
        }

        $unavailable = [];
        foreach ($cleanSerials as $serial) {
            if (! isset($matchedMap[mb_strtolower($serial)])) {
                $unavailable[] = $serial;
            }
        }

        if (! empty($unavailable)) {
            throw new \InvalidArgumentException(
                "{$productLabel}: Serial number(s) not available in stock at this location: " . implode(', ', $unavailable)
            );
        }

        $now = Carbon::now();
        foreach ($matched as $record) {
            $fromStatus = $record->status;
            $record->status = ProductSerialNumber::STATUS_SOLD;
            $record->sell_transaction_id = $sellTransaction->id;
            $record->sell_line_id = $sellLine->id;
            $record->sold_at = $now;
            $record->save();

            $this->recordHistory(
                $businessId,
                $record->id,
                'sold',
                (int) $sellTransaction->id,
                $locationId,
                $locationId,
                $fromStatus,
                ProductSerialNumber::STATUS_SOLD,
                null,
                $userId
            );
        }

        return $matched;
    }

    /**
     * Release sold serials back to in_stock when a final sale is edited or deleted.
     *
     * @param  \App\Transaction  $sellTransaction
     * @param  int|null  $userId
     * @param  string  $action
     * @return void
     */
    public function releaseSellSerials(
        Transaction $sellTransaction,
        ?int $userId = null,
        string $action = 'reverted'
    ): void {
        $serials = ProductSerialNumber::where('sell_transaction_id', $sellTransaction->id)
            ->where('status', ProductSerialNumber::STATUS_SOLD)
            ->lockForUpdate()
            ->get();

        foreach ($serials as $record) {
            $fromStatus = $record->status;
            $record->status = ProductSerialNumber::STATUS_IN_STOCK;
            $record->sell_transaction_id = null;
            $record->sell_line_id = null;
            $record->sold_at = null;
            $record->save();

            $this->recordHistory(
                (int) $sellTransaction->business_id,
                $record->id,
                $action,
                (int) $sellTransaction->id,
                (int) $record->location_id,
                (int) $record->location_id,
                $fromStatus,
                ProductSerialNumber::STATUS_IN_STOCK,
                null,
                $userId
            );
        }
    }

    /**
     * Mark specific sold serials as returned back into stock on a Sell Return.
     *
     * @param  \App\Transaction  $returnTransaction
     * @param  \App\TransactionSellLine  $sellLine
     * @param  array|string  $rawSerials
     * @param  float  $returnQty
     * @param  int|null  $userId
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public function returnSoldSerials(
        Transaction $returnTransaction,
        TransactionSellLine $sellLine,
        $rawSerials,
        float $returnQty,
        ?int $userId = null
    ): void {
        $product = $sellLine->product;
        $productLabel = $product ? $product->name : "Product #{$sellLine->product_id}";
        $cleanSerials = $this->validateSerialList($this->parseSerialInput($rawSerials), $returnQty, $productLabel);

        $matched = ProductSerialNumber::where('business_id', $returnTransaction->business_id)
            ->where('sell_line_id', $sellLine->id)
            ->where('status', ProductSerialNumber::STATUS_SOLD)
            ->whereIn('serial_number', $cleanSerials)
            ->lockForUpdate()
            ->get();

        if ($matched->count() !== count($cleanSerials)) {
            throw new \InvalidArgumentException("{$productLabel}: One or more selected serial numbers are not currently sold on this invoice.");
        }

        foreach ($matched as $record) {
            $fromStatus = $record->status;
            $fromLocation = (int) $record->location_id;
            $targetLocation = (int) $returnTransaction->location_id;

            $record->status = ProductSerialNumber::STATUS_IN_STOCK;
            $record->location_id = $targetLocation;
            $record->sell_transaction_id = null;
            $record->sell_line_id = null;
            $record->sold_at = null;
            $record->return_transaction_id = $returnTransaction->id;
            $record->source_type = ProductSerialNumber::SOURCE_SELL_RETURN;
            $record->save();

            $this->recordHistory(
                (int) $returnTransaction->business_id,
                $record->id,
                'sell_returned',
                (int) $returnTransaction->id,
                $fromLocation,
                $targetLocation,
                $fromStatus,
                ProductSerialNumber::STATUS_IN_STOCK,
                null,
                $userId
            );
        }
    }

    /**
     * Mark specific in-stock serials as returned to supplier on a Purchase Return.
     *
     * @param  \App\Transaction  $returnTransaction
     * @param  \App\PurchaseLine  $purchaseLine
     * @param  array|string  $rawSerials
     * @param  float  $returnQty
     * @param  int|null  $userId
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public function returnPurchaseSerials(
        Transaction $returnTransaction,
        PurchaseLine $purchaseLine,
        $rawSerials,
        float $returnQty,
        ?int $userId = null
    ): void {
        $product = $purchaseLine->product;
        $productLabel = $product ? $product->name : "Product #{$purchaseLine->product_id}";
        $cleanSerials = $this->validateSerialList($this->parseSerialInput($rawSerials), $returnQty, $productLabel);

        $matched = ProductSerialNumber::where('business_id', $returnTransaction->business_id)
            ->where('location_id', $returnTransaction->location_id)
            ->where('product_id', $purchaseLine->product_id)
            ->where('variation_id', $purchaseLine->variation_id)
            ->where('status', ProductSerialNumber::STATUS_IN_STOCK)
            ->whereIn('serial_number', $cleanSerials)
            ->lockForUpdate()
            ->get();

        if ($matched->count() !== count($cleanSerials)) {
            throw new \InvalidArgumentException("{$productLabel}: One or more selected serial numbers are not available in stock for purchase return.");
        }

        foreach ($matched as $record) {
            $fromStatus = $record->status;
            $record->status = ProductSerialNumber::STATUS_RETURNED_TO_SUPPLIER;
            $record->return_transaction_id = $returnTransaction->id;
            $record->save();

            $this->recordHistory(
                (int) $returnTransaction->business_id,
                $record->id,
                'purchase_returned',
                (int) $returnTransaction->id,
                (int) $record->location_id,
                null,
                $fromStatus,
                ProductSerialNumber::STATUS_RETURNED_TO_SUPPLIER,
                null,
                $userId
            );
        }
    }

    /**
     * Transfer in-stock serials from source location to destination location.
     *
     * @param  int  $businessId
     * @param  int  $fromLocationId
     * @param  int  $toLocationId
     * @param  int  $productId
     * @param  int  $variationId
     * @param  array|string  $rawSerials
     * @param  float  $qty
     * @param  int  $transferTransactionId
     * @param  int|null  $userId
     * @return void
     *
     * @throws \InvalidArgumentException
     */
    public function transferSerials(
        int $businessId,
        int $fromLocationId,
        int $toLocationId,
        int $productId,
        int $variationId,
        $rawSerials,
        float $qty,
        int $transferTransactionId,
        ?int $userId = null
    ): void {
        $product = Product::find($productId);
        $productLabel = $product ? $product->name : "Product #{$productId}";
        $cleanSerials = $this->validateSerialList($this->parseSerialInput($rawSerials), $qty, $productLabel);

        $matched = ProductSerialNumber::where('business_id', $businessId)
            ->where('location_id', $fromLocationId)
            ->where('product_id', $productId)
            ->where('variation_id', $variationId)
            ->where('status', ProductSerialNumber::STATUS_IN_STOCK)
            ->whereIn('serial_number', $cleanSerials)
            ->lockForUpdate()
            ->get();

        if ($matched->count() !== count($cleanSerials)) {
            throw new \InvalidArgumentException("{$productLabel}: One or more selected serial numbers are not available at source location.");
        }

        foreach ($matched as $record) {
            $record->location_id = $toLocationId;
            $record->save();

            $this->recordHistory(
                $businessId,
                $record->id,
                'transferred',
                $transferTransactionId,
                $fromLocationId,
                $toLocationId,
                ProductSerialNumber::STATUS_IN_STOCK,
                ProductSerialNumber::STATUS_IN_STOCK,
                null,
                $userId
            );
        }
    }

    /**
     * Get available in_stock serial numbers for a variation at a location.
     *
     * @param  int  $businessId
     * @param  int  $locationId
     * @param  int  $variationId
     * @param  string|null  $search
     * @param  int  $limit
     * @return \Illuminate\Support\Collection
     */
    public function getAvailableSerials(
        int $businessId,
        int $locationId,
        int $variationId,
        ?string $search = null,
        int $limit = 100
    ): Collection {
        $query = ProductSerialNumber::where('business_id', $businessId)
            ->where('location_id', $locationId)
            ->where('variation_id', $variationId)
            ->where('status', ProductSerialNumber::STATUS_IN_STOCK);

        if (! empty($search)) {
            $query->where('serial_number', 'like', '%' . trim($search) . '%');
        }

        return $query->orderBy('id', 'asc')
            ->limit($limit)
            ->get(['id', 'serial_number', 'purchase_transaction_id', 'created_at']);
    }

    /**
     * Search serial numbers across the business with full product, purchase, and sale context.
     *
     * @param  int  $businessId
     * @param  string|null  $search
     * @param  array  $filters
     * @param  int  $perPage
     * @return \Illuminate\Contracts\Pagination\LengthAwarePaginator
     */
    public function searchSerials(int $businessId, ?string $search = null, array $filters = [], int $perPage = 25)
    {
        $query = ProductSerialNumber::with([
            'product',
            'variation',
            'location',
            'purchase_transaction.contact',
            'sell_transaction.contact',
        ])->where('business_id', $businessId);

        if (! empty($search)) {
            $term = '%' . trim($search) . '%';
            $query->where(function ($q) use ($term) {
                $q->where('serial_number', 'like', $term)
                    ->orWhereHas('product', function ($pq) use ($term) {
                        $pq->where('name', 'like', $term)
                            ->orWhere('sku', 'like', $term);
                    });
            });
        }

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['location_id'])) {
            $query->where('location_id', $filters['location_id']);
        }
        if (! empty($filters['product_id'])) {
            $query->where('product_id', $filters['product_id']);
        }

        return $query->orderBy('id', 'desc')->paginate($perPage);
    }

    /**
     * Resolve serial numbers associated with each transaction row in variation stock history.
     *
     * @param  int  $businessId
     * @param  int  $variationId
     * @param  array  $stockHistory
     * @return array<int, array<int, array{id: int, serial_number: string, status: string}>>
     */
    public function getSerialNumbersByStockHistory(int $businessId, int $variationId, array $stockHistory): array
    {
        $txIds = collect($stockHistory)
            ->pluck('transaction_id')
            ->filter()
            ->map(function ($id) {
                return (int) $id;
            })
            ->unique()
            ->values()
            ->all();

        if (empty($txIds)) {
            return [];
        }

        // Use actual DB transaction types and transfer parent links so all stock movements resolve reliably.
        $transactions = Transaction::where('business_id', $businessId)
            ->whereIn('id', $txIds)
            ->get(['id', 'type', 'transfer_parent_id'])
            ->keyBy('id');

        $purchaseTxIds = [];
        $sellTxIds = [];
        $sellReturnTxIds = [];
        $purchaseReturnTxIds = [];
        $transferParentByTx = [];

        foreach ($txIds as $txId) {
            $tx = $transactions->get($txId);
            if (! $tx) {
                continue;
            }
            if (in_array($tx->type, ['purchase', 'opening_stock'], true)) {
                $purchaseTxIds[] = $txId;
            } elseif ($tx->type === 'sell') {
                $sellTxIds[] = $txId;
            } elseif ($tx->type === 'sell_return') {
                $sellReturnTxIds[] = $txId;
            } elseif ($tx->type === 'purchase_return') {
                $purchaseReturnTxIds[] = $txId;
            } elseif ($tx->type === 'sell_transfer') {
                $transferParentByTx[$txId] = $txId;
            } elseif ($tx->type === 'purchase_transfer') {
                $transferParentByTx[$txId] = (int) ($tx->transfer_parent_id ?: $txId);
            }
        }

        $result = [];

        if (! empty($purchaseTxIds)) {
            $purchased = ProductSerialNumber::where('business_id', $businessId)
                ->where('variation_id', $variationId)
                ->whereIn('purchase_transaction_id', $purchaseTxIds)
                ->orderBy('id', 'asc')
                ->get(['id', 'serial_number', 'status', 'purchase_transaction_id']);

            foreach ($purchased as $sn) {
                $txId = (int) $sn->purchase_transaction_id;
                $result[$txId][$sn->id] = [
                    'id' => (int) $sn->id,
                    'serial_number' => $sn->serial_number,
                    'status' => $sn->status,
                ];
            }
        }

        $historyTxIds = array_values(array_unique(array_merge(
            $sellTxIds,
            $sellReturnTxIds,
            $purchaseReturnTxIds,
            array_values($transferParentByTx)
        )));

        if (! empty($historyTxIds)) {
            $historyRows = SerialNumberHistory::join('product_serial_numbers as psn', 'psn.id', '=', 'serial_number_histories.serial_number_id')
                ->where('serial_number_histories.business_id', $businessId)
                ->where('psn.variation_id', $variationId)
                ->whereIn('serial_number_histories.transaction_id', $historyTxIds)
                ->whereIn('serial_number_histories.action', ['sold', 'reverted', 'sell_returned', 'returned_to_supplier', 'transferred'])
                ->orderBy('serial_number_histories.id', 'asc')
                ->get([
                    'serial_number_histories.transaction_id',
                    'serial_number_histories.action',
                    'psn.id as serial_id',
                    'psn.serial_number',
                    'psn.status',
                ]);

            $latestByTxSerial = [];
            foreach ($historyRows as $hr) {
                $latestByTxSerial[(int) $hr->transaction_id][(int) $hr->serial_id] = $hr;
            }

            $actionByTxMap = [
                'sold' => $sellTxIds,
                'sell_returned' => $sellReturnTxIds,
                'returned_to_supplier' => $purchaseReturnTxIds,
            ];

            foreach ($actionByTxMap as $expectedAction => $groupTxIds) {
                foreach ($groupTxIds as $txId) {
                    foreach (($latestByTxSerial[$txId] ?? []) as $sId => $hr) {
                        if ($hr->action === $expectedAction) {
                            $result[$txId][$sId] = [
                                'id' => $sId,
                                'serial_number' => $hr->serial_number,
                                'status' => $hr->status,
                            ];
                        }
                    }
                }
            }

            foreach ($transferParentByTx as $rowTxId => $lookupTxId) {
                foreach (($latestByTxSerial[$lookupTxId] ?? []) as $sId => $hr) {
                    if ($hr->action === 'transferred') {
                        $result[$rowTxId][$sId] = [
                            'id' => $sId,
                            'serial_number' => $hr->serial_number,
                            'status' => $hr->status,
                        ];
                    }
                }
            }
        }

        foreach ($result as $txId => $items) {
            $result[$txId] = array_values($items);
        }

        return $result;
    }

    protected function ensureAllInStockOrEmpty(Collection $serials, string $context, ?int $expectedLocationId = null): void
    {
        foreach ($serials as $record) {
            if ($record->status !== ProductSerialNumber::STATUS_IN_STOCK) {
                throw new \InvalidArgumentException(
                    "Cannot proceed with {$context}: serial '{$record->serial_number}' already has status '{$record->status}'."
                );
            }
            if ($expectedLocationId !== null && (int) $record->location_id !== $expectedLocationId) {
                throw new \InvalidArgumentException(
                    "Cannot proceed with {$context}: serial '{$record->serial_number}' is no longer at the original location."
                );
            }
        }
    }

    protected function recordHistory(
        int $businessId,
        int $serialNumberId,
        string $action,
        ?int $transactionId,
        ?int $fromLocationId,
        ?int $toLocationId,
        ?string $fromStatus,
        ?string $toStatus,
        ?string $notes = null,
        ?int $userId = null
    ): void {
        SerialNumberHistory::create([
            'business_id' => $businessId,
            'serial_number_id' => $serialNumberId,
            'action' => $action,
            'transaction_id' => $transactionId,
            'from_location_id' => $fromLocationId,
            'to_location_id' => $toLocationId,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'notes' => $notes,
            'created_by' => $userId,
        ]);
    }
}
