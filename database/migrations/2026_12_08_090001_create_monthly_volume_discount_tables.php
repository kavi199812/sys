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
        Schema::create('item_discount_tiers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id')->index();
            $table->unsignedInteger('product_id')->index();
            $table->decimal('min_qty', 22, 4);
            $table->decimal('max_qty', 22, 4)->nullable();
            $table->decimal('discount_percentage', 8, 4);
            $table->date('effective_from');
            $table->date('effective_to')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['business_id', 'product_id', 'effective_from', 'effective_to'], 'idt_biz_prod_dates_idx');
            $table->foreign('product_id')->references('id')->on('products')->onDelete('cascade');
        });

        Schema::create('monthly_discount_settlements', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id')->index();
            $table->char('settlement_month', 7);
            $table->string('status', 20)->default('OPEN')->index();
            $table->timestamp('settled_at')->nullable();
            $table->unsignedInteger('settled_by')->nullable();
            $table->json('summary_meta')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'settlement_month'], 'mds_biz_month_unique');
        });

        Schema::table('purchase_lines', function (Blueprint $table) {
            if (! Schema::hasColumn('purchase_lines', 'base_unit_price')) {
                $table->decimal('base_unit_price', 22, 4)->nullable()->after('allocated_line_total');
            }
            if (! Schema::hasColumn('purchase_lines', 'applied_discount_percentage')) {
                $table->decimal('applied_discount_percentage', 8, 4)->nullable()->after('base_unit_price');
            }
            if (! Schema::hasColumn('purchase_lines', 'discount_amount_per_unit')) {
                $table->decimal('discount_amount_per_unit', 22, 4)->nullable()->after('applied_discount_percentage');
            }
            if (! Schema::hasColumn('purchase_lines', 'discount_amount_line')) {
                $table->decimal('discount_amount_line', 22, 4)->nullable()->after('discount_amount_per_unit');
            }
            if (! Schema::hasColumn('purchase_lines', 'final_unit_cost')) {
                $table->decimal('final_unit_cost', 22, 4)->nullable()->after('discount_amount_line');
            }
            if (! Schema::hasColumn('purchase_lines', 'final_line_total')) {
                $table->decimal('final_line_total', 22, 4)->nullable()->after('final_unit_cost');
            }
            if (! Schema::hasColumn('purchase_lines', 'settlement_status')) {
                $table->string('settlement_status', 20)->nullable()->index()->after('final_line_total');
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
                'base_unit_price',
                'applied_discount_percentage',
                'discount_amount_per_unit',
                'discount_amount_line',
                'final_unit_cost',
                'final_line_total',
                'settlement_status',
            ];
            foreach ($columns as $col) {
                if (Schema::hasColumn('purchase_lines', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::dropIfExists('monthly_discount_settlements');
        Schema::dropIfExists('item_discount_tiers');
    }
};
