<?php

use App\Support\CompanyPlanRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Capacity scheduling: work centres (the machines and lines, one register
 * that maintenance shares), the staff who run each, the days a centre or the
 * whole factory is shut, and each product's routing: the steps it goes
 * through, with setup and minutes per unit. A plan row of its own, unticked
 * on every Company plan until an admin ticks it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_centres', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->decimal('hours_per_day', 5, 2)->default(8);
            // ISO weekdays it works: 1 Monday .. 7 Sunday.
            $table->json('working_days');
            // People needed to run it, and how many are normally on it when attendance doesn't say.
            $table->unsignedSmallInteger('crew')->default(1);
            $table->unsignedSmallInteger('headcount')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'code']);
        });

        Schema::create('work_centre_staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_centre_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->timestamps();
            $table->unique(['work_centre_id', 'employee_id']);
        });

        // A day a centre doesn't work; without a centre, the whole factory (a holiday).
        Schema::create('work_centre_closures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_centre_id')->nullable()->constrained()->cascadeOnDelete();
            $table->date('closed_on');
            $table->string('reason', 120)->nullable();
            $table->timestamps();
            $table->index(['shop_id', 'closed_on']);
        });

        Schema::create('routing_steps', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_centre_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('name', 100);
            $table->decimal('setup_minutes', 8, 2)->default(0);
            $table->decimal('minutes_per_unit', 10, 3)->default(0);
            $table->timestamps();
            $table->index(['product_id', 'position']);
        });

        CompanyPlanRows::untick('tool:capacity');
    }

    public function down(): void
    {
        Schema::dropIfExists('routing_steps');
        Schema::dropIfExists('work_centre_closures');
        Schema::dropIfExists('work_centre_staff');
        Schema::dropIfExists('work_centres');
    }
};
