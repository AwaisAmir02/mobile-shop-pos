<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Company group P2, agency: timesheets (a staff member's hours against a
 * project and, if they like, one of its milestones, at the hour cost of the
 * day), expenses tagged to a project, so a project's profit can be worked
 * out; and projects and retainers billed in a foreign currency, booked in
 * rupees at the rate on the day, the same way a foreign purchase order is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('employees', function (Blueprint $table) {
            // What an hour of theirs costs; blank means worked out from the salary (monthly / 208, daily / 8).
            $table->decimal('hourly_cost', 10, 2)->nullable();
        });

        Schema::create('timesheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_milestone_id')->nullable()->constrained()->nullOnDelete();
            $table->date('worked_on');
            $table->decimal('hours', 5, 2);
            // The hour cost when it was logged: a later raise doesn't reprice old hours.
            $table->decimal('hourly_cost', 10, 2);
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'project_id']);
            $table->index(['shop_id', 'employee_id', 'worked_on']);
        });

        Schema::table('expenses', function (Blueprint $table) {
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
        });

        foreach (['projects', 'retainers'] as $name) {
            Schema::table($name, function (Blueprint $table) {
                $table->char('currency', 3)->nullable();
                $table->decimal('exchange_rate', 14, 4)->nullable();
            });
        }
    }

    public function down(): void
    {
        foreach (['projects', 'retainers'] as $name) {
            Schema::table($name, fn (Blueprint $table) => $table->dropColumn(['currency', 'exchange_rate']));
        }

        Schema::table('expenses', fn (Blueprint $table) => $table->dropConstrainedForeignId('project_id'));
        Schema::dropIfExists('timesheets');
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn('hourly_cost'));
    }
};
