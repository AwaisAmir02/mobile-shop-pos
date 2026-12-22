<?php

use App\Support\CompanyPlanRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Deliverables (files and links, in versions, approved or
 * sent back), and projects that are only billed once the client approves. A
 * plan row of its own, unticked on every Company plan there is today, with a
 * placeholder of 10 GB for the admin to set.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('deliverables', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            // Null: the project as a whole, or its milestone was removed.
            $table->foreignId('project_milestone_id')->nullable()->constrained()->nullOnDelete();
            $table->string('title', 150);
            // waiting | changes_requested | approved: the client on its latest version.
            $table->string('status', 20)->default('waiting');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('deliverable_versions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('deliverable_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('number');
            $table->string('path')->nullable();
            $table->string('file_name')->nullable();
            $table->unsignedBigInteger('file_size')->default(0);
            $table->string('url', 2000)->nullable();
            $table->string('note', 1000)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('file_removed_at')->nullable();
            $table->string('decision', 20)->nullable();
            $table->string('decided_name', 120)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->foreignId('decided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('feedback', 2000)->nullable();
            $table->timestamps();

            $table->unique(['deliverable_id', 'number']);
        });

        Schema::table('projects', function (Blueprint $table) {
            $table->boolean('client_approval_required')->default(false);
            $table->timestamp('files_warned_at')->nullable();
        });

        Schema::table('project_milestones', function (Blueprint $table) {
            $table->timestamp('approved_at')->nullable();
            $table->string('approved_name', 120)->nullable();
            $table->foreignId('approved_by')->nullable()->constrained('users')->nullOnDelete();
        });

        CompanyPlanRows::untick('tool:deliverables');
        CompanyPlanRows::limit('tool:deliverables', 10);
    }

    public function down(): void
    {
        Schema::table('project_milestones', function (Blueprint $table) {
            $table->dropConstrainedForeignId('approved_by');
            $table->dropColumn(['approved_at', 'approved_name']);
        });
        Schema::table('projects', fn (Blueprint $table) => $table->dropColumn(['client_approval_required', 'files_warned_at']));
        Schema::dropIfExists('deliverable_versions');
        Schema::dropIfExists('deliverables');
    }
};
