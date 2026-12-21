<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Courier Network N4: found by loading 300,000 parcels. Each one lets a
 * screen that is opened all day (COD Cash, Hubs, the reports) read the few
 * parcels it is about instead of every parcel ever carried.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('consignments', function (Blueprint $table) {
            $table->index(['shop_id', 'status', 'cod_deposit_id', 'cod_amount'], 'consignments_not_handed_in_index');
            $table->index(['shop_id', 'status', 'shipper_payout_id', 'cod_amount'], 'consignments_not_paid_out_index');
            $table->index(['shop_id', 'status', 'delivered_at'], 'consignments_delivered_index');
            $table->index(['shop_id', 'status', 'returned_at'], 'consignments_returned_index');
            $table->index(['shop_id', 'missing_since'], 'consignments_missing_index');
            $table->index(['shop_id', 'created_at', 'branch_id', 'status'], 'consignments_booked_index');
            $table->index(['shop_id', 'sale_id', 'charged_on'], 'consignments_not_billed_index');
        });

        // The longer ones above start with the same columns.
        Schema::table('consignments', function (Blueprint $table) {
            $table->dropIndex(['shop_id', 'status']);
            $table->dropIndex(['shop_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::table('consignments', function (Blueprint $table) {
            $table->index(['shop_id', 'status']);
            $table->index(['shop_id', 'created_at']);
        });

        Schema::table('consignments', function (Blueprint $table) {
            foreach (['not_handed_in', 'not_paid_out', 'delivered', 'returned', 'missing', 'booked', 'not_billed'] as $name) {
                $table->dropIndex('consignments_'.$name.'_index');
            }
        });
    }
};
