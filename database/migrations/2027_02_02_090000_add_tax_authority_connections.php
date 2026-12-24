<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Reporting a shop's sales tax invoices to FBR, PRA, SRB or KPRA:
 *
 * - tax_authority_connections: a shop's own credentials with one authority
 *   (encrypted), its sandbox / production choice and other settings.
 * - fiscal_submissions: each bill (and each cancellation) sent, what was
 *   sent without the credentials, the answer, and the authority's number.
 * - sales.fiscal_qr: what the bill's QR code holds (the number, or the
 *   authority's verification link).
 * - products.fbr_sale_type / fbr_uom: a product's FBR sale type and unit.
 * - shops.fiscal_authority: the authority a shop chose to report to, when
 *   it is not the one its business type and province suggest.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tax_authority_connections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('authority', 10);
            $table->text('credentials');
            $table->json('settings')->nullable();
            $table->string('status', 20);
            $table->text('last_error')->nullable();
            $table->timestamp('verified_at')->nullable();
            $table->foreignId('connected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['shop_id', 'authority']);
        });

        Schema::create('fiscal_submissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->string('authority', 10);
            $table->string('kind', 10);
            $table->string('environment', 12);
            $table->string('status', 12);
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->json('payload')->nullable();
            $table->json('response')->nullable();
            $table->string('fiscal_number', 60)->nullable();
            $table->string('qr_text', 255)->nullable();
            $table->text('error')->nullable();
            $table->timestamp('next_attempt_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            $table->unique(['sale_id', 'kind']);
            $table->index(['status', 'next_attempt_at']);
        });

        Schema::table('sales', fn (Blueprint $table) => $table->string('fiscal_qr', 255)->nullable());

        Schema::table('products', function (Blueprint $table) {
            $table->string('fbr_sale_type', 30)->nullable();
            $table->string('fbr_uom', 60)->nullable();
        });

        Schema::table('shops', fn (Blueprint $table) => $table->string('fiscal_authority', 10)->nullable());
    }

    public function down(): void
    {
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn('fiscal_authority'));
        Schema::table('products', fn (Blueprint $table) => $table->dropColumn(['fbr_sale_type', 'fbr_uom']));
        Schema::table('sales', fn (Blueprint $table) => $table->dropColumn('fiscal_qr'));
        Schema::dropIfExists('fiscal_submissions');
        Schema::dropIfExists('tax_authority_connections');
    }
};
