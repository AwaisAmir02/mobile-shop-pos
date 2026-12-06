<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company group P2, manufacturers: work orders (planned -> issued ->
 * completed, materials held as work in progress in between, in-house or
 * sent out to a job worker) and the reasons a run's rejects were rejected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('work_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('product_id')->constrained()->restrictOnDelete();
            $table->decimal('quantity', 12, 3);
            // Units the materials issued so far were for (several issues add up).
            $table->decimal('issued_quantity', 12, 3)->default(0);
            // A job worker (a vendor) the materials go out to, for stitching, dyeing and the like; null = made in-house.
            $table->foreignId('job_worker_id')->nullable()->constrained('vendors')->restrictOnDelete();
            $table->string('status', 20)->default('planned');
            $table->date('due_on')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('issued_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'status']);
        });

        Schema::table('food_ingredient_uses', function (Blueprint $table) {
            $table->unsignedBigInteger('work_order_id')->nullable()->after('production_run_id')->index();
        });

        Schema::table('production_runs', function (Blueprint $table) {
            $table->unsignedBigInteger('work_order_id')->nullable()->after('product_id')->index();
            // A job worker's charge for the work (on the finished batch, owed to them like a purchase).
            $table->decimal('outside_charge', 12, 2)->default(0)->after('conversion_cost');
        });

        Schema::create('production_rejects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('production_run_id')->constrained()->cascadeOnDelete();
            $table->string('reason', 30);
            $table->decimal('quantity', 12, 3);
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'reason']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('production_rejects');
        Schema::table('production_runs', fn (Blueprint $table) => $table->dropColumn(['work_order_id', 'outside_charge']));
        Schema::table('food_ingredient_uses', fn (Blueprint $table) => $table->dropColumn('work_order_id'));
        Schema::dropIfExists('work_orders');
    }
};
