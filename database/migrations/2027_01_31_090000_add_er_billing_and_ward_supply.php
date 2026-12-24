<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An emergency arrival's consultation record (a visit, billed the way OPD
 * visits are) and the hospital's own emergency fee; and the dispensary's
 * supply of a ward's medicine orders, each supply one line of stock on the
 * admission's running bill.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('emergency_arrivals', function (Blueprint $table) {
            $table->foreignId('visit_id')->nullable()->after('employee_id')->constrained()->nullOnDelete();
        });

        Schema::table('shops', function (Blueprint $table) {
            // Charged for being seen in the ER; empty means the ER doctor's consultation fee.
            $table->decimal('er_fee', 10, 2)->nullable();
        });

        Schema::create('medication_supplies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('medication_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            // Set when the bill it went on is cancelled: the stock came back with it.
            $table->dateTime('cancelled_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['medication_order_id', 'cancelled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('medication_supplies');
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn('er_fee'));
        Schema::table('emergency_arrivals', function (Blueprint $table) {
            $table->dropConstrainedForeignId('visit_id');
        });
    }
};
