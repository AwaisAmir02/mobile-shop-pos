<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retail counter extras:
 *  - the PTA status a phone was sold with, frozen on the sale line next to its IMEI;
 *  - clothing alterations: a chargeable job with a pickup date, billed when collected;
 *  - layaway: items held for a customer against deposits, billed when picked up
 *    (the deposits are customer_deposits rows tied to it);
 *  - weighing-scale barcodes: the prefix the shop's scale prints and what the
 *    code carries (weight or price). No prefix means off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('sale_items', function (Blueprint $table) {
            $table->string('pta_status', 8)->nullable()->after('serial_number');
        });

        Schema::create('alterations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('description', 255);
            $table->decimal('charge', 12, 2)->default(0);
            $table->date('received_on');
            $table->date('pickup_on')->nullable();
            $table->string('status', 12)->default('received');
            $table->timestamp('ready_at')->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });

        Schema::create('layaways', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('status', 12)->default('open');
            $table->date('hold_until')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('collected_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });

        Schema::create('layaway_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('layaway_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->string('product_name', 255);
            $table->decimal('quantity', 12, 3)->unsigned();
            $table->decimal('unit_price', 12, 2);
            $table->timestamps();
        });

        Schema::table('customer_deposits', function (Blueprint $table) {
            $table->foreignId('layaway_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->unsignedTinyInteger('scale_barcode_prefix')->nullable();
            $table->string('scale_barcode_kind', 8)->default('weight');
        });
    }

    public function down(): void
    {
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['scale_barcode_prefix', 'scale_barcode_kind']));
        Schema::table('customer_deposits', fn (Blueprint $table) => $table->dropConstrainedForeignId('layaway_id'));
        Schema::dropIfExists('layaway_lines');
        Schema::dropIfExists('layaways');
        Schema::dropIfExists('alterations');
        Schema::table('sale_items', fn (Blueprint $table) => $table->dropColumn('pta_status'));
    }
};
