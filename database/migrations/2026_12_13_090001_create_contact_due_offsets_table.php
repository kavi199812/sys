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
        if (! Schema::hasTable('contact_due_offsets')) {
            Schema::create('contact_due_offsets', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->unsignedInteger('business_id')->index();
                $table->string('offset_ref_no', 191)->index();
                $table->unsignedInteger('contact_id')->index();
                $table->decimal('amount', 22, 4);
                $table->dateTime('offset_date');
                $table->text('note')->nullable();
                $table->unsignedInteger('created_by')->nullable();
                $table->timestamps();

                $table->foreign('contact_id')->references('id')->on('contacts')->onDelete('cascade');
            });
        }

        if (Schema::hasTable('transaction_payments') && ! Schema::hasColumn('transaction_payments', 'due_offset_id')) {
            Schema::table('transaction_payments', function (Blueprint $table) {
                $table->unsignedBigInteger('due_offset_id')->nullable()->after('parent_id')->index();
            });
        }
    }

    /**
     * Reverse the migrations.
     *
     * @return void
     */
    public function down()
    {
        if (Schema::hasTable('transaction_payments') && Schema::hasColumn('transaction_payments', 'due_offset_id')) {
            Schema::table('transaction_payments', function (Blueprint $table) {
                $table->dropColumn('due_offset_id');
            });
        }

        Schema::dropIfExists('contact_due_offsets');
    }
};
