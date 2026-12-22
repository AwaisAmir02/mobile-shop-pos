<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who works on a project (its team), and a role that sees
 * only the projects its users are on the team of (App\Support\ProjectScope).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('project_members', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('project_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();

            $table->unique(['project_id', 'employee_id']);
        });

        Schema::table('roles', function (Blueprint $table) {
            $table->boolean('own_projects_only')->default(false)->after('own_classes_only');
        });
    }

    public function down(): void
    {
        Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('own_projects_only'));
        Schema::dropIfExists('project_members');
    }
};
