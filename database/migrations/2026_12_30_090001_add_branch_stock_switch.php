<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Round B, B1: the per-shop switch for per-branch stock (decision Q8: off by
 * default). Off, every branch sells from the shop's one pool exactly as before;
 * on, each branch sells only its own batches (App\Support\BranchStock). B4 adds
 * the admin switch and the cutover for shops that already have several branches.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', fn (Blueprint $table) => $table->boolean('branch_stock_enabled')->default(false)->after('ledger_enabled'));
    }

    public function down(): void
    {
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn('branch_stock_enabled'));
    }
};
