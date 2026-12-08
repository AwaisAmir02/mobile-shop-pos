<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enquiries (shared tool, 2026-12-07): someone who asked before buying,
 * followed up until it is won (the business's own first document: a
 * quotation, an admitted student, a membership, a shop on a route) or lost
 * with a reason. No customer record until it is won. Each follow-up is kept
 * as a line of its own, so what was said last time is never typed over.
 * Plus a gym or trainer's own switch (off by default).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enquiries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->string('name', 120);
            $table->string('business_name', 150)->nullable();
            $table->string('phone', 50)->nullable();
            $table->string('phone_normalized', 20)->nullable();
            // What they asked about: "Class 5 admission", "500 cartons a month", "3-month membership".
            $table->string('interest', 255)->nullable();
            $table->string('source', 20);
            // A distributor's prospect: the beat the booker meets them on.
            $table->foreignId('route_id')->nullable()->constrained('delivery_routes')->nullOnDelete();
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->date('next_follow_up_on')->nullable();
            $table->string('note', 1000)->nullable();
            $table->string('status', 10)->default('open');
            $table->string('lost_reason', 255)->nullable();
            $table->timestamp('closed_at')->nullable();
            // Set when the contact becomes (or is found to be) a customer.
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            // What it became when won (App\Enums\EnquiryOutcome) and that document's id.
            $table->string('outcome', 20)->nullable();
            $table->unsignedBigInteger('outcome_id')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'status', 'next_follow_up_on']);
            $table->index(['shop_id', 'phone_normalized']);
        });

        Schema::create('enquiry_follow_ups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('enquiry_id')->constrained()->cascadeOnDelete();
            $table->string('note', 1000);
            // The next follow-up date set with it (null: none set).
            $table->date('next_follow_up_on')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
        });

        Schema::table('shops', fn (Blueprint $table) => $table->boolean('enquiries_enabled')->default(false)->after('branch_stock_enabled'));
    }

    public function down(): void
    {
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn('enquiries_enabled'));
        Schema::dropIfExists('enquiry_follow_ups');
        Schema::dropIfExists('enquiries');
    }
};
