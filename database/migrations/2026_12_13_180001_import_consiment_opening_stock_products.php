<?php

use App\Brands;
use App\BusinessLocation;
use App\Product;
use App\ProductSerialNumber;
use App\ProductVariation;
use App\PurchaseLine;
use App\Transaction;
use App\Variation;
use App\VariationLocationDetails;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Import Invoice 320679 and Extra Sheets consignment products as Opening Stock
     * exclusively into the `consiment` Business Location with dummy 0.00 prices.
     *
     * @return void
     */
    public function up()
    {
        $business = DB::table('business')->orderBy('id')->first();
        if (empty($business)) {
            return;
        }

        $businessId = (int) $business->id;
        $userId = (int) ($business->owner_id ?? DB::table('users')->where('business_id', $businessId)->value('id') ?? 1);

        $unit = DB::table('units')
            ->where('business_id', $businessId)
            ->where(function ($q) {
                $q->where('short_name', 'Pc(s)')
                    ->orWhere('actual_name', 'Pieces');
            })
            ->orderBy('id')
            ->first();
        if (empty($unit)) {
            $unit = DB::table('units')->where('business_id', $businessId)->orderBy('id')->first();
        }
        if (empty($unit)) {
            return;
        }
        $unitId = (int) $unit->id;

        $fyMonth = (int) ($business->fy_start_month ?? 1);
        if ($fyMonth < 1 || $fyMonth > 12) {
            $fyMonth = 1;
        }
        $fyStart = Carbon::create(Carbon::now()->year, $fyMonth, 1, 0, 0, 0);
        if ($fyStart->isFuture()) {
            $fyStart->subYear();
        }
        $openingStockDate = $fyStart->toDateTimeString();
        $now = Carbon::now()->toDateTimeString();

        $items = $this->getConsimentCatalog();

        DB::disableQueryLog();
        DB::transaction(function () use (
            $businessId,
            $userId,
            $unitId,
            $openingStockDate,
            $now,
            $items
        ) {
            // Find `consiment` location (case-insensitive) or create it safely if absent on live DB
            $consimentLocation = BusinessLocation::where('business_id', $businessId)
                ->whereRaw('LOWER(TRIM(name)) = ?', ['consiment'])
                ->first();

            if (empty($consimentLocation)) {
                $templateLocation = BusinessLocation::where('business_id', $businessId)
                    ->orderBy('id')
                    ->first();

                $locCount = BusinessLocation::where('business_id', $businessId)->withTrashed()->count() + 1;
                $consimentLocation = BusinessLocation::create([
                    'business_id' => $businessId,
                    'location_id' => 'BL' . str_pad((string) $locCount, 4, '0', STR_PAD_LEFT),
                    'name' => 'consiment',
                    'country' => $templateLocation->country ?? 'Sri Lanka',
                    'state' => $templateLocation->state ?? '',
                    'city' => $templateLocation->city ?? '',
                    'zip_code' => $templateLocation->zip_code ?? '',
                    'invoice_scheme_id' => $templateLocation->invoice_scheme_id ?? 1,
                    'sale_invoice_scheme_id' => $templateLocation->sale_invoice_scheme_id ?? 1,
                    'invoice_layout_id' => $templateLocation->invoice_layout_id ?? 1,
                    'sale_invoice_layout_id' => $templateLocation->sale_invoice_layout_id ?? 1,
                    'print_receipt_on_invoice' => 1,
                    'receipt_printer_type' => 'browser',
                    'is_active' => 1,
                    'default_payment_accounts' => $templateLocation->default_payment_accounts ?? null,
                ]);
            }

            $locationId = (int) $consimentLocation->id;

            $brandCache = [];
            $resolveBrandId = function (?string $brandName) use ($businessId, $userId, &$brandCache) {
                $clean = trim((string) $brandName);
                if ($clean === '') {
                    return null;
                }

                $normalizedKey = mb_strtolower(preg_replace('/[\s\-]+/', '', $clean));
                if ($normalizedKey === 'emark') {
                    $clean = 'E-mark';
                }

                if (isset($brandCache[$normalizedKey])) {
                    return $brandCache[$normalizedKey];
                }

                $existing = Brands::where('business_id', $businessId)
                    ->get()
                    ->first(function ($b) use ($normalizedKey) {
                        return mb_strtolower(preg_replace('/[\s\-]+/', '', $b->name)) === $normalizedKey;
                    });

                if (empty($existing)) {
                    $existing = Brands::create([
                        'business_id' => $businessId,
                        'name' => $clean,
                        'created_by' => $userId,
                    ]);
                }

                $brandCache[$normalizedKey] = (int) $existing->id;

                return $brandCache[$normalizedKey];
            };

            $dummyCost = 0.0;
            $dummySell = 0.0;

            foreach ($items as $item) {
                $name = trim($item['name']);
                $sku = trim($item['sku']);
                $brandId = $resolveBrandId($item['brand'] ?? null);
                $serials = array_values($item['serials'] ?? []);
                $enableSerial = count($serials) > 0 ? 1 : 0;
                $qty = $enableSerial ? count($serials) : (int) ($item['qty'] ?? 1);

                // Match by exact SKU or case-insensitive name so reruns remain idempotent
                $product = Product::where('business_id', $businessId)
                    ->where('sku', $sku)
                    ->first();

                if (empty($product)) {
                    $product = Product::where('business_id', $businessId)
                        ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                        ->first();
                }

                if (empty($product)) {
                    $product = Product::create([
                        'name' => $name,
                        'business_id' => $businessId,
                        'type' => 'single',
                        'unit_id' => $unitId,
                        'brand_id' => $brandId,
                        'tax' => null,
                        'tax_type' => 'exclusive',
                        'enable_stock' => 1,
                        'alert_quantity' => 0,
                        'sku' => $sku,
                        'barcode_type' => 'C128',
                        'enable_sr_no' => 0,
                        'enable_serial_number' => $enableSerial,
                        'warranty_id' => null,
                        'created_by' => $userId,
                        'is_inactive' => 0,
                        'not_for_selling' => 0,
                    ]);
                } elseif ($enableSerial === 1 && (int) $product->enable_serial_number !== 1) {
                    $product->enable_serial_number = 1;
                    $product->save();
                }

                // Assign ONLY to `consiment` location
                DB::table('product_locations')->updateOrInsert([
                    'product_id' => $product->id,
                    'location_id' => $locationId,
                ]);

                $productVariation = ProductVariation::where('product_id', $product->id)->first();
                if (empty($productVariation)) {
                    $productVariation = ProductVariation::create([
                        'name' => 'DUMMY',
                        'product_id' => $product->id,
                        'is_dummy' => 1,
                    ]);
                }

                $variation = Variation::where('product_id', $product->id)->first();
                if (empty($variation)) {
                    $variation = Variation::create([
                        'name' => 'DUMMY',
                        'product_id' => $product->id,
                        'sub_sku' => $product->sku,
                        'product_variation_id' => $productVariation->id,
                        'default_purchase_price' => $dummyCost,
                        'dpp_inc_tax' => $dummyCost,
                        'profit_percent' => 0,
                        'default_sell_price' => $dummySell,
                        'sell_price_inc_tax' => $dummySell,
                    ]);
                }

                // Opening Stock at `consiment` location (idempotent guard)
                $existingOpening = Transaction::where('business_id', $businessId)
                    ->where('type', 'opening_stock')
                    ->where('opening_stock_product_id', $product->id)
                    ->where('location_id', $locationId)
                    ->exists();

                if (! $existingOpening && $qty > 0) {
                    $vld = VariationLocationDetails::where('variation_id', $variation->id)
                        ->where('product_id', $product->id)
                        ->where('product_variation_id', $productVariation->id)
                        ->where('location_id', $locationId)
                        ->first();

                    if (empty($vld)) {
                        VariationLocationDetails::create([
                            'variation_id' => $variation->id,
                            'product_id' => $product->id,
                            'product_variation_id' => $productVariation->id,
                            'location_id' => $locationId,
                            'qty_available' => $qty,
                        ]);
                    } else {
                        $vld->qty_available += $qty;
                        $vld->save();
                    }

                    $openingTx = Transaction::create([
                        'type' => 'opening_stock',
                        'opening_stock_product_id' => $product->id,
                        'status' => 'received',
                        'business_id' => $businessId,
                        'transaction_date' => $openingStockDate,
                        'additional_notes' => 'Consignment opening stock import (Invoice 320679 / Extra Sheets)',
                        'total_before_tax' => 0,
                        'location_id' => $locationId,
                        'final_total' => 0,
                        'payment_status' => 'paid',
                        'created_by' => $userId,
                    ]);

                    $purchaseLine = new PurchaseLine([
                        'product_id' => $product->id,
                        'variation_id' => $variation->id,
                        'quantity' => $qty,
                        'pp_without_discount' => $dummyCost,
                        'discount_percent' => 0,
                        'purchase_price' => $dummyCost,
                        'purchase_price_inc_tax' => $dummyCost,
                        'item_tax' => 0,
                        'tax_id' => null,
                    ]);
                    $openingTx->purchase_lines()->save($purchaseLine);

                    if ($enableSerial === 1) {
                        $cleanSerials = array_values(array_unique(array_filter(array_map('trim', $serials), function ($s) {
                            return $s !== '';
                        })));

                        $existingSerialsLower = DB::table('product_serial_numbers')
                            ->where('business_id', $businessId)
                            ->where('product_id', $product->id)
                            ->whereIn('serial_number', $cleanSerials)
                            ->pluck('serial_number')
                            ->map(function ($s) {
                                return mb_strtolower((string) $s);
                            })
                            ->flip()
                            ->all();

                        $serialRows = [];
                        foreach ($cleanSerials as $serial) {
                            if (isset($existingSerialsLower[mb_strtolower($serial)])) {
                                continue;
                            }
                            $serialRows[] = [
                                'business_id' => $businessId,
                                'location_id' => $locationId,
                                'product_id' => $product->id,
                                'variation_id' => $variation->id,
                                'serial_number' => $serial,
                                'status' => ProductSerialNumber::STATUS_IN_STOCK,
                                'source_type' => ProductSerialNumber::SOURCE_OPENING_STOCK,
                                'purchase_transaction_id' => $openingTx->id,
                                'purchase_line_id' => $purchaseLine->id,
                                'created_by' => $userId,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }

                        if (! empty($serialRows)) {
                            DB::table('product_serial_numbers')->insert($serialRows);

                            $insertedSerialIds = DB::table('product_serial_numbers')
                                ->where('business_id', $businessId)
                                ->where('product_id', $product->id)
                                ->where('purchase_line_id', $purchaseLine->id)
                                ->pluck('id')
                                ->all();

                            $historyRows = [];
                            foreach ($insertedSerialIds as $snId) {
                                $historyRows[] = [
                                    'business_id' => $businessId,
                                    'serial_number_id' => $snId,
                                    'action' => 'opening_stock',
                                    'transaction_id' => $openingTx->id,
                                    'from_location_id' => null,
                                    'to_location_id' => $locationId,
                                    'from_status' => null,
                                    'to_status' => ProductSerialNumber::STATUS_IN_STOCK,
                                    'notes' => null,
                                    'created_by' => $userId,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ];
                            }

                            if (! empty($historyRows)) {
                                DB::table('serial_number_histories')->insert($historyRows);
                            }
                        }
                    }
                }
            }
        });
    }

    /**
     * Reverse the consignment opening stock import cleanly if no sales/purchases occurred.
     *
     * @return void
     */
    public function down()
    {
        $business = DB::table('business')->orderBy('id')->first();
        if (empty($business)) {
            return;
        }
        $businessId = (int) $business->id;

        foreach ($this->getConsimentCatalog() as $item) {
            $product = Product::where('business_id', $businessId)
                ->where('sku', trim($item['sku']))
                ->first();

            if (empty($product)) {
                continue;
            }

            $hasNonOpeningActivity = DB::table('transaction_sell_lines')->where('product_id', $product->id)->exists()
                || DB::table('purchase_lines as pl')
                    ->join('transactions as t', 'pl.transaction_id', '=', 't.id')
                    ->where('pl.product_id', $product->id)
                    ->where('t.type', '!=', 'opening_stock')
                    ->exists();

            if ($hasNonOpeningActivity) {
                continue;
            }

            DB::transaction(function () use ($product, $businessId) {
                $openingTxIds = Transaction::where('business_id', $businessId)
                    ->where('type', 'opening_stock')
                    ->where('opening_stock_product_id', $product->id)
                    ->pluck('id')
                    ->all();

                ProductSerialNumber::where('business_id', $businessId)
                    ->where('product_id', $product->id)
                    ->delete();

                if (! empty($openingTxIds)) {
                    PurchaseLine::whereIn('transaction_id', $openingTxIds)->delete();
                    Transaction::whereIn('id', $openingTxIds)->delete();
                }

                $variationIds = Variation::where('product_id', $product->id)->pluck('id')->all();
                if (! empty($variationIds)) {
                    DB::table('variation_location_details')->whereIn('variation_id', $variationIds)->delete();
                }
                Variation::where('product_id', $product->id)->forceDelete();
                ProductVariation::where('product_id', $product->id)->delete();
                DB::table('product_locations')->where('product_id', $product->id)->delete();
                $product->delete();
            });
        }
    }

    /**
     * Consignment items from Invoice 320679 and Extra Sheets (37 products, 38 qty, 36 serials).
     *
     * @return array<int, array<string, mixed>>
     */
    private function getConsimentCatalog(): array
    {
        return [
            // --- Sheet 1: Invoice 320679 (33 products, 34 qty, 32 serials) ---
            ['brand' => 'Prolink', 'name' => 'PROLINK USB Multimedia Keyboard / USB Optical Mouse (GMK-1005M-BLK)', 'sku' => '18012', 'serials' => ['616001252900530']],
            ['brand' => 'Prolink', 'name' => 'PROLINK PMO630U Optical Mouse', 'sku' => '19068', 'serials' => ['612601261101494']],
            ['brand' => 'Prolink', 'name' => 'PROLINK GP-3001R-CCL Wireless Presenter 2.4GHz + BT5.2', 'sku' => '19080', 'serials' => ['617809254400504']],
            ['brand' => 'Prolink', 'name' => 'PROLINK GM-2003 Wireless Mouse', 'sku' => '19138', 'serials' => ['614401261304484']],
            ['brand' => 'E-mark', 'name' => 'EMARK EW2427SH LED Monitor', 'sku' => '21925', 'serials' => ['2026041697']],
            ['brand' => 'Prolink', 'name' => 'PROLINK DL-7306 4G LTE Router', 'sku' => '23135', 'serials' => ['203302242300310']],
            ['brand' => 'Prolink', 'name' => 'PROLINK DL-7202 Mobile WiFi Router', 'sku' => '23137', 'serials' => ['250501254401349']],
            ['brand' => 'Cudy', 'name' => 'CUDY AX3000 Wi-Fi 6 2.5G Access Point (AP3000)', 'sku' => '23270', 'serials' => ['AP3000260500748']],
            ['brand' => 'Cudy', 'name' => 'CUDY AX3000 Wi-Fi 6 Outdoor Access Point (AP3000OD)', 'sku' => '23272', 'serials' => ['AP3000OD260501870']],
            ['brand' => 'Cudy', 'name' => 'CUDY AX3000 Wi-Fi 6 Mesh Router (WR3000)', 'sku' => '23275', 'serials' => ['WR3000260409881']],
            ['brand' => 'Cudy', 'name' => 'CUDY 8 Port Gigabit Light Managed Switch (GS108-E)', 'sku' => '23291', 'serials' => ['GS108BE251001249']],
            ['brand' => 'Cudy', 'name' => 'CUDY 16 Port Gigabit Ethernet Switch (GS1016-Metal)', 'sku' => '23295', 'serials' => ['S0006923260900602']],
            ['brand' => 'Cudy', 'name' => 'CUDY 24 Port 10/100 PoE Switch + 2 Port Gigabit Uplink (GS1026PS2)', 'sku' => '23300', 'serials' => ['GS1026PS2251100271']],
            ['brand' => 'Cudy', 'name' => 'CUDY 16 Port Gigabit Metal Switch 19 Inch (GS1016 L)', 'sku' => '23310', 'serials' => ['GS1016L251000213']],
            ['brand' => 'Prolink', 'name' => 'PROLINK PTC36501-WHT 3-Port 65W GaN PD Travel Wall Charger', 'sku' => '23423', 'serials' => ['690302233600293']],
            ['brand' => 'Prolink', 'name' => 'PROLINK GT-46801-WHT 4-Port 68W GaN Wall Charger', 'sku' => '23427', 'serials' => ['621202233201245']],
            ['brand' => 'Prolink', 'name' => 'PROLINK GT-23507 2-Port 35W Wall Charger', 'sku' => '23439', 'serials' => ['617601254800149']],
            ['brand' => 'Prolink', 'name' => 'PROLINK GT-22003-UK 2-Port 20W GaN Wall Charger', 'sku' => '23440', 'serials' => ['621902250800760']],
            ['brand' => 'Prolink', 'name' => 'PROLINK GT-410002 4-Port 100W GaN Wall Charger', 'sku' => '23450', 'serials' => ['641302233700483']],
            ['brand' => 'Prolink', 'name' => 'PROLINK GT-413003 4-Port 130W GaN Wall Charger', 'sku' => '23451', 'serials' => ['616502251000961']],
            ['brand' => 'Prolink', 'name' => 'PROLINK DS-3107 5MP IP Camera', 'sku' => '23765', 'serials' => ['211009253001527']],
            ['brand' => 'Lumacast', 'name' => 'LUMACAST Smart Projector K8', 'sku' => '25170', 'serials' => ['075677']],
            ['brand' => 'Prolink', 'name' => 'PROLINK IPS1202 1200VA Inverter Power Supply w/ LED and LCD', 'sku' => '27082', 'serials' => ['551901253201050']],
            ['brand' => 'Prolink', 'name' => 'PROLINK PRO901ES-3U Online UPS', 'sku' => '27561', 'serials' => ['568101262100004']],
            ['brand' => 'E-mark', 'name' => 'EMARK HCD-211 CLI Phone', 'sku' => '40160', 'serials' => ['2610005436']],
            ['brand' => 'E-mark', 'name' => 'EMARK E121 Land Phone - White', 'sku' => '40170', 'serials' => ['2605000816']],
            ['brand' => 'E-mark', 'name' => 'EMARK W-159 Cordless Telephone', 'sku' => '40565', 'serials' => ['2601030002001']],
            ['brand' => 'E-mark', 'name' => 'EMARK AI Mouse EM01 (Grey)', 'sku' => '70066', 'serials' => ['EM20250110788']],
            ['brand' => null, 'name' => 'AI Translator Z6', 'sku' => '70075', 'serials' => ['075710']],
            ['brand' => null, 'name' => 'Silicone Case for F08 (FOC)', 'sku' => '70510', 'qty' => 2, 'serials' => []],
            ['brand' => 'E-mark', 'name' => 'EMARK E76 Sport Wireless Headset', 'sku' => '80050-S', 'serials' => ['20260500439']],
            ['brand' => 'E-mark', 'name' => 'EMARK MT-17 Portable Speaker with FM', 'sku' => '80110', 'serials' => ['MT172025100504']],
            ['brand' => 'E-mark', 'name' => 'EMARK MR-65 Portable Radio', 'sku' => '80120-S', 'serials' => ['MR652026040090']],

            // --- Sheet 2: Extra Sheets (4 products, 4 qty, 4 serials) ---
            ['brand' => 'E-mark', 'name' => 'EMARK Libra 15P Single Portable Monitor 15.6" FHD (PO SYS/INT/00002)', 'sku' => '21913', 'serials' => ['ACL520260600010']],
            ['brand' => 'Cudy', 'name' => 'CUDY 8 Port Gigabit PoE+ Switch with 2 Gigabit Uplink Ports (GS1010PE-120W)', 'sku' => '23293', 'serials' => ['GS1010PE260500820']],
            ['brand' => 'E-mark', 'name' => 'EMARK Item Finder F08 - Android Version', 'sku' => '70501', 'serials' => ['077281']],
            ['brand' => 'E-mark', 'name' => 'EMARK Item Finder F08 - Apple Version', 'sku' => '70502', 'serials' => ['076036']],
        ];
    }
};
