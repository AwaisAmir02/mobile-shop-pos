<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase Report: the stock-in lines saved together on one Stock In or one
 * goods receipt share a receipt, numbered by its first line's id. Lines from
 * before this are left null, and the report counts each as a receipt of its
 * own (StockIn::receiptKey), because which of them came together was never
 * recorded.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stock_ins', function (Blueprint $table) {
            $table->unsignedBigInteger('receipt_id')->nullable()->after('vendor_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('stock_ins', function (Blueprint $table) {
            $table->dropIndex(['receipt_id']);
            $table->dropColumn('receipt_id');
        });
    }
};
