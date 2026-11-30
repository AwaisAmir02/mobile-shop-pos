<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Food group P2: catering events with quote options, table reservations, QR
 * ordering from the table, the print queue with its agents and printers, and
 * delivery-platform orders into the kitchen (store connections with kitchen
 * on, and the platform's items matched to menu items). Every new column on an
 * existing table is blank or defaulted to nothing, so existing rows read as
 * before. No plan, billing or WhatsApp template changes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('catering_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('number');
            $table->foreignId('customer_id')->constrained()->cascadeOnDelete();
            $table->string('title', 120);
            $table->date('event_date');
            $table->time('event_time')->nullable();
            $table->string('venue', 255)->nullable();
            $table->unsignedInteger('guests_expected');
            // Confirmed with the customer: the bill is never for fewer.
            $table->unsignedInteger('guests_guaranteed')->nullable();
            $table->unsignedInteger('guests_final')->nullable();
            $table->string('status', 20)->default('enquiry');
            $table->unsignedBigInteger('chosen_option_id')->nullable();
            $table->string('note', 500)->nullable();
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancel_reason', 255)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'number']);
            $table->index(['shop_id', 'event_date']);
        });

        Schema::create('catering_options', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('catering_event_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->decimal('per_head_price', 12, 2);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('catering_events', fn (Blueprint $table) => $table->foreign('chosen_option_id')->references('id')->on('catering_options')->nullOnDelete());

        Schema::create('catering_option_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('catering_option_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);
            // A dish: a menu item (its recipe is taken per portion) or just a name; portions per head.
            $table->foreignId('menu_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 120);
            $table->decimal('portions_per_head', 8, 3)->nullable();
            // An extra: a fixed charge.
            $table->decimal('amount', 12, 2)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::create('table_reservations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('dining_table_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 100);
            $table->unsignedTinyInteger('party_size');
            $table->dateTime('starts_at');
            $table->unsignedSmallInteger('duration_minutes');
            $table->string('status', 20)->default('booked');
            $table->string('note', 255)->nullable();
            $table->foreignId('food_order_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('reminded_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['dining_table_id', 'starts_at']);
            $table->index(['shop_id', 'status', 'starts_at']);
        });

        Schema::table('customer_deposits', function (Blueprint $table) {
            $table->foreignId('catering_event_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('table_reservation_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('dining_tables', function (Blueprint $table) {
            // The table's QR code: the guest ordering page. Replaced by "New code".
            $table->string('qr_token', 40)->nullable()->unique();
        });

        Schema::table('food_order_items', function (Blueprint $table) {
            // Ordered by a guest from the table's QR page.
            $table->boolean('by_guest')->default(false);
        });

        Schema::table('food_orders', function (Blueprint $table) {
            // An order that came from a delivery platform (its store order).
            $table->foreignId('store_order_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->unsignedSmallInteger('catering_forfeit_days')->default(7);
            $table->boolean('reservation_deposits')->default(false);
            $table->unsignedSmallInteger('reservation_minutes')->default(90);
            $table->unsignedSmallInteger('reservation_hold_minutes')->default(15);
            $table->boolean('qr_orders_need_approval')->default(true);
        });

        Schema::create('print_agents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->char('token_hash', 64)->unique();
            $table->string('token_prefix', 12);
            $table->timestamp('last_seen_at')->nullable();
            $table->string('version', 20)->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('printers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('connection', 20);
            // Network: "192.168.1.50:9100". Windows: the printer's name as Windows shows it.
            $table->string('address', 120);
            $table->unsignedTinyInteger('paper_mm')->default(80);
            // The station whose tickets it prints; none = any station's.
            $table->foreignId('kitchen_station_id')->nullable()->constrained()->nullOnDelete();
            $table->boolean('prints_tickets')->default(true);
            $table->boolean('prints_receipts')->default(false);
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('print_jobs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('printer_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 20);
            $table->string('reference', 60);
            // The ESC/POS bytes, base64.
            $table->longText('payload');
            $table->string('status', 20)->default('queued');
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->foreignId('print_agent_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('printed_at')->nullable();
            $table->string('error', 255)->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });

        Schema::table('store_connections', function (Blueprint $table) {
            // A food shop's delivery platform: accepted orders go to the kitchen as food orders.
            $table->boolean('to_kitchen')->default(false);
            $table->boolean('auto_accept')->default(false);
            $table->unsignedSmallInteger('accept_minutes')->default(8);
        });

        Schema::table('store_orders', function (Blueprint $table) {
            $table->timestamp('accept_by')->nullable();
            $table->foreignId('food_order_id')->nullable()->constrained()->nullOnDelete();
            // The last status told to the platform (accepted, prepared, picked_up, rejected).
            $table->string('platform_status', 20)->nullable();
        });

        Schema::table('store_order_items', function (Blueprint $table) {
            $table->foreignId('menu_item_id')->nullable()->constrained()->nullOnDelete();
        });

        // A platform's item code matched to a menu item, remembered for its next orders.
        Schema::create('store_menu_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_connection_id')->constrained()->cascadeOnDelete();
            $table->string('external_sku', 100);
            $table->foreignId('menu_item_id')->constrained()->cascadeOnDelete();
            $table->timestamps();

            $table->unique(['store_connection_id', 'external_sku']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('store_menu_mappings');
        Schema::table('store_order_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('menu_item_id'));
        Schema::table('store_orders', function (Blueprint $table) {
            $table->dropConstrainedForeignId('food_order_id');
            $table->dropColumn(['accept_by', 'platform_status']);
        });
        Schema::table('store_connections', fn (Blueprint $table) => $table->dropColumn(['to_kitchen', 'auto_accept', 'accept_minutes']));
        Schema::dropIfExists('print_jobs');
        Schema::dropIfExists('printers');
        Schema::dropIfExists('print_agents');
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['catering_forfeit_days', 'reservation_deposits', 'reservation_minutes', 'reservation_hold_minutes', 'qr_orders_need_approval']));
        Schema::table('food_orders', fn (Blueprint $table) => $table->dropConstrainedForeignId('store_order_id'));
        Schema::table('food_order_items', fn (Blueprint $table) => $table->dropColumn('by_guest'));
        Schema::table('dining_tables', fn (Blueprint $table) => $table->dropColumn('qr_token'));
        Schema::table('customer_deposits', function (Blueprint $table) {
            $table->dropConstrainedForeignId('catering_event_id');
            $table->dropConstrainedForeignId('table_reservation_id');
        });
        Schema::dropIfExists('table_reservations');
        Schema::table('catering_events', fn (Blueprint $table) => $table->dropForeign(['chosen_option_id']));
        Schema::dropIfExists('catering_option_items');
        Schema::dropIfExists('catering_options');
        Schema::dropIfExists('catering_events');
    }
};
