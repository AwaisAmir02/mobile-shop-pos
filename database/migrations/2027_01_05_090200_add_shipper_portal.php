<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Courier Network N3: shippers sign in to see their own parcels and money, and book from their own systems. */
return new class extends Migration
{
    public function up(): void
    {
        // Not users: a shipper's login opens the portal and nothing else.
        Schema::create('shipper_logins', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            // Phone or email as typed at sign-in; the same person can ship with two couriers.
            $table->string('login', 120);
            $table->string('password');
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'login']);
        });

        // Only a hash is kept: a key is shown once.
        Schema::create('shipper_api_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->char('token_hash', 64)->unique();
            $table->string('token_prefix', 12);
            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamps();
        });

        // The courier's own portal address: /ship/{code}.
        Schema::table('courier_settings', fn (Blueprint $table) => $table->string('portal_code', 40)->nullable()->unique()->after('tracking_prefix'));

        // The shipper's own number for a parcel booked by API. Unique, so asking twice books once; emptied when it is cancelled.
        Schema::table('consignments', function (Blueprint $table) {
            $table->string('api_reference', 60)->nullable()->after('reference');
            $table->unique(['customer_id', 'api_reference']);
        });
    }

    public function down(): void
    {
        Schema::table('consignments', function (Blueprint $table) {
            // The unique index may be what backs the customer foreign key, so a plain one takes over first.
            $table->index('customer_id', 'consignments_customer_down');
            $table->dropUnique(['customer_id', 'api_reference']);
            $table->dropColumn('api_reference');
        });
        Schema::table('courier_settings', function (Blueprint $table) {
            $table->dropUnique(['portal_code']);
            $table->dropColumn('portal_code');
        });
        Schema::dropIfExists('shipper_api_tokens');
        Schema::dropIfExists('shipper_logins');
    }
};
