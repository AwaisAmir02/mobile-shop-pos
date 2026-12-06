<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company group P2: an importer's shipments (letter of credit, bill of lading,
 * arrival) and landed cost (duty, clearing, freight spread into the batches),
 * and foreign currency for both sides: a purchase order or an export bill in
 * USD, booked in rupees at the day's rate, with the rupee difference on each
 * payment kept as an exchange gain or loss.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('purchase_orders', function (Blueprint $table) {
            $table->char('currency', 3)->nullable()->after('note');
            $table->decimal('exchange_rate', 14, 4)->nullable()->after('currency');
        });

        Schema::create('import_shipments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('purchase_order_id')->constrained()->restrictOnDelete();
            $table->unsignedInteger('number');
            $table->string('reference', 60)->nullable();
            $table->string('lc_number', 60)->nullable();
            $table->string('lc_bank', 100)->nullable();
            $table->date('lc_date')->nullable();
            $table->string('bl_number', 60)->nullable();
            $table->string('vessel', 100)->nullable();
            $table->string('containers', 255)->nullable();
            $table->string('port', 100)->nullable();
            $table->date('shipped_on')->nullable();
            $table->date('expected_on')->nullable();
            $table->date('arrived_on')->nullable();
            $table->date('cleared_on')->nullable();
            // How landed charges are spread over its batches: by their value or by quantity.
            $table->string('allocation_basis', 10)->default('value');
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'purchase_order_id']);
        });

        Schema::table('grns', function (Blueprint $table) {
            $table->foreignId('import_shipment_id')->nullable()->after('purchase_order_id')->constrained()->nullOnDelete();
            $table->decimal('exchange_rate', 14, 4)->nullable()->after('note');
        });

        Schema::table('grn_lines', function (Blueprint $table) {
            $table->decimal('foreign_cost', 14, 4)->nullable()->after('cost_price');
        });

        Schema::table('stock_ins', function (Blueprint $table) {
            $table->char('currency', 3)->nullable();
            $table->decimal('exchange_rate', 14, 4)->nullable();
            $table->decimal('foreign_total', 14, 2)->nullable();
            // Landed charges spread into this batch (already in its cost_price; total_cost, what the vendor is owed, never moves).
            $table->decimal('landed_cost', 12, 2)->default(0);
        });

        Schema::create('landed_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('import_shipment_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('label', 100)->nullable();
            $table->decimal('amount', 12, 2);
            $table->date('paid_on');
            $table->string('payment_method', 30)->nullable();
            $table->foreignId('shop_account_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 20)->default('active');
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'paid_on']);
        });

        Schema::create('landed_charge_allocations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('landed_charge_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_in_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            // Of the share: what raised the stock still on hand, and what units already sold took (Adjustments).
            $table->decimal('inventory_amount', 12, 2);
            $table->decimal('sold_amount', 12, 2);
            $table->decimal('remaining_at', 12, 3);
            $table->decimal('cost_before', 12, 2);
            $table->decimal('cost_after', 12, 2);
            $table->timestamps();
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->char('currency', 3)->nullable();
            $table->decimal('exchange_rate', 14, 4)->nullable();
            $table->decimal('foreign_total', 14, 2)->nullable();
        });

        Schema::create('exchange_differences', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // One of the two: a client's payment on a foreign bill, or a payment to a foreign vendor.
            $table->foreignId('sale_payment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('stock_in_payment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->char('currency', 3);
            $table->decimal('foreign_amount', 14, 2);
            $table->decimal('booked_rate', 14, 4);
            $table->decimal('paid_rate', 14, 4);
            // Rupees that moved less the rupees the bill was booked at: positive = more rupees moved.
            $table->decimal('amount', 12, 2);
            $table->string('payment_method', 30)->nullable();
            $table->foreignId('shop_account_id')->nullable()->constrained()->nullOnDelete();
            $table->date('moved_on');
            $table->timestamps();

            $table->index(['shop_id', 'moved_on']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('exchange_differences');
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn(['currency', 'exchange_rate', 'foreign_total']));
        Schema::dropIfExists('landed_charge_allocations');
        Schema::dropIfExists('landed_charges');
        Schema::table('stock_ins', fn (Blueprint $table) => $table->dropColumn(['currency', 'exchange_rate', 'foreign_total', 'landed_cost']));
        Schema::table('grn_lines', fn (Blueprint $table) => $table->dropColumn('foreign_cost'));
        Schema::table('grns', function (Blueprint $table) {
            $table->dropConstrainedForeignId('import_shipment_id');
            $table->dropColumn('exchange_rate');
        });
        Schema::dropIfExists('import_shipments');
        Schema::table('purchase_orders', fn (Blueprint $table) => $table->dropColumn(['currency', 'exchange_rate']));
    }
};
