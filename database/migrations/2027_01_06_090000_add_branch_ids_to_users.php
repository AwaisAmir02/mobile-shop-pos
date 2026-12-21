<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which branches a staff member may see (User::allowedBranchIds). Null keeps
 * what branch_id alone always meant: that one branch, or every branch when it
 * is empty. A list is those branches, and an empty list is none at all.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->json('branch_ids')->nullable()->after('branch_id'));
    }

    public function down(): void
    {
        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('branch_ids'));
    }
};
