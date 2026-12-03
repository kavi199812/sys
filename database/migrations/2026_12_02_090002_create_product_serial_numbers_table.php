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
        Schema::create('product_serial_numbers', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id')->index();
            $table->unsignedInteger('location_id')->index();
            $table->unsignedInteger('product_id')->index();
            $table->unsignedInteger('variation_id')->index();
            $table->string('serial_number', 191);
            $table->string('status', 30)->default('in_stock')->index();
            $table->string('source_type', 30)->default('purchase');

            $table->unsignedInteger('purchase_transaction_id')->nullable()->index();
            $table->unsignedInteger('purchase_line_id')->nullable()->index();

            $table->unsignedInteger('sell_transaction_id')->nullable()->index();
            $table->unsignedInteger('sell_line_id')->nullable()->index();
            $table->timestamp('sold_at')->nullable();

            $table->unsignedInteger('return_transaction_id')->nullable()->index();
            $table->text('notes')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['business_id', 'product_id', 'serial_number'], 'psn_biz_prod_serial_unique');
            $table->index(['business_id', 'location_id', 'variation_id', 'status'], 'psn_stock_lookup_idx');
        });

        Schema::create('serial_number_histories', function (Blueprint $table) {
            $table->bigIncrements('id');
            $table->unsignedInteger('business_id')->index();
            $table->unsignedBigInteger('serial_number_id')->index();
            $table->string('action', 40)->index();
            $table->unsignedInteger('transaction_id')->nullable()->index();
            $table->unsignedInteger('from_location_id')->nullable();
            $table->unsignedInteger('to_location_id')->nullable();
            $table->string('from_status', 30)->nullable();
            $table->string('to_status', 30)->nullable();
            $table->text('notes')->nullable();
            $table->unsignedInteger('created_by')->nullable();
            $table->timestamps();

            $table->foreign('serial_number_id')
                ->references('id')
                ->on('product_serial_numbers')
                ->onDelete('cascade');
        });
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        Schema::dropIfExists('serial_number_histories');
        Schema::dropIfExists('product_serial_numbers');
    }
};
