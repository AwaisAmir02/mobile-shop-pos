<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tiffin plans (home kitchens) and standing orders (bakeries): one recurring
 * delivery to a customer on set weekdays, its lines, the days skipped and
 * each billed period.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('meal_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('name', 120);
            $table->json('weekdays');
            $table->string('cycle', 12);
            $table->string('pricing', 16);
            $table->decimal('cycle_price', 12, 2)->nullable();
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            $table->string('status', 12)->default('active');
            $table->string('delivery_address', 255)->nullable();
            $table->string('delivery_time', 60)->nullable();
            $table->string('note', 255)->nullable();
            // Why the daily run couldn't bill it last time (short stock, say); cleared once it bills.
            $table->string('bill_error', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['shop_id', 'status']);
        });

        Schema::create('meal_plan_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('meal_plan_id')->constrained()->cascadeOnDelete();
            // ISO weekday 1 (Monday) to 7; null: every day it delivers.
            $table->unsignedTinyInteger('weekday')->nullable();
            $table->foreignId('product_id')->nullable()->constrained()->restrictOnDelete();
            $table->foreignId('menu_item_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('name', 160);
            $table->decimal('quantity', 12, 3);
            $table->decimal('unit_price', 12, 2);
            $table->timestamps();
        });

        Schema::create('meal_plan_skips', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('meal_plan_id')->constrained()->cascadeOnDelete();
            $table->date('skip_on');
            $table->string('reason', 120)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['meal_plan_id', 'skip_on']);
        });

        Schema::create('meal_plan_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('meal_plan_id')->constrained()->cascadeOnDelete();
            $table->string('period', 10);
            $table->date('period_start');
            $table->date('period_end');
            $table->unsignedSmallInteger('deliveries')->default(0);
            $table->unsignedSmallInteger('skipped')->default(0);
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['meal_plan_id', 'period']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('meal_plan_bills');
        Schema::dropIfExists('meal_plan_skips');
        Schema::dropIfExists('meal_plan_items');
        Schema::dropIfExists('meal_plans');
    }
};
