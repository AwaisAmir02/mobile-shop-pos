<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Courier Network N2: a branch run by someone else. All COD goes to head
 * office; the franchise earns a share of the courier's charges, which head
 * office pays afterwards (owner, 2026-12-21).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('franchises', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->unique()->constrained()->restrictOnDelete();
            $table->string('owner_name', 120);
            $table->string('owner_phone', 50)->nullable();
            $table->string('owner_cnic', 20)->nullable();
            // Shares of what the courier charged, before sales tax: for booking a parcel, and for delivering one.
            $table->decimal('booking_percent', 5, 2)->default(0);
            $table->decimal('delivery_percent', 5, 2)->default(0);
            $table->decimal('delivery_fee', 10, 2)->default(0);
            $table->string('payout_details', 255)->nullable();
            $table->date('started_on');
            $table->date('ended_on')->nullable();
            $table->timestamps();
        });

        // The running account. Signed: what the franchise earned is plus, what it was paid is minus.
        Schema::create('franchise_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('franchise_id')->constrained()->restrictOnDelete();
            $table->foreignId('consignment_id')->nullable()->constrained()->cascadeOnDelete();
            $table->string('type', 20);
            $table->date('entry_date');
            // The charge a share was worked out on.
            $table->decimal('base_amount', 12, 2)->nullable();
            $table->decimal('amount', 12, 2);
            $table->string('note', 255)->nullable();
            $table->foreignId('expense_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['franchise_id', 'entry_date']);
        });

        // A payment to a franchise is an expense that only changes through its account.
        Schema::table('expenses', fn (Blueprint $table) => $table->foreignId('franchise_id')->nullable()->after('cod_deposit_id')->constrained()->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('expenses', fn (Blueprint $table) => $table->dropConstrainedForeignId('franchise_id'));
        Schema::dropIfExists('franchise_entries');
        Schema::dropIfExists('franchises');
    }
};
