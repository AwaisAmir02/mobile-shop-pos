<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Annual maintenance contracts for a repair or service workshop: one unit of a
 * customer's, a period, how many visits, and what is covered (labour, the
 * visit charge, parts). Sold on an ordinary bill; job cards raised under it
 * bill the covered parts at nothing.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('amc_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('unit_kind', 20);
            $table->string('unit_label', 150);
            $table->json('unit_details')->nullable();
            $table->date('starts_on');
            $table->date('ends_on');
            $table->unsignedSmallInteger('visits_included')->nullable();
            $table->json('covers');
            $table->decimal('price', 12, 2);
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 12);
            $table->string('notes', 1000)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'customer_id']);
            $table->index(['shop_id', 'ends_on']);
        });

        Schema::table('job_cards', function (Blueprint $table) {
            $table->foreignId('amc_contract_id')->nullable()->after('customer_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('job_cards', function (Blueprint $table) {
            $table->dropConstrainedForeignId('amc_contract_id');
        });
        Schema::dropIfExists('amc_contracts');
    }
};
