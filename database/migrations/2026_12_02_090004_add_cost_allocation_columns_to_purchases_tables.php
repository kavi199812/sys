<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * @return void
     */
    public function up()
    {
        Schema::table('purchase_lines', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_lines', 'is_free')) {
                $table->boolean('is_free')->default(0)->after('sub_unit_id');
            }
            if (! Schema::hasColumn('purchase_lines', 'reference_unit_cost')) {
                $table->decimal('reference_unit_cost', 22, 4)->nullable()->after('is_free');
            }
            if (! Schema::hasColumn('purchase_lines', 'original_pp_without_discount')) {
                $table->decimal('original_pp_without_discount', 22, 4)->nullable()->after('reference_unit_cost');
            }
            if (! Schema::hasColumn('purchase_lines', 'original_purchase_price')) {
                $table->decimal('original_purchase_price', 22, 4)->nullable()->after('original_pp_without_discount');
            }
            if (! Schema::hasColumn('purchase_lines', 'original_purchase_price_inc_tax')) {
                $table->decimal('original_purchase_price_inc_tax', 22, 4)->nullable()->after('original_purchase_price');
            }
            if (! Schema::hasColumn('purchase_lines', 'allocated_unit_cost')) {
                $table->decimal('allocated_unit_cost', 22, 4)->nullable()->after('original_purchase_price_inc_tax');
            }
            if (! Schema::hasColumn('purchase_lines', 'allocated_line_total')) {
                $table->decimal('allocated_line_total', 22, 4)->nullable()->after('allocated_unit_cost');
            }
        });

        Schema::table('transactions', function (Blueprint $table) {
            if (! Schema::hasColumn('transactions', 'has_free_items')) {
                $table->boolean('has_free_items')->default(0)->after('final_total');
            }
            if (! Schema::hasColumn('transactions', 'cost_allocation_applied')) {
                $table->boolean('cost_allocation_applied')->default(0)->after('has_free_items');
            }
            if (! Schema::hasColumn('transactions', 'cost_allocation_meta')) {
                $table->json('cost_allocation_meta')->nullable()->after('cost_allocation_applied');
            }
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::table('purchase_lines', function (Blueprint $table) {
            $columns = [
                'is_free',
                'reference_unit_cost',
                'original_pp_without_discount',
                'original_purchase_price',
                'original_purchase_price_inc_tax',
                'allocated_unit_cost',
                'allocated_line_total',
            ];
            foreach ($columns as $col) {
                if (Schema::hasColumn('purchase_lines', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('transactions', function (Blueprint $table) {
            $columns = [
                'has_free_items',
                'cost_allocation_applied',
                'cost_allocation_meta',
            ];
            foreach ($columns as $col) {
                if (Schema::hasColumn('transactions', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
