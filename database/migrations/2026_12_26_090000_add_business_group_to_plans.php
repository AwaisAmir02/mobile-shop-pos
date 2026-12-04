<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The business group a plan is sold to (BusinessGroup). Null is a universal
 * plan, which every plan was before this column: existing plans stay null,
 * so no shop's plan, features, limits or price change when this runs.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->string('business_group', 30)->nullable()->after('id');
            $table->index(['business_group', 'is_active', 'sort_order']);
        });
    }

    public function down(): void
    {
        Schema::table('plans', function (Blueprint $table) {
            $table->dropIndex(['business_group', 'is_active', 'sort_order']);
            $table->dropColumn('business_group');
        });
    }
};
