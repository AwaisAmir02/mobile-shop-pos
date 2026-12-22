<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Retail: cashier shifts (a float when opened, a count when closed, and the
 * difference booked into Cash & Balances) and loyalty points (earned on a
 * sale, spent on a later one, kept in lots like store credit so the soonest
 * to expire go first). Wholesale: proof of delivery on a sales order (who
 * took it, a photo, a signature), files on the private disk.
 *
 * Both Retail tools are plan rows that plans don't mention yet, so every
 * Retail plan includes them until an admin unticks one. Loyalty stays off
 * until the owner sets its rates; requiring a shift is off until switched on.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cash_shifts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // The cash it is counted against: "cash:{branch}" or "account:{id}" (a branch cash drawer), as MoneyFlow names them.
            $table->string('bucket', 40);
            $table->decimal('opening_float', 12, 2)->default(0);
            $table->timestamp('opened_at');
            $table->string('status', 20)->default('open');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->decimal('expected', 12, 2)->nullable();
            $table->decimal('counted', 12, 2)->nullable();
            $table->decimal('difference', 12, 2)->nullable();
            // The correction that makes Cash & Balances match the count.
            $table->foreignId('money_entry_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'user_id', 'status']);
            $table->index(['shop_id', 'opened_at']);
        });

        Schema::create('loyalty_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('type', 20);
            // Signed: earned in, everything else out. What the customer holds is the sum.
            $table->integer('points');
            // An earn keeps what is left of it, like a stock batch.
            $table->unsignedInteger('remaining')->default(0);
            $table->date('expires_on')->nullable();
            $table->date('entry_date');
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sale_payment_id')->nullable()->constrained()->nullOnDelete();
            // How far this moves what its sale counts as having given: an earn's points, or what a take-back asked for
            // (it only takes what is left, so points can be less).
            $table->integer('sale_points')->default(0);
            // Rupees spent per point when the sale first earned; later changes to its points use the same rate.
            $table->decimal('rate', 10, 2)->nullable();
            $table->string('note', 255)->nullable();
            $table->string('status', 20)->default('active');
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();
            $table->index(['customer_id', 'status', 'type']);
            $table->index(['shop_id', 'entry_date']);
        });

        Schema::create('loyalty_draws', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('entry_id')->constrained('loyalty_entries')->cascadeOnDelete();
            $table->foreignId('earn_id')->constrained('loyalty_entries')->cascadeOnDelete();
            $table->unsignedInteger('points');
            $table->timestamps();
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->boolean('cash_shifts_required')->default(false);
            $table->boolean('loyalty_enabled')->default(false);
            $table->decimal('loyalty_rupees_per_point', 10, 2)->nullable();
            $table->decimal('loyalty_point_value', 10, 2)->nullable();
            $table->unsignedInteger('loyalty_min_redeem')->default(0);
            $table->unsignedSmallInteger('loyalty_expiry_days')->nullable();
        });

        Schema::table('sales_orders', function (Blueprint $table) {
            $table->string('received_by', 120)->nullable();
            $table->string('proof_photo_path')->nullable();
            $table->string('proof_signature_path')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('sales_orders', function (Blueprint $table) {
            $table->dropColumn(['received_by', 'proof_photo_path', 'proof_signature_path']);
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn([
                'cash_shifts_required',
                'loyalty_enabled',
                'loyalty_rupees_per_point',
                'loyalty_point_value',
                'loyalty_min_redeem',
                'loyalty_expiry_days',
            ]);
        });

        Schema::dropIfExists('loyalty_draws');
        Schema::dropIfExists('loyalty_entries');
        Schema::dropIfExists('cash_shifts');
    }
};
