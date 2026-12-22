<?php

use App\Support\CompanyPlanRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Maintenance on the work centre register: preventive schedules (every so
 * many days or units made), jobs for planned work and breakdowns with the
 * days a machine was down, and the spare parts each used. Parts leave stock
 * as a stock movement and post as a Repairs & Maintenance expense at cost,
 * with no cash paid. A plan row of its own, unticked on every Company plan.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('maintenance_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('work_centre_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            // Due when either comes first; at least one is set.
            $table->unsignedSmallInteger('every_days')->nullable();
            $table->decimal('every_units', 14, 3)->nullable();
            $table->date('last_done_on');
            // Told by email that it is due; cleared when it is done.
            $table->timestamp('reminded_at')->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
        });

        Schema::create('maintenance_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('work_centre_id')->constrained()->cascadeOnDelete();
            $table->foreignId('maintenance_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 20);
            $table->string('status', 20);
            $table->string('problem', 500)->nullable();
            $table->string('work_done', 1000)->nullable();
            $table->date('reported_on');
            // The whole days it could not run; an open job with no end is down until today.
            $table->date('down_from')->nullable();
            $table->date('down_to')->nullable();
            $table->date('done_on')->nullable();
            $table->decimal('parts_cost', 14, 2)->default(0);
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('done_by')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'number']);
        });

        Schema::create('maintenance_parts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('maintenance_job_id')->constrained()->cascadeOnDelete();
            // The branch whose stock it came from.
            $table->unsignedBigInteger('branch_id')->nullable();
            $table->unsignedBigInteger('product_id');
            $table->decimal('quantity', 14, 3);
            $table->decimal('cost', 14, 2)->default(0);
            $table->date('used_on');
            $table->unsignedBigInteger('expense_id')->nullable();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamps();
        });

        Schema::table('food_ingredient_uses', function (Blueprint $table) {
            $table->unsignedBigInteger('maintenance_part_id')->nullable()->after('work_order_id')->index();
        });

        Schema::table('expenses', function (Blueprint $table) {
            // Parts used on a machine: paid for when they were bought, so no cash moves now.
            $table->unsignedBigInteger('maintenance_job_id')->nullable()->index();
        });

        CompanyPlanRows::untick('tool:maintenance');
    }

    public function down(): void
    {
        Schema::table('expenses', fn (Blueprint $table) => $table->dropColumn('maintenance_job_id'));
        Schema::table('food_ingredient_uses', fn (Blueprint $table) => $table->dropColumn('maintenance_part_id'));
        Schema::dropIfExists('maintenance_parts');
        Schema::dropIfExists('maintenance_jobs');
        Schema::dropIfExists('maintenance_plans');
    }
};
