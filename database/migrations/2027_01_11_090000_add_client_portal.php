<?php

use App\Support\CompanyPlanRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An agency's clients sign in to see their projects,
 * deliverables and invoices, and approve. A plan row of its own, unticked on
 * every Company plan there is today.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Not users, and not a courier's shippers: a client's login opens this portal and nothing else.
        Schema::create('client_logins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            // Phone or email as typed at sign-in; the same person can be a client of two agencies.
            $table->string('login', 120);
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'login']);
        });

        // The agency's own portal address: /client/{code}.
        Schema::table('shops', fn (Blueprint $table) => $table->string('client_portal_code', 40)->nullable()->unique());

        // Answered by the client in the portal, not written down by staff (decided_by, approved_by).
        Schema::table('deliverable_versions', fn (Blueprint $table) => $table->foreignId('client_login_id')->nullable()->constrained()->nullOnDelete());
        Schema::table('project_milestones', fn (Blueprint $table) => $table->foreignId('client_login_id')->nullable()->constrained()->nullOnDelete());

        CompanyPlanRows::untick('tool:client_portal');
    }

    public function down(): void
    {
        Schema::table('project_milestones', fn (Blueprint $table) => $table->dropConstrainedForeignId('client_login_id'));
        Schema::table('deliverable_versions', fn (Blueprint $table) => $table->dropConstrainedForeignId('client_login_id'));
        Schema::table('shops', function (Blueprint $table) {
            $table->dropUnique(['client_portal_code']);
            $table->dropColumn('client_portal_code');
        });
        Schema::dropIfExists('client_logins');
    }
};
