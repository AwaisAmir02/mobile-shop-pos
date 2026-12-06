<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company group P1, stage C3: an agency's projects billed by milestone, and
 * monthly retainers that bill themselves. Both bill through CreateSale, so
 * the invoices, dues, payments and ledger are the ordinary ones.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('projects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            // active | completed | cancelled (ProjectStatus)
            $table->string('status', 20)->default('active');
            $table->date('starts_on')->nullable();
            $table->date('due_on')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'status']);
        });

        Schema::create('project_milestones', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->string('title', 150);
            $table->decimal('amount', 12, 2);
            $table->date('due_on')->nullable();
            $table->unsignedSmallInteger('position')->default(0);
            // Its invoice once billed; cancelling that invoice opens the milestone again.
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('billed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('retainers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 150);
            $table->decimal('amount', 12, 2);
            // The day of the month it bills on, 1 to 28 so every month has it.
            $table->unsignedTinyInteger('bill_day');
            $table->date('starts_on');
            $table->date('ends_on')->nullable();
            // active | paused | ended (RetainerStatus)
            $table->string('status', 20)->default('active');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });

        // One row per month billed, so a month is never billed twice by the daily run.
        // A cancelled invoice keeps its row: "Bill again" replaces it on purpose.
        Schema::create('retainer_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('retainer_id')->constrained()->cascadeOnDelete();
            $table->char('period', 7);
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['retainer_id', 'period']);
        });

        Schema::table('quotations', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->after('sales_order_id')->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('quotations', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_id');
        });

        Schema::dropIfExists('retainer_bills');
        Schema::dropIfExists('retainers');
        Schema::dropIfExists('project_milestones');
        Schema::dropIfExists('projects');
    }
};
