<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The data a tax authority's invoice reporting will need, recorded now and
 * reported nowhere (no FBR, PRA, SRB or KPRA connection exists):
 *
 * - shops.province and customers.province: the seller's and buyer's province.
 * - products.hs_code: the PCT / HS heading of a product.
 * - sales.tax_invoice_no: the shop's own unbroken sequence of sales tax
 *   invoices (1, 2, 3...), apart from the INV- number every bill has.
 *   Existing taxed bills are numbered in the order they were made.
 * - sales.fiscal_invoice_no / fiscal_authority: the number an authority's
 *   system returns for a reported invoice. Left empty until a connection
 *   exists; the QR code prints only when it is filled.
 * - sale_items.taxable_value / tax_amount: each line's share of the bill's
 *   tax (value excluding tax, and the tax), allocated from the bill's own.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', fn (Blueprint $table) => $table->string('province', 20)->nullable());
        Schema::table('customers', fn (Blueprint $table) => $table->string('province', 20)->nullable());
        Schema::table('products', fn (Blueprint $table) => $table->string('hs_code', 12)->nullable());

        Schema::table('sales', function (Blueprint $table) {
            $table->unsignedInteger('tax_invoice_no')->nullable();
            $table->string('fiscal_invoice_no', 60)->nullable();
            $table->string('fiscal_authority', 10)->nullable();
            $table->unique(['shop_id', 'tax_invoice_no']);
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->decimal('taxable_value', 12, 2)->nullable();
            $table->decimal('tax_amount', 12, 2)->nullable();
        });

        DB::table('sales')->where('tax_amount', '>', 0)->distinct()->pluck('shop_id')->each(function ($shopId) {
            $next = 1;
            DB::table('sales')->where('shop_id', $shopId)->where('tax_amount', '>', 0)->orderBy('id')->select('id')
                ->chunkById(500, function ($rows) use (&$next) {
                    foreach ($rows as $row) {
                        DB::table('sales')->where('id', $row->id)->update(['tax_invoice_no' => $next++]);
                    }
                });
        });
    }

    public function down(): void
    {
        Schema::table('sale_items', fn (Blueprint $table) => $table->dropColumn(['taxable_value', 'tax_amount']));
        Schema::table('sales', function (Blueprint $table) {
            $table->dropUnique(['shop_id', 'tax_invoice_no']);
            $table->dropColumn(['tax_invoice_no', 'fiscal_invoice_no', 'fiscal_authority']);
        });
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn('hs_code'));
        Schema::table('customers', fn (Blueprint $table) => $table->dropColumn('province'));
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn('province'));
    }
};
