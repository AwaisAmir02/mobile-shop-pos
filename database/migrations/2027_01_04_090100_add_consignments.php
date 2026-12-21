<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Courier & Logistics C1: a courier's settings, its rate cards (price per
 * zone and weight), each shipper's terms, and the parcels themselves
 * (consignments; "shipments" is a shop's own table of parcels it sends
 * through someone else's courier) with an append-only line per thing that
 * happens to one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('courier_settings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('tracking_prefix', 4)->nullable();
            // cm³ per kg: length × width × height ÷ this is the volumetric weight.
            $table->unsignedInteger('volumetric_divisor')->default(5000);
            $table->timestamps();
        });

        Schema::create('rate_cards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            // The card everyone without their own is charged by; one per shop.
            $table->boolean('is_default')->default(false);
            $table->boolean('is_active')->default(true);
            $table->decimal('fuel_percent', 5, 2)->default(0);
            // COD fee: this percent of the COD, or the minimum if that is more.
            $table->decimal('cod_fee_percent', 5, 2)->default(0);
            $table->decimal('cod_fee_minimum', 10, 2)->default(0);
            // A returned parcel is charged this percent of its delivery charge (with fuel) instead of it.
            $table->decimal('return_percent', 5, 2)->default(100);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('rate_card_rates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('rate_card_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_zone_id')->constrained()->cascadeOnDelete();
            // Up to half a kilo (blank: the 1 kg price), up to one, and each further kilo or part of one.
            $table->decimal('half_kg', 10, 2)->nullable();
            $table->decimal('one_kg', 10, 2);
            $table->decimal('extra_kg', 10, 2);
            $table->timestamps();

            $table->unique(['rate_card_id', 'courier_zone_id']);
        });

        Schema::create('shipper_accounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->unique()->constrained()->cascadeOnDelete();
            // cod: charges come off the COD the courier holds; monthly: one invoice for the month.
            $table->string('billing', 10)->default('cod');
            $table->foreignId('rate_card_id')->nullable()->constrained()->nullOnDelete();
            // Their receivers confirm with a code sent to their phone.
            $table->boolean('otp_required')->default(false);
            $table->string('pickup_address', 255)->nullable();
            // Where their payouts go ("Meezan 0101…, Ali Traders"): printed on the statement, never used to send money.
            $table->string('payout_details', 255)->nullable();
            $table->timestamps();
        });

        Schema::create('consignments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('tracking_number', 20);
            // Null: a walk-in, who paid when booking (sale_id).
            $table->foreignId('customer_id')->nullable()->constrained()->restrictOnDelete();
            $table->string('sender_name', 120);
            $table->string('sender_phone', 50)->nullable();
            $table->string('receiver_name', 120);
            $table->string('receiver_phone', 50);
            $table->string('receiver_phone_normalized', 20)->nullable();
            $table->string('receiver_address', 500);
            $table->foreignId('courier_city_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('courier_zone_id')->nullable()->constrained()->nullOnDelete();
            $table->string('city_name', 80);
            $table->string('reference', 60)->nullable();
            $table->string('contents', 255)->nullable();
            $table->unsignedSmallInteger('pieces')->default(1);
            $table->unsignedInteger('weight_grams');
            $table->decimal('length_cm', 6, 1)->nullable();
            $table->decimal('width_cm', 6, 1)->nullable();
            $table->decimal('height_cm', 6, 1)->nullable();
            $table->unsignedInteger('charged_grams');
            $table->decimal('cod_amount', 12, 2)->default(0);
            // Quoted when booked, from the card in force then; a later change to the card doesn't touch it.
            $table->foreignId('rate_card_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('delivery_charge', 10, 2);
            $table->decimal('fuel_charge', 10, 2)->default(0);
            $table->decimal('cod_fee', 10, 2)->default(0);
            $table->decimal('return_charge', 10, 2)->default(0);
            // What it was charged in the end, and the day it became due: on delivery or return (a walk-in: when booked).
            $table->decimal('charged_amount', 10, 2)->nullable();
            $table->date('charged_on')->nullable();
            $table->string('status', 20)->default('booked');
            $table->timestamp('delivered_at')->nullable();
            $table->timestamp('returned_at')->nullable();
            $table->string('special_instructions', 255)->nullable();
            // The bill its charge is on: a walk-in's receipt, a payout's or a monthly invoice.
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'tracking_number']);
            $table->index(['shop_id', 'status']);
            $table->index(['shop_id', 'created_at']);
            $table->index(['shop_id', 'customer_id', 'charged_on']);
            $table->index(['shop_id', 'receiver_phone_normalized']);
        });

        Schema::create('consignment_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('consignment_id')->constrained()->cascadeOnDelete();
            $table->string('status', 20);
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->nullable();
        });
    }

    public function down(): void
    {
        foreach (['consignment_events', 'consignments', 'shipper_accounts', 'rate_card_rates', 'rate_cards', 'courier_settings'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
