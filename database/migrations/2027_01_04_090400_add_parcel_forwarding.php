<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Courier & Logistics C4: parcels handed on to Leopards or PostEx, the cash
 * that courier pays back for them, and which WhatsApp updates go out.
 */
return new class extends Migration
{
    public function up(): void
    {
        // Values of App\Enums\ParcelUpdate. Null: none, since each message can cost the courier.
        Schema::table('courier_settings', fn (Blueprint $table) => $table->json('updates')->nullable()->after('cod_tax_rate'));

        // Which partner courier takes this city, and the city as that courier's own list has it.
        Schema::table('courier_cities', function (Blueprint $table) {
            $table->string('partner_courier', 20)->nullable()->after('delivery');
            $table->string('partner_city', 100)->nullable()->after('partner_courier');
            $table->string('partner_city_name', 100)->nullable()->after('partner_city');
        });

        Schema::create('consignment_forwards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('consignment_id')->constrained()->cascadeOnDelete();
            $table->foreignId('courier_connection_id')->nullable()->constrained()->nullOnDelete();
            $table->string('courier', 20);
            $table->string('tracking_number', 60);
            $table->text('label_url')->nullable();
            $table->string('city_name', 100);
            $table->string('status', 20)->default('booked');
            // The partner's own words for it.
            $table->string('courier_status', 120)->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->string('last_error', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
            $table->index('last_checked_at');
        });

        // Who has it, or delivered it, when that isn't one of the courier's own riders. Cleared when it comes back.
        Schema::table('consignments', fn (Blueprint $table) => $table->string('forwarded_to', 20)->nullable()->after('run_sheet_id'));

        Schema::table('cod_deposits', function (Blueprint $table) {
            // Paid by a partner courier, not a rider: 'counted' reached us, the rest they kept as their charges (an expense).
            $table->string('courier', 20)->nullable()->after('courier_rider_id');
            $table->decimal('partner_charges', 12, 2)->default(0)->after('shortage');
        });

        // Those charges belong to the deposit: cancelled with it, never on their own.
        Schema::table('expenses', fn (Blueprint $table) => $table->foreignId('cod_deposit_id')->nullable()->after('employee_advance_id')->constrained()->nullOnDelete());
    }

    public function down(): void
    {
        Schema::table('expenses', fn (Blueprint $table) => $table->dropConstrainedForeignId('cod_deposit_id'));
        Schema::table('cod_deposits', fn (Blueprint $table) => $table->dropColumn(['courier', 'partner_charges']));
        Schema::table('consignments', fn (Blueprint $table) => $table->dropColumn('forwarded_to'));
        Schema::dropIfExists('consignment_forwards');
        Schema::table('courier_cities', fn (Blueprint $table) => $table->dropColumn(['partner_courier', 'partner_city', 'partner_city_name']));
        Schema::table('courier_settings', fn (Blueprint $table) => $table->dropColumn('updates'));
    }
};
