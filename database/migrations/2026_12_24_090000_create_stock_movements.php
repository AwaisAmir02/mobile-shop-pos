<?php

use App\Support\BatchExpiry;
use App\Support\StockMovementBackfill;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Stock movements (Reports Round A): every change to a product's stock, one
 * row per batch slice, append-only (App\Actions\StockMovements). Opening rows
 * for the stock on hand today are written here (StockMovementBackfill, the
 * same SQL as pasted in production), dated today: stock before today can't be
 * answered.
 *
 * Also: stock_ins.adjustment_reason marks a batch made by Adjust stock (found
 * stock), which is no purchase; shops.stock_tracked_from is the day a shop's
 * stock history starts.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stock_movements', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // Where it moved. Stock is one pool per shop for now (Round B makes it per branch).
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Kept when a product is deleted: the log never loses a row.
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            // The batch this slice came from or went to; none for stock no batch covers.
            $table->foreignId('stock_in_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('quantity', 12, 3);
            $table->decimal('balance_after', 12, 3);
            $table->decimal('cost_price', 12, 2)->nullable();
            $table->string('kind', 30);
            $table->string('source_type');
            $table->unsignedBigInteger('source_id');
            $table->unsignedBigInteger('source_line_id')->nullable();
            $table->string('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // The document's business date; created_at is when it was entered.
            $table->date('moved_on');
            $table->timestamp('created_at')->nullable();

            $table->index(['shop_id', 'product_id', 'moved_on', 'id'], 'stock_movements_product_date');
            $table->index(['source_type', 'source_id'], 'stock_movements_source');
        });

        Schema::table('stock_ins', function (Blueprint $table) {
            $table->string('adjustment_reason', 30)->nullable()->after('production_run_id');
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->date('stock_tracked_from')->nullable();
        });

        DB::statement('SET @go_live = ?', [BatchExpiry::today()]);
        DB::statement(StockMovementBackfill::OPENING_SQL);
        DB::statement(StockMovementBackfill::TRACKED_FROM_SQL);
    }

    public function down(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->dropColumn('stock_tracked_from');
        });

        Schema::table('stock_ins', function (Blueprint $table) {
            $table->dropColumn('adjustment_reason');
        });

        Schema::dropIfExists('stock_movements');
    }
};
