<?php

use App\Support\CompanyPlanRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Quality management: the checks a product is inspected against, on arrival
 * or when it is made; inspections, with goods awaiting inspection kept out of
 * stock until they pass; their files; and a log of quality problems. A plan
 * row of its own, unticked on every Company plan until an admin ticks it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inspection_checks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->string('stage', 20);
            $table->string('name', 100);
            $table->string('kind', 20);
            $table->decimal('min', 14, 4)->nullable();
            $table->decimal('max', 14, 4)->nullable();
            $table->string('unit', 20)->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            $table->timestamps();
            $table->index(['product_id', 'stage']);
        });

        Schema::create('inspections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('stage', 20);
            $table->string('status', 20);
            $table->foreignId('product_id')->constrained()->cascadeOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('grn_line_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('production_run_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('stock_in_id')->nullable()->constrained()->nullOnDelete();
            $table->date('received_on');
            $table->decimal('quantity', 12, 3);
            $table->decimal('accepted', 12, 3)->nullable();
            $table->decimal('rejected', 12, 3)->nullable();
            $table->string('reject_reason', 30)->nullable();
            // The check results, each as the check stood when it was inspected.
            $table->json('results')->nullable();
            // The receipt line it came on, to put into stock as it arrived once it passes.
            $table->json('receipt')->nullable();
            $table->string('return_status', 20)->nullable();
            $table->date('returned_on')->nullable();
            $table->string('return_note', 255)->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('inspected_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('inspected_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();
            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'status']);
        });

        // Outside the nightly backup, on the deliverables disk (config/deliverables.php).
        Schema::create('inspection_files', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('inspection_id')->constrained()->cascadeOnDelete();
            $table->string('path');
            $table->string('file_name', 200);
            $table->unsignedBigInteger('file_size');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('quality_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('status', 20);
            $table->foreignId('inspection_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('vendor_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 150);
            $table->text('cause')->nullable();
            $table->text('action')->nullable();
            $table->foreignId('responsible_id')->nullable()->constrained('users')->nullOnDelete();
            $table->date('found_on');
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['shop_id', 'number']);
        });

        CompanyPlanRows::untick('tool:quality');
    }

    public function down(): void
    {
        Schema::dropIfExists('quality_issues');
        Schema::dropIfExists('inspection_files');
        Schema::dropIfExists('inspections');
        Schema::dropIfExists('inspection_checks');
    }
};
