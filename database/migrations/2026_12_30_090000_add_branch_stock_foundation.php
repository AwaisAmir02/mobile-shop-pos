<?php

use App\Support\BatchExpiry;
use App\Support\BranchBackfill;
use App\Support\UncoveredStockConversion;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Round B, B0: the foundation for per-branch stock. Nothing sells differently
 * yet; selling stays one pool for the shop until B1.
 *
 * - Stock transfer tables (used from B2): a transfer, its lines, and the batch
 *   slices each line took from the sending branch and made at the receiving one.
 * - stock_ins.origin ('opening' for a branch's opening stock), parent_stock_in_id
 *   and stock_transfer_line_id (a batch split off by a transfer, from B2).
 * - stock_movements.branch_balance_after: the stock of that product at that
 *   branch right after the row, counted from the branch baseline written below.
 * - branch_id on the seven documents that move stock and had none.
 * - Stock no batch covers becomes an opening batch at Main
 *   (UncoveredStockConversion), and each branch's batch stock gets its baseline row.
 */
return new class extends Migration
{
    /** Documents that move stock and are recorded at a branch from now on. */
    public const DOCUMENTS = ['sales_orders', 'purchase_returns', 'production_runs', 'work_orders', 'quotations', 'catering_events', 'cake_orders'];

    public function up(): void
    {
        Schema::create('stock_transfers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('from_branch_id')->constrained('branches');
            $table->foreignId('to_branch_id')->constrained('branches');
            $table->string('status', 16)->default('draft');
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->date('sent_on')->nullable();
            $table->foreignId('sent_by')->nullable()->constrained('users')->nullOnDelete();
            $table->date('received_on')->nullable();
            $table->foreignId('received_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('cancel_reason')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'status']);
        });

        Schema::create('stock_transfer_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_transfer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('product_name');
            $table->string('unit', 10)->default('piece');
            $table->decimal('quantity', 12, 3);
            $table->decimal('quantity_received', 12, 3)->nullable();
            $table->string('note', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('stock_transfer_slices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_transfer_line_id')->constrained()->cascadeOnDelete();
            $table->foreignId('stock_in_id')->constrained('stock_ins');
            $table->decimal('quantity', 12, 3);
            $table->decimal('cost_price', 12, 2)->nullable();
            $table->foreignId('received_stock_in_id')->nullable()->constrained('stock_ins')->nullOnDelete();
            $table->decimal('quantity_received', 12, 3)->nullable();
        });

        Schema::table('stock_ins', function (Blueprint $table) {
            $table->string('origin', 16)->nullable()->after('adjustment_reason');
            $table->foreignId('parent_stock_in_id')->nullable()->after('origin')->constrained('stock_ins')->nullOnDelete();
            $table->foreignId('stock_transfer_line_id')->nullable()->after('parent_stock_in_id')->constrained()->nullOnDelete();
            $table->index(['product_id', 'branch_id', 'origin'], 'stock_ins_product_branch_origin');
        });

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->decimal('branch_balance_after', 12, 3)->nullable()->after('balance_after');
            $table->index(['product_id', 'branch_id', 'id'], 'stock_movements_product_branch');
        });

        foreach (self::DOCUMENTS as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->foreignId('branch_id')->nullable()->after('shop_id')->constrained()->nullOnDelete());
        }

        DB::statement(BranchBackfill::MAIN_BRANCHES_SQL);

        foreach (self::DOCUMENTS as $name) {
            DB::statement(BranchBackfill::tagSql($name));
        }

        DB::statement('SET @go_live = ?', [BatchExpiry::today()]);

        foreach (UncoveredStockConversion::STATEMENTS as $sql) {
            DB::statement($sql);
        }
    }

    public function down(): void
    {
        DB::table('stock_movements')->where('kind', 'branch_opening')->delete();
        DB::table('stock_ins')->where('origin', 'opening')->delete();

        foreach (array_reverse(self::DOCUMENTS) as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropConstrainedForeignId('branch_id'));
        }

        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex('stock_movements_product_branch');
            $table->dropColumn('branch_balance_after');
        });

        Schema::table('stock_ins', function (Blueprint $table) {
            $table->dropIndex('stock_ins_product_branch_origin');
            $table->dropConstrainedForeignId('stock_transfer_line_id');
            $table->dropConstrainedForeignId('parent_stock_in_id');
            $table->dropColumn('origin');
        });

        Schema::dropIfExists('stock_transfer_slices');
        Schema::dropIfExists('stock_transfer_lines');
        Schema::dropIfExists('stock_transfers');
    }
};
