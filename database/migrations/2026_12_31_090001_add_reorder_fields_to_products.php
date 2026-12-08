<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Purchase suggestions (SharedTool::PurchaseSuggestions): a product's own
 * reorder level, in its unit (null: the low-stock threshold, 0: only when an
 * order needs it), and the vendor it is usually bought from (null: the
 * vendor of its last Stock In). Both optional; nothing else reads them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->decimal('reorder_level', 12, 3)->unsigned()->nullable()->after('stock_quantity');
            $table->foreignId('usual_vendor_id')->nullable()->after('reorder_level')->constrained('vendors')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('usual_vendor_id');
            $table->dropColumn('reorder_level');
        });
    }
};
