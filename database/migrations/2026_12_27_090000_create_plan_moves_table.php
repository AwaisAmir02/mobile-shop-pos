<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per shop moved to another plan by HisabOKitab (pricing redesign S5,
 * PlanMoveService): who moved it, from and to which plan, and the price it
 * paid before and pays from its next renewal. Plan names are copied so the
 * record still reads right if a plan is renamed or deleted. New table only;
 * nothing existing changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('plan_moves', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('from_plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->string('from_plan_name');
            $table->foreignId('to_plan_id')->nullable()->constrained('plans')->nullOnDelete();
            $table->string('to_plan_name');
            $table->decimal('old_price', 12, 2)->nullable();
            $table->decimal('new_price', 12, 2)->nullable();
            $table->boolean('kept_price');
            $table->foreignId('moved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('plan_moves');
    }
};
