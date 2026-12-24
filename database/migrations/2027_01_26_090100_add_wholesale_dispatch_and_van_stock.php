<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Wholesale dispatch:
 *  - a sale's goods-transport receipt (bilty): the transporter, the bilty
 *    number and date, the vehicle and how many packages went;
 *  - where an order booker was, and when, as they booked an order at a shop
 *    (from the phone's browser, only if they allowed it);
 *  - what each van was loaded with and brought back, per product, so a load
 *    sheet's stock reconciles: loaded, less delivered, against returned.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sale_dispatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('transporter', 80);
            $table->string('bilty_no', 40)->nullable();
            $table->date('bilty_date')->nullable();
            $table->string('vehicle_no', 20)->nullable();
            $table->unsignedSmallInteger('packages')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'bilty_no']);
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->decimal('booked_lat', 10, 7)->nullable();
            $table->decimal('booked_lng', 10, 7)->nullable();
            $table->unsignedInteger('booked_accuracy_m')->nullable();
            $table->timestamp('booked_located_at')->nullable();
        });

        Schema::create('load_sheet_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('load_sheet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('product_name', 255);
            $table->decimal('loaded', 12, 3)->unsigned()->default(0);
            // Counted back in at settlement; null until then.
            $table->decimal('returned', 12, 3)->unsigned()->nullable();
            $table->timestamps();

            $table->unique(['load_sheet_id', 'product_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('load_sheet_items');
        Schema::table('sales_orders', fn (Blueprint $table) => $table->dropColumn(['booked_lat', 'booked_lng', 'booked_accuracy_m', 'booked_located_at']));
        Schema::dropIfExists('sale_dispatches');
    }
};
