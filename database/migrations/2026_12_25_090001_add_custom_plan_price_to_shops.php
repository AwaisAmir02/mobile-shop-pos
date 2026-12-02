<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A price agreed with one shop for its plan. Null (the default) means the
 * shop pays the plan's listed price like everyone else on it; a number
 * replaces that price on this shop's plan invoices only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->decimal('custom_plan_price', 12, 2)->nullable()->after('limit_overrides');
        });
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn('custom_plan_price');
        });
    }
};
