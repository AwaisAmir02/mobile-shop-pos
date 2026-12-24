<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * By-products of a production run: each comes into stock as a batch of its
 * own on the run (is_byproduct), at the value given, and that value comes
 * off the main product's cost (byproduct_value on the run).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_ins', function (Blueprint $table) {
            $table->boolean('is_byproduct')->default(false)->after('production_run_id');
        });

        Schema::table('production_runs', function (Blueprint $table) {
            $table->decimal('byproduct_value', 14, 2)->default(0)->after('outside_charge');
        });
    }

    public function down(): void
    {
        Schema::table('production_runs', fn (Blueprint $table) => $table->dropColumn('byproduct_value'));
        Schema::table('stock_ins', fn (Blueprint $table) => $table->dropColumn('is_byproduct'));
    }
};
