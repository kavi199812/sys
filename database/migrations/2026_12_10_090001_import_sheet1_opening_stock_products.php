<?php

use App\Brands;
use App\Product;
use App\ProductSerialNumber;
use App\ProductVariation;
use App\PurchaseLine;
use App\SellingPriceGroup;
use App\Transaction;
use App\Variation;
use App\VariationGroupPrice;
use App\VariationLocationDetails;
use App\Warranty;
use Carbon\Carbon;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     * Imports Sheet1 opening stock products, 1 Year Warranty, Retail Selling Price Group, and serial numbers.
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
        $location = DB::table('business_locations')->where('business_id', $businessId)->orderBy('id')->first();
        if (empty($location)) {
            return;
        }
        $locationId = (int) $location->id;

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

        $items = $this->getSheet1Catalog();

        DB::disableQueryLog();
        DB::transaction(function () use (
            $businessId,
            $userId,
            $locationId,
            $unitId,
            $openingStockDate,
            $now,
            $items
        ) {
            // 1. Ensure 1 Year Warranty exists
            $warranty = Warranty::where('business_id', $businessId)
                ->where('duration', 1)
                ->where('duration_type', 'years')
                ->first();

            if (empty($warranty)) {
                $warranty = Warranty::create([
                    'name' => '1 Year Warranty',
                    'business_id' => $businessId,
                    'description' => '1 year warranty',
                    'duration' => 1,
                    'duration_type' => 'years',
                ]);
            }

            // 2. Ensure Retail Selling Price Group exists
            $retailGroup = SellingPriceGroup::where('business_id', $businessId)
                ->where('name', 'Retail')
                ->first();

            if (empty($retailGroup)) {
                $retailGroup = SellingPriceGroup::create([
                    'name' => 'Retail',
                    'description' => 'Retail Selling Price',
                    'business_id' => $businessId,
                    'is_active' => 1,
                ]);
            }

            $brandCache = [];
            $resolveBrandId = function (?string $brandName) use ($businessId, $userId, &$brandCache) {
                $clean = trim((string) $brandName);
                if ($clean === '') {
                    return null;
                }

                // Normalize "E mark" and "E-mark" to one brand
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

            // Track next numeric SKU for items with blank SKU
            $nextNumericSku = 439;
            $existingNumeric = DB::table('products')
                ->where('business_id', $businessId)
                ->pluck('sku')
                ->filter(function ($s) {
                    return preg_match('/^\d{1,6}$/', (string) $s) === 1;
                })
                ->map(function ($s) {
                    return (int) $s;
                })
                ->max();
            if ($existingNumeric && $existingNumeric >= $nextNumericSku) {
                $nextNumericSku = $existingNumeric + 1;
            }

            $resolveSku = function (?string $preferredSku, string $productName) use ($businessId, &$nextNumericSku) {
                $preferred = trim((string) $preferredSku);
                if ($preferred !== '') {
                    $conflict = Product::where('business_id', $businessId)
                        ->where('sku', $preferred)
                        ->first();

                    if (empty($conflict) || mb_strtolower(trim($conflict->name)) === mb_strtolower(trim($productName))) {
                        return $preferred;
                    }

                    // Keep existing unrelated product SKU intact and avoid duplicate SKU conflict
                    $suffixed = $preferred . '-GM';
                    $suffixConflict = Product::where('business_id', $businessId)->where('sku', $suffixed)->exists();
                    if (! $suffixConflict) {
                        return $suffixed;
                    }
                }

                do {
                    $candidate = str_pad((string) $nextNumericSku, 4, '0', STR_PAD_LEFT);
                    $nextNumericSku++;
                    $exists = Product::where('business_id', $businessId)->where('sku', $candidate)->exists();
                } while ($exists);

                return $candidate;
            };

            foreach ($items as $item) {
                $name = trim($item['name']);
                $brandId = $resolveBrandId($item['brand'] ?? null);
                $serials = array_values($item['serials'] ?? []);
                $enableSerial = count($serials) > 0 ? 1 : 0;
                $qty = $enableSerial ? count($serials) : (int) ($item['qty'] ?? 1);
                $cost = (float) $item['cost'];
                $sell = (float) $item['sell'];
                $retail = isset($item['retail']) && $item['retail'] !== null ? (float) $item['retail'] : null;

                // Match existing product by exact name (case-insensitive) if already migrated
                $product = Product::where('business_id', $businessId)
                    ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower($name)])
                    ->first();

                if (empty($product)) {
                    $sku = $resolveSku($item['sku'] ?? null, $name);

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
                        'warranty_id' => $warranty->id,
                        'created_by' => $userId,
                        'is_inactive' => 0,
                        'not_for_selling' => 0,
                    ]);
                } else {
                    $product->warranty_id = $warranty->id;
                    if ($enableSerial === 1) {
                        $product->enable_serial_number = 1;
                    }
                    $product->save();
                }

                // Ensure business location assignment
                DB::table('product_locations')->updateOrInsert([
                    'product_id' => $product->id,
                    'location_id' => $locationId,
                ]);

                // Ensure ProductVariation and Variation
                $productVariation = ProductVariation::where('product_id', $product->id)->first();
                if (empty($productVariation)) {
                    $productVariation = ProductVariation::create([
                        'name' => 'DUMMY',
                        'product_id' => $product->id,
                        'is_dummy' => 1,
                    ]);
                }

                $profitPercent = $cost > 0 ? round((($sell - $cost) / $cost) * 100, 2) : 0;

                $variation = Variation::where('product_id', $product->id)->first();
                if (empty($variation)) {
                    $variation = Variation::create([
                        'name' => 'DUMMY',
                        'product_id' => $product->id,
                        'sub_sku' => $product->sku,
                        'product_variation_id' => $productVariation->id,
                        'default_purchase_price' => $cost,
                        'dpp_inc_tax' => $cost,
                        'profit_percent' => $profitPercent,
                        'default_sell_price' => $sell,
                        'sell_price_inc_tax' => $sell,
                    ]);
                }

                // Attach Retail Selling Price Group if present
                if ($retail !== null) {
                    VariationGroupPrice::updateOrCreate(
                        [
                            'variation_id' => $variation->id,
                            'price_group_id' => $retailGroup->id,
                        ],
                        [
                            'price_inc_tax' => $retail,
                            'price_type' => 'fixed',
                        ]
                    );
                }

                // Create Opening Stock once (idempotent guard)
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
                        'additional_notes' => 'Initial opening stock import',
                        'total_before_tax' => $cost * $qty,
                        'location_id' => $locationId,
                        'final_total' => $cost * $qty,
                        'payment_status' => 'paid',
                        'created_by' => $userId,
                    ]);

                    $purchaseLine = new PurchaseLine([
                        'product_id' => $product->id,
                        'variation_id' => $variation->id,
                        'quantity' => $qty,
                        'pp_without_discount' => $cost,
                        'discount_percent' => 0,
                        'purchase_price' => $cost,
                        'purchase_price_inc_tax' => $cost,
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

                        foreach (array_chunk($serialRows, 100) as $chunk) {
                            DB::table('product_serial_numbers')->insert($chunk);
                        }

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

                        foreach (array_chunk($historyRows, 100) as $chunk) {
                            DB::table('serial_number_histories')->insert($chunk);
                        }
                    }
                }
            }
        });
    }

    /**
     * Reverse the migrations cleanly only for products that have no subsequent sales/purchases.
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

        foreach ($this->getSheet1Catalog() as $item) {
            $product = Product::where('business_id', $businessId)
                ->whereRaw('LOWER(TRIM(name)) = ?', [mb_strtolower(trim($item['name']))])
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
                    VariationGroupPrice::whereIn('variation_id', $variationIds)->delete();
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
     * Exact Sheet1 product catalog with serial numbers and pricing.
     *
     * @return array<int, array<string, mixed>>
     */
    private function getSheet1Catalog(): array
    {
        return [
            [
                'brand' => 'Prolink',
                'name' => 'GM - 1001 USB Opticle Mouse',
                'sku' => '9555522108839',
                'cost' => 1235,
                'sell' => 1350,
                'retail' => 1750,
                'serials' => [
                    '620901251102851',
                    '620901251102857',
                    '620901251102826',
                    '620901251102869',
                    '620901251102856',
                    '620901251102844',
                    '620901251102862',
                    '620901251102845',
                    '620901251102865',
                    '620901251102853',
                    '620901251102833',
                    '620901251102836',
                    '620901251102847',
                    '620901251102858',
                    '620901251102863',
                    '620901251102864',
                    '620901251103606',
                    '620901251102852',
                ],
            ],
            [
                'brand' => null,
                'name' => 'PMW6007 Wireless Mouse',
                'sku' => '9555522116766',
                'cost' => 1800,
                'sell' => 2100,
                'retail' => 2500,
                'serials' => [
                    '631601231300389',
                    '631601231300689',
                    '631601231300717',
                    '631601231300700',
                    '631601231300398',
                ],
            ],
            [
                'brand' => 'Prolink',
                'name' => 'DH-5106U AX 900 WIFi USB Adapter',
                'sku' => '9555522118067',
                'cost' => 0,
                'sell' => 0,
                'retail' => null,
                'serials' => [
                    '250401261400499',
                    '250401261400504',
                    '250401261400492',
                    '250401261400080',
                    '250401261400156',
                    '250401261400183',
                    '250401261400447',
                    '250401261400495',
                ],
            ],
            [
                'brand' => 'E-mark',
                'name' => 'E Mark Mini DC UPS POE-532P',
                'sku' => null,
                'cost' => 0,
                'sell' => 0,
                'retail' => null,
                'serials' => [
                    '26051600239',
                    '26051600237',
                ],
            ],
            [
                'brand' => 'E-mark',
                'name' => 'E Mark Protable FM radio',
                'sku' => null,
                'cost' => 0,
                'sell' => 0,
                'retail' => null,
                'serials' => [
                    'MR652026041783',
                    'MR652026041787',
                    'MR652026041780',
                    'MR652026041774',
                    'MR652026041750',
                ],
            ],
            [
                'brand' => 'Prolink',
                'name' => 'DL-7202 4G LTE Mobile Wifi',
                'sku' => '9555522117527',
                'cost' => 11500,
                'sell' => 14500,
                'retail' => null,
                'serials' => [
                    '250501254400425',
                ],
            ],
            [
                'brand' => 'Kingston',
                'name' => '8 GB PC-4 3200 Ram',
                'sku' => '740617242713',
                'cost' => 18500,
                'sell' => 19500,
                'retail' => null,
                'serials' => [
                    'VTNC24-A27687',
                    'VTNC24-A27694',
                    'VTNC24-A27695',
                    'VTNC24-A27678',
                    'VTNC24-A27629',
                ],
            ],
            [
                'brand' => 'Netac',
                'name' => 'Basic SO 8GB PC-4 3200',
                'sku' => '6926337231358',
                'cost' => 18500,
                'sell' => 19500,
                'retail' => null,
                'serials' => [
                    'Y86P001734T',
                    'Y86P001735T',
                    'Y86P001736T',
                    'Y86P001737T',
                    'Y86P001733T',
                ],
            ],
            [
                'brand' => 'OSCOO',
                'name' => '4GB DDR4 2666MHz',
                'sku' => '191582001209',
                'cost' => 9500,
                'sell' => 10500,
                'retail' => 12000,
                'serials' => [
                    'OD05202242000120',
                    'OD05202242000109',
                    'OD05202242000126',
                ],
            ],
            [
                'brand' => 'OSCOO',
                'name' => '8GB DDR4 3200MHz',
                'sku' => '191582001339',
                'cost' => 18500,
                'sell' => 19500,
                'retail' => 21500,
                'serials' => [
                    'ODN06203253500291',
                    'ODN06203253500038',
                    'ODN06203253500028',
                ],
            ],
            [
                'brand' => 'OSCOO',
                'name' => '8GB DDR3 1600MHz',
                'sku' => '191582001230',
                'cost' => 6250,
                'sell' => 7250,
                'retail' => 8500,
                'serials' => [
                    'ODN02303250300995',
                    'ODN02303250300996',
                    'ODN02303250301015',
                    'ODN02303253100021',
                ],
            ],
            [
                'brand' => null,
                'name' => 'Prolink 12v / 8.2AH',
                'sku' => 'FIDA-PBV4FB',
                'cost' => 3450,
                'sell' => 3850,
                'retail' => 4500,
                'serials' => [
                    '640701263402774', '640701263402770', '640701263402771', '640701263402772', '640701263402773',
                    '640701263402775', '640701263402776', '640701263402777', '640701263402778', '640701263402779',
                    '640701263000938', '640701263000940', '640701263000942', '640701263000944', '640701263000946',
                    '640701263000937', '640701263000939', '640701263000941', '640701263000943', '640701263000945',
                    '640701263000907', '640701263000908', '640701263000910', '640701263000905', '640701263000909',
                    '640701263000906', '640701263000912', '640701263000903', '640701263000911', '640701263000904',
                    '640701263402820', '640701263402829', '640701263402821', '640701263402828', '640701263402822',
                    '640701263402827', '640701263402823', '640701263402826', '640701263402824', '640701263402825',
                    '640701263402790', '640701263402791', '640701263402792', '640701263402793', '640701263402794',
                    '640701263402795', '640701263402796', '640701263402797', '640701263402798', '640701263402799',
                    '640701263402780', '640701263402781', '640701263402782', '640701263402783', '640701263402784',
                    '640701263402789', '640701263402788', '640701263402787', '640701263402786', '640701263402785',
                    '640701263000913', '640701263000922', '640701263000914', '640701263000921', '640701263000915',
                    '640701263000920', '640701263000919', '640701263000918', '640701263000917', '640701263000916',
                    '640701263402804', '640701263402803', '640701263402802', '640701263402801', '640701263402800',
                    '640701263402805', '640701263402806', '640701263402807', '640701263402808', '640701263402809',
                    '640701263000798', '640701263000926', '640701263000925', '640701263000924', '640701263000923',
                    '640701263000802', '640701263000801', '640701263000800', '640701263000799', '640701263000797',
                    '640701263000888', '640701263000885', '640701263000886', '640701263000883', '640701263000884',
                    '640701263000891', '640701263000892', '640701263000889', '640701263000890', '640701263000887',
                    '640701263402860', '640701263402861', '640701263402862', '640701263402863', '640701263402864',
                    '640701263402865', '640701263402866', '640701263402867', '640701263402868', '640701263402869',
                    '640701261500592', '640701261500593', '640701261500594', '640701263000626', '640701263000402',
                    '640701263000401', '640701261500589', '640701261500588', '640701261500587', '640701261500591',
                    '640701263000858', '640701263000855', '640701263000856', '640701263000853', '640701263000854',
                    '640701263000857', '640701263000860', '640701263000859', '640701263000862', '640701263000861',
                    '640701263000881', '640701263000882', '640701263000880', '640701263000879', '640701263000878',
                    '640701263000877', '640701263000876', '640701263000875', '640701263000874', '640701263000873',
                    '640701263000817', '640701263000820', '640701263000819', '640701263000822', '640701263000821',
                    '640701263000813', '640701263000814', '640701263000815', '640701263000816', '640701263000818',
                    '640701263000807', '640701263000806', '640701263000805', '640701263000804', '640701263000803',
                    '640701263000811', '640701263000812', '640701263000809', '640701263000810', '640701263000808',
                    '640701263000966', '640701263000964', '640701263000962', '640701263000960', '640701263000958',
                    '640701263000957', '640701263000959', '640701263000961', '640701263000963', '640701263000965',
                    '640701263000955', '640701263000953', '640701263000951', '640701263000949', '640701263000947',
                    '640701263000956', '640701263000954', '640701263000952', '640701263000950', '640701263000948',
                    '640701263000831', '640701263000832', '640701263000829', '640701263000830', '640701263000827',
                    '640701263000828', '640701263000825', '640701263000826', '640701263000823', '640701263000824',
                    '640701263000935', '640701263000933', '640701263000931', '640701263000929', '640701263000927',
                    '640701263000928', '640701263000930', '640701263000932', '640701263000934', '640701263000936',
                    '640701263000838', '640701263000840', '640701263000839', '640701263000842', '640701263000841',
                    '640701263000833', '640701263000834', '640701263000835', '640701263000836', '640701263000837',
                    '640701263000871', '640701263000872', '640701263000869', '640701263000870', '640701263000867',
                    '640701263000864', '640701263000863', '640701263000866', '640701263000865', '640701263000868',
                    '640701263000847', '640701263000850', '640701263000849', '640701263000852', '640701263000851',
                    '640701263000848', '640701263000845', '640701263000846', '640701263000843', '640701263000844',
                    '640701263000901', '640701263000902', '640701263000899', '640701263000900', '640701263000897',
                    '640701263000894', '640701263000893', '640701263000896', '640701263000895', '640701263000898',
                ],
            ],
            [
                'brand' => 'Prolink',
                'name' => 'GK-1006M Multimedia Keyboard',
                'sku' => '9555522118029',
                'cost' => 1746,
                'sell' => 2100,
                'retail' => 2500,
                'serials' => [
                    '614501252901229',
                    '614501252901221',
                    '614501252901222',
                    '614501252901223',
                    '614501252901224',
                    '614501252901228',
                    '614501252901227',
                    '614501252901226',
                    '614501252901225',
                    '614501252901739',
                    '614501252901738',
                    '614501252901740',
                    '614501252901737',
                    '614501252901736',
                    '614501252901735',
                    '614501252901734',
                    '614501252901733',
                    '614501252901732',
                    '614501252901731',
                    '614501252901727',
                    '614501252901726',
                    '614501252901728',
                    '614501252901729',
                    '614501252901730',
                    '614501252901725',
                    '614501252901723',
                    '614501252901722',
                    '614501252901724',
                    '614501252901721',
                ],
            ],
            [
                'brand' => 'SONICGEAR',
                'name' => 'SONICGEAR NEOX-7 Protable Bluetooth speaker',
                'sku' => '8886411910457',
                'cost' => 5500,
                'sell' => 5500,
                'retail' => 5500,
                'qty' => 1,
                'serials' => [],
            ],
            [
                'brand' => 'E-mark',
                'name' => 'MB588 Protable Speaker',
                'sku' => null,
                'cost' => 6000,
                'sell' => 6500,
                'retail' => 7500,
                'serials' => [
                    'MB5582025100301',
                    'MB5582025100031',
                    'MB5582025100304',
                    'MB5582025100475',
                    'MB5582025100248',
                    'MB5582025100142',
                    'MB5582025100250',
                    'MB5582025100143',
                ],
            ],
            [
                'brand' => 'Prolink',
                'name' => 'PRO701SFC Line Interactive UPS',
                'sku' => '9555522115851',
                'cost' => 8500,
                'sell' => 8850,
                'retail' => 9500,
                'serials' => [
                    '590301263303241',
                    '590301261702859',
                    '590301263303242',
                    '590301263303243',
                    '590301263303354',
                    '590301263303355',
                    '590301263303356',
                    '590301263303353',
                    '590301263303244',
                    '590301263303437',
                    '590301263303438',
                    '590301263303439',
                    '590301263303440',
                    '590301263303825',
                    '590301263303826',
                    '590301263303827',
                    '590301263303828',
                    '590301263303875',
                    '590301263303874',
                ],
            ],
            [
                'brand' => null,
                'name' => 'PRO1201SFCU Line Interactive UPS',
                'sku' => '9555522112454',
                'cost' => 17960,
                'sell' => 19800,
                'retail' => 22500,
                'serials' => [
                    '553801263401582',
                    '553801263401581',
                    '553801263401373',
                    '553801263401374',
                    '553801263401235',
                    '553801263401236',
                    '553801262101553',
                    '553801262101554',
                ],
            ],
        ];
    }
};
