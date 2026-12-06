<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company group P1, stage C1: production for a factory.
 *
 * - products.conversion_cost: labour and overhead per unit made, set with
 *   the product's bill of materials; added to what the materials cost.
 * - production_runs.conversion_cost: that rate times the quantity started.
 * - production_runs.rejected_quantity: units started but rejected; they
 *   don't come into stock and the good units carry their cost.
 *
 * Existing rows read 0 for all three, which is what a bakery's run was.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('conversion_cost', 12, 2)->default(0);
        });

        Schema::table('production_runs', function (Blueprint $table) {
            $table->decimal('rejected_quantity', 12, 3)->default(0)->after('quantity');
            $table->decimal('conversion_cost', 12, 2)->default(0)->after('total_cost');
        });
    }

    public function down(): void
    {
        Schema::table('production_runs', fn (Blueprint $table) => $table->dropColumn(['rejected_quantity', 'conversion_cost']));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('conversion_cost'));
    }
};
