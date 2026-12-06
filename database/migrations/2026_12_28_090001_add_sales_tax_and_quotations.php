<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company group P1, stage C2.
 *
 * - The Food group's own-rate sales tax becomes every shop's: the five
 *   shops.food_tax_* columns are renamed sales_tax_* (values kept, so a
 *   restaurant's settings carry over as they are), and a shop can print its
 *   own NTN and STRN on its invoices. Customers already have ntn / strn
 *   (Wholesale tools).
 * - Quotations and proforma invoices, with their lines, that become a sale,
 *   a sales order or (an agency's) a project.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->renameColumn('food_tax_enabled', 'sales_tax_enabled');
            $table->renameColumn('food_tax_authority', 'sales_tax_authority');
            $table->renameColumn('food_tax_cash_rate', 'sales_tax_rate');
            $table->renameColumn('food_tax_card_rate', 'sales_tax_card_rate');
            $table->renameColumn('food_tax_inclusive', 'sales_tax_inclusive');
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->string('ntn', 30)->nullable();
            $table->string('strn', 30)->nullable();
        });

        Schema::create('quotations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            // quotation | proforma (QuotationKind): only the document's title and wording differ.
            $table->string('kind', 20)->default('quotation');
            $table->date('quote_date');
            $table->date('valid_until')->nullable();
            // open | accepted | declined | cancelled (QuotationStatus); expired is worked out from valid_until.
            $table->string('status', 20)->default('open');
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('discount', 12, 2)->default(0);
            $table->text('note')->nullable();
            $table->text('terms')->nullable();
            // What it became, once accepted.
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sales_order_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('decided_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'status']);
        });

        Schema::create('quotation_lines', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('quotation_id')->constrained()->cascadeOnDelete();
            // A product from stock, or none for a line quoted by its description (a service, transport, a milestone).
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description', 255);
            $table->decimal('quantity', 12, 3);
            $table->string('unit', 20)->default('piece');
            $table->decimal('unit_price', 12, 2);
            $table->decimal('discount', 12, 2)->default(0);
            $table->decimal('line_total', 12, 2);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('quotation_lines');
        Schema::dropIfExists('quotations');

        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['ntn', 'strn']));

        Schema::table('shops', function (Blueprint $table) {
            $table->renameColumn('sales_tax_enabled', 'food_tax_enabled');
            $table->renameColumn('sales_tax_authority', 'food_tax_authority');
            $table->renameColumn('sales_tax_rate', 'food_tax_cash_rate');
            $table->renameColumn('sales_tax_card_rate', 'food_tax_card_rate');
            $table->renameColumn('sales_tax_inclusive', 'food_tax_inclusive');
        });
    }
};
