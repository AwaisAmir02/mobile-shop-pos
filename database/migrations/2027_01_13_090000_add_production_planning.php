<?php

use App\Support\CompanyPlanRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A work order keeps the bill of materials it was
 * planned with, and the order its part is made for. Orders already there
 * have none kept and go on using the product's own. Planning parts is a plan
 * row of its own, unticked on every Company plan until an admin ticks it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            // What one unit takes: {product id: quantity}.
            $table->json('recipe')->nullable();
            $table->foreignId('parent_id')->nullable()->constrained('work_orders')->nullOnDelete();
        });

        CompanyPlanRows::untick('tool:production_planning');
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parent_id');
            $table->dropColumn('recipe');
        });
    }
};
