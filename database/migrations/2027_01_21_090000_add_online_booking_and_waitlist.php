<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Salons, spas, gyms and trainers: a public page where customers book open
 * times themselves, and a waitlist for a full time that is offered on when a
 * place frees up. Bookings are ordinary appointments (source online).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->boolean('online_booking_enabled')->default(false);
            $table->string('booking_token', 40)->nullable()->unique();
            // Opening hours per weekday, slot length, how far ahead and how much notice (App\Support\BookingSettings).
            $table->json('booking_settings')->nullable();
        });

        Schema::table('service_items', function (Blueprint $table) {
            $table->boolean('bookable_online')->default(false);
            // A class's fixed start times per weekday, e.g. {"1": ["07:00", "18:00"]}.
            $table->json('class_times')->nullable();
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->string('source', 20)->default('desk');
            $table->string('public_token', 40)->nullable()->unique();
        });

        Schema::create('waitlist_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('service_item_id')->constrained('service_items')->cascadeOnDelete();
            // The staff member asked for; when offered, the one whose time freed up.
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('starts_at');
            $table->string('name', 100);
            $table->string('phone', 20);
            $table->string('token', 40)->unique();
            $table->string('status', 20)->default('waiting');
            $table->timestamp('offered_at')->nullable();
            $table->timestamp('offer_expires_at')->nullable();
            $table->string('notify_error', 255)->nullable();
            $table->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->index(['shop_id', 'service_item_id', 'starts_at', 'status'], 'waitlist_slot_index');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('waitlist_entries');

        Schema::table('appointments', function (Blueprint $table) {
            $table->dropUnique(['public_token']);
            $table->dropColumn(['source', 'public_token']);
        });

        Schema::table('service_items', function (Blueprint $table) {
            $table->dropColumn(['bookable_online', 'class_times']);
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->dropUnique(['booking_token']);
            $table->dropColumn(['online_booking_enabled', 'booking_token', 'booking_settings']);
        });
    }
};
