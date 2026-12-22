<?php

use App\Support\CompanyPlanRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Warehouse management: bins inside a branch and how much of each product
 * sits in each, stock counts, and the level a product is topped up to (per
 * branch too where stock is kept per branch). A plan row of its own,
 * unticked on every Company plan until an admin ticks it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_locations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 80)->nullable();
            $table->timestamp('archived_at')->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'code']);
        });

        // Only what has been put in a bin; the rest of a branch's stock is "No bin".
        Schema::create('bin_stocks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_location_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->timestamps();
            $table->unique(['stock_location_id', 'product_id']);
            $table->index(['product_id', 'stock_location_id']);
        });

        Schema::create('stock_counts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('status', 20)->default('open');
            // Counters don't see what the records say.
            $table->boolean('blind')->default(false);
            $table->string('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('posted_at')->nullable();
            $table->foreignId('posted_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'number']);
        });

        // One line a product, and one a product in each of its bins.
        Schema::create('stock_count_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_count_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_location_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('expected', 12, 3);
            $table->decimal('counted', 12, 3)->nullable();
            $table->timestamps();
            $table->unique(['stock_count_id', 'product_id', 'stock_location_id'], 'stock_count_lines_unique');
        });

        Schema::table('products', function (Blueprint $table) {
            $table->decimal('reorder_up_to', 12, 3)->nullable()->after('reorder_level');
        });

        Schema::create('branch_reorder_levels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->decimal('level', 12, 3);
            $table->decimal('up_to', 12, 3)->nullable();
            $table->timestamps();
            $table->unique(['branch_id', 'product_id']);
        });

        CompanyPlanRows::untick('tool:warehouse');
    }

    public function down(): void
    {
        Schema::dropIfExists('branch_reorder_levels');
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('reorder_up_to'));
        Schema::dropIfExists('stock_count_lines');
        Schema::dropIfExists('stock_counts');
        Schema::dropIfExists('bin_stocks');
        Schema::dropIfExists('stock_locations');
    }
};
