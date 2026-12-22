<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * A retainer's included hours, with hours logged on it, a
 * limited rollover if it is switched on, and the hours over the allowance
 * charged once staff approve them; a project's plain hourly rate and the
 * invoices made from its hours; and expenses tagged to a retainer, for its
 * profit. Nothing changes on a retainer or project until these are filled in.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('retainers', function (Blueprint $table) {
            // Null: hours aren't counted against it.
            $table->decimal('included_hours', 7, 2)->nullable();
            // Null: unused hours don't roll over. Otherwise the most that carries into the next month.
            $table->decimal('rollover_hours', 7, 2)->nullable();
            // For hours over the allowance, in the retainer's currency.
            $table->decimal('hourly_rate', 12, 2)->nullable();
            // The month ("2027-01") the hours were switched on: months before it have no allowance.
            $table->char('hours_since', 7)->nullable();
        });

        // The terms a month was billed on: a later change is for later months.
        Schema::table('retainer_bills', function (Blueprint $table) {
            $table->decimal('included_hours', 7, 2)->nullable();
            $table->decimal('rollover_hours', 7, 2)->nullable();
        });

        // What was decided about a month's hours over the allowance: charged (hours, rate) or, at 0 hours, let go.
        Schema::create('retainer_extras', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('retainer_id')->constrained()->cascadeOnDelete();
            $table->char('period', 7);
            $table->decimal('over_hours', 7, 2);
            $table->decimal('hours', 7, 2);
            $table->decimal('rate', 12, 2)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // The invoice they went on; empty again when it is cancelled.
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['retainer_id', 'period']);
        });

        Schema::table('projects', function (Blueprint $table) {
            // In the project's currency. Null: hours are cost only.
            $table->decimal('hourly_rate', 12, 2)->nullable();
        });

        // One invoice made from a project's hours. Removed when that invoice is cancelled, which opens its hours again.
        Schema::create('project_hour_bills', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sale_id')->constrained()->cascadeOnDelete();
            $table->decimal('hours', 8, 2);
            $table->decimal('rate', 12, 2);
            $table->decimal('amount', 12, 2);
            $table->timestamps();
        });

        Schema::table('timesheets', function (Blueprint $table) {
            // Hours are on a project or on a retainer, never both.
            $table->unsignedBigInteger('project_id')->nullable()->change();
            $table->foreignId('retainer_id')->nullable()->after('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_hour_bill_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('is_chargeable')->default(true);
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('retainer_id')->nullable()->constrained()->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('expenses', fn (Blueprint $table) => $table->dropConstrainedForeignId('retainer_id'));
        // Hours on a retainer can't be kept without it.
        DB::table('timesheets')->whereNull('project_id')->delete();
        Schema::table('timesheets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('project_hour_bill_id');
            $table->dropConstrainedForeignId('retainer_id');
            $table->dropColumn('is_chargeable');
            $table->unsignedBigInteger('project_id')->nullable(false)->change();
        });
        Schema::dropIfExists('project_hour_bills');
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn('hourly_rate'));
        Schema::dropIfExists('retainer_extras');
        Schema::table('retainer_bills', fn (Blueprint $table) => $table->dropColumn(['included_hours', 'rollover_hours']));
        Schema::table('retainers', fn (Blueprint $table) => $table->dropColumn(['included_hours', 'rollover_hours', 'hourly_rate', 'hours_since']));
    }
};
