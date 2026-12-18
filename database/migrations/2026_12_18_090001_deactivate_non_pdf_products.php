<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Keep only the 71 products from the 14/12/2026 Product List active (is_inactive = 0)
     * and mark all other products as inactive (is_inactive = 1).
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
        $keepSkus = $this->getKeepSkus();
        $now = now()->toDateTimeString();

        DB::transaction(function () use ($businessId, $keepSkus, $now) {
            DB::table('products')
                ->where('business_id', $businessId)
                ->whereIn('sku', $keepSkus)
                ->update([
                    'is_inactive' => 0,
                    'updated_at' => $now,
                ]);

            DB::table('products')
                ->where('business_id', $businessId)
                ->whereNotIn('sku', $keepSkus)
                ->update([
                    'is_inactive' => 1,
                    'updated_at' => $now,
                ]);
        });
    }

    /**
     * Reverse the migrations by reactivating products outside the 71-SKU list.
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
        $keepSkus = $this->getKeepSkus();
        $now = now()->toDateTimeString();

        DB::table('products')
            ->where('business_id', $businessId)
            ->whereNotIn('sku', $keepSkus)
            ->update([
                'is_inactive' => 0,
                'updated_at' => $now,
            ]);
    }

    /**
     * Exact 71 SKUs from Product List (14/12/2026).
     *
     * @return array<int, string>
     */
    private function getKeepSkus(): array
    {
        return [
            '0387',
            '0388',
            '0396',
            '0397',
            '0398',
            '0399',
            '0403',
            '0406',
            '0414',
            '0420',
            '0421',
            '0422',
            '0423',
            '0428',
            '9555522108839-GM',
            '9555522116766',
            '9555522118067',
            '1132',
            '1133',
            '9555522117527',
            '740617242713',
            '191582001209',
            '191582001339',
            '191582001230',
            'FIDA-PBV4FB',
            '9555522118029',
            '8886411910457',
            '1134',
            '9555522115851',
            '9555522112454',
            '80t',
            '5200S126210056',
            'paper roll',
            '58*40 Eco/dt 800pcs Sticker roll',
            '18012',
            '19068',
            '19080',
            '19138',
            '21925',
            '23135',
            '23137',
            '23270',
            '23272',
            '23275',
            '23291',
            '23295',
            '23300',
            '23310',
            '23423',
            '23427',
            '23439',
            '23440',
            '23450',
            '23451',
            '23765',
            '25170',
            '27082',
            '27561',
            '40160',
            '40170',
            '40565',
            '70066',
            '70075',
            '70510',
            '80050-S',
            '80110',
            '80120-S',
            '21913',
            '23293',
            '70501',
            '70502',
        ];
    }
};
