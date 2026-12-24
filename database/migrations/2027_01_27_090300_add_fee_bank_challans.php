<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A school's bank account for fee deposits, and the challan reference number
 * printed on each fee voucher (for a bank deposit slip, or a 1Bill payment
 * when the school's bank has given it a 1Bill prefix).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->string('fee_bank_name', 80)->nullable();
            $table->string('fee_bank_account_title', 100)->nullable();
            $table->string('fee_bank_account_no', 40)->nullable();
            $table->string('fee_challan_prefix', 10)->nullable();
        });

        Schema::table('fee_vouchers', function (Blueprint $table) {
            $table->string('challan_no', 24)->nullable()->after('sale_id');
            $table->unique(['shop_id', 'challan_no']);
        });
    }

    public function down(): void
    {
        Schema::table('fee_vouchers', function (Blueprint $table) {
            $table->dropUnique(['shop_id', 'challan_no']);
            $table->dropColumn('challan_no');
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn(['fee_bank_name', 'fee_bank_account_title', 'fee_bank_account_no', 'fee_challan_prefix']);
        });
    }
};
