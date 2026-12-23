<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Restaurants: where each table sits on the floor plan (App\Actions\FloorPlan),
 * as a share of the plan's width and height, so the plan draws the same on a
 * phone and a laptop. Null until the owner places it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->decimal('floor_x', 5, 2)->nullable()->after('sort_order');
            $table->decimal('floor_y', 5, 2)->nullable()->after('floor_x');
        });
    }

    public function down(): void
    {
        Schema::table('dining_tables', function (Blueprint $table) {
            $table->dropColumn(['floor_x', 'floor_y']);
        });
    }
};
