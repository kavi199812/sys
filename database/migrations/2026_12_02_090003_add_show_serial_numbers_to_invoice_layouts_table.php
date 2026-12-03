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
        Schema::table('invoice_layouts', function (Blueprint $table) {
            if (! Schema::hasColumn('invoice_layouts', 'show_serial_numbers')) {
                $table->boolean('show_serial_numbers')->default(1)->after('show_lot');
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
        Schema::table('invoice_layouts', function (Blueprint $table) {
            if (Schema::hasColumn('invoice_layouts', 'show_serial_numbers')) {
                $table->dropColumn('show_serial_numbers');
            }
        });
    }
};
