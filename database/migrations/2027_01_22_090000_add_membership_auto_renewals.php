<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Automatic membership renewal through the shop's own Safepay account: the
 * Safepay plan a membership renews on, each member's renewal, and every
 * charge Safepay reported (each one once, by its transaction id).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_plans', function (Blueprint $table) {
            $table->string('safepay_plan_id', 80)->nullable()->after('max_freeze_days');
        });

        Schema::create('membership_auto_renewals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_plan_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payment_gateway_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference', 40)->unique();
            $table->string('subscription_id', 80)->nullable()->index();
            $table->string('status', 20)->default('pending');
            $table->unsignedInteger('failed_charges')->default(0);
            $table->timestamp('last_charged_at')->nullable();
            $table->timestamp('last_failed_at')->nullable();
            $table->string('stopped_reason')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'customer_id', 'status']);
        });

        Schema::create('auto_renewal_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_auto_renewal_id')->constrained()->cascadeOnDelete();
            $table->string('transaction_id', 100);
            $table->string('event', 60);
            $table->boolean('succeeded');
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['membership_auto_renewal_id', 'transaction_id', 'event'], 'auto_renewal_charge_once');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('auto_renewal_charges');
        Schema::dropIfExists('membership_auto_renewals');

        Schema::table('membership_plans', function (Blueprint $table) {
            $table->dropColumn('safepay_plan_id');
        });
    }
};
