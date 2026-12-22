<?php

use App\Support\CompanyPlanRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tasks on a project, and hours logged against one. The
 * task board is a plan row of its own, unticked on every Company plan there
 * is today: an admin ticks it in the plans that should have it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_tasks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 160);
            $table->text('details')->nullable();
            $table->date('due_on')->nullable();
            $table->string('status', 20)->default('todo');
            $table->timestamp('done_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['project_id', 'status']);
            $table->index(['shop_id', 'status', 'due_on']);
        });

        Schema::table('timesheets', function (Blueprint $table) {
            $table->foreignId('project_task_id')->nullable()->after('project_milestone_id')->constrained()->nullOnDelete();
        });

        CompanyPlanRows::untick('tool:project_tasks');
    }

    public function down(): void
    {
        Schema::table('timesheets', fn (Blueprint $table) => $table->dropConstrainedForeignId('project_task_id'));
        Schema::dropIfExists('project_tasks');
    }
};
