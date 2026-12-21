<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Courier & Logistics C2: riders (one of the shop's staff, with an optional
 * phone login that isn't a staff user), pickups, run sheets, and what
 * happened at the door: who took the parcel, the photo and the code.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            // A courier's rider: opens only their own parcels, and isn't counted as a staff user.
            $table->boolean('is_rider')->default(false)->after('is_owner');
        });

        Schema::create('courier_riders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Their pay, attendance and advances are the employee's.
            $table->foreignId('employee_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->unique()->constrained()->nullOnDelete();
            $table->string('vehicle', 60)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('pickups', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('courier_rider_id')->nullable()->constrained()->nullOnDelete();
            $table->date('pickup_date');
            $table->string('time_window', 60)->nullable();
            $table->string('address', 255);
            $table->string('phone', 50)->nullable();
            $table->unsignedSmallInteger('expected_parcels')->nullable();
            $table->unsignedSmallInteger('collected_parcels')->nullable();
            $table->string('status', 20)->default('scheduled');
            $table->string('note', 255)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('collected_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'pickup_date']);
        });

        Schema::create('run_sheets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('courier_rider_id')->constrained()->restrictOnDelete();
            $table->date('run_date');
            $table->string('status', 20)->default('out');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });

        Schema::create('run_sheet_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('run_sheet_id')->constrained()->cascadeOnDelete();
            $table->foreignId('consignment_id')->constrained()->cascadeOnDelete();
            // To the receiver, or back to the shipper.
            $table->boolean('is_return')->default(false);
            // Null while the rider still has it.
            $table->string('outcome', 20)->nullable();
            $table->string('reason', 255)->nullable();
            $table->timestamp('done_at')->nullable();
            $table->timestamps();

            $table->unique(['run_sheet_id', 'consignment_id']);
        });

        Schema::table('consignments', function (Blueprint $table) {
            // Who has it, or had it last; the run sheet only while they are out with it.
            $table->foreignId('courier_rider_id')->nullable()->after('status')->constrained()->nullOnDelete();
            $table->foreignId('run_sheet_id')->nullable()->after('courier_rider_id')->constrained()->nullOnDelete();
            $table->unsignedTinyInteger('attempts')->default(0)->after('run_sheet_id');
            $table->string('received_by', 120)->nullable()->after('attempts');
            // On the private disk; dropped after six months (parcels:clean-photos), keeping the date it was.
            $table->string('delivery_photo_path')->nullable()->after('received_by');
            $table->timestamp('photo_removed_at')->nullable()->after('delivery_photo_path');
            // The shipper's receivers confirm with a code: set when booked, from their terms then.
            $table->boolean('otp_required')->default(false)->after('photo_removed_at');
            $table->text('delivery_code')->nullable()->after('otp_required');
            $table->unsignedTinyInteger('delivery_code_tries')->default(0)->after('delivery_code');
            $table->timestamp('delivery_code_sent_at')->nullable()->after('delivery_code_tries');
        });
    }

    public function down(): void
    {
        Schema::table('consignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('courier_rider_id');
            $table->dropConstrainedForeignId('run_sheet_id');
            $table->dropColumn(['attempts', 'received_by', 'delivery_photo_path', 'photo_removed_at', 'otp_required', 'delivery_code', 'delivery_code_tries', 'delivery_code_sent_at']);
        });

        foreach (['run_sheet_items', 'run_sheets', 'pickups', 'courier_riders'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('users', fn (Blueprint $table) => $table->dropColumn('is_rider'));
    }
};
