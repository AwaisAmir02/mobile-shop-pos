<?php

use App\Support\CompanyPlanRows;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Proposals (scope of work) accepted on a private link. A
 * plan row of its own, unticked on every Company plan there is today.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('proposals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('title', 150);
            // Null while it is for someone who isn't a customer yet.
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('enquiry_id')->nullable()->constrained()->nullOnDelete();
            $table->string('client_name', 120);
            $table->string('client_business', 150)->nullable();
            $table->string('client_phone', 50)->nullable();
            $table->string('client_email', 150)->nullable();
            $table->text('intro')->nullable();
            $table->text('terms')->nullable();
            // Null: rupees.
            $table->string('currency', 3)->nullable();
            $table->date('due_on')->nullable();
            $table->date('valid_until')->nullable();
            // open | accepted | withdrawn (ProposalStatus); expired is worked out from valid_until.
            $table->string('status', 20)->default('open');
            $table->string('token', 40)->unique();
            $table->string('accepted_name', 120)->nullable();
            $table->date('accepted_on')->nullable();
            $table->string('accepted_ip', 45)->nullable();
            $table->timestamp('accepted_at')->nullable();
            $table->timestamp('withdrawn_at')->nullable();
            $table->foreignId('project_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'status']);
        });

        Schema::create('proposal_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('proposal_id')->constrained()->cascadeOnDelete();
            $table->unsignedSmallInteger('position')->default(0);
            $table->string('title', 150);
            $table->text('body')->nullable();
            $table->decimal('amount', 14, 2)->nullable();
            $table->timestamps();
        });

        CompanyPlanRows::untick('tool:proposals');
    }

    public function down(): void
    {
        Schema::dropIfExists('proposal_sections');
        Schema::dropIfExists('proposals');
    }
};
