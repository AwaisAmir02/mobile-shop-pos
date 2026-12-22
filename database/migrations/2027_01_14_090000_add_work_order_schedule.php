<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a work order is planned to start and finish,
 * how urgent it is, and the customer's order it is made for.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->date('planned_start')->nullable();
            $table->date('planned_finish')->nullable();
            // low | normal | high | urgent (WorkOrderPriority)
            $table->string('priority', 10)->default('normal');
            $table->foreignId('sales_order_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('work_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('sales_order_id');
            $table->dropColumn(['planned_start', 'planned_finish', 'priority']);
        });
    }
};
