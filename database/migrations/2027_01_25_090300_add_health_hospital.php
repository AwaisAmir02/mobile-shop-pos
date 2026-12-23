<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hospitals only: wards, rooms and beds (the bed board), admissions with the
 * stay on each bed, operation theatres and their bookings.
 *
 * An admission's charges are bills on the payer's account tagged with it
 * (sales.admission_id), posted as they happen so medicines leave stock when
 * given; discharge adds the room-days bill and applies the advance. The
 * discharge summary's free text is encrypted by the model.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('wards', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('ward_rooms', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ward_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->decimal('daily_rate', 12, 2)->default(0);
            $table->timestamps();

            $table->unique(['ward_id', 'name']);
        });

        Schema::create('beds', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('ward_room_id')->constrained()->cascadeOnDelete();
            $table->string('label', 20);
            // Free, cleaning or out of service; "occupied" is worked out from the open stay on it.
            $table->string('status', 16)->default('free');
            $table->timestamps();

            $table->unique(['ward_room_id', 'label']);
        });

        Schema::create('admissions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('admission_no', 20);
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_deposit_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('admitted_at');
            $table->text('reason')->nullable();
            $table->string('icd_code', 10)->nullable();
            $table->string('icd_label', 150)->nullable();
            $table->string('status', 12)->default('admitted');
            $table->timestamp('discharged_at')->nullable();
            $table->string('discharge_type', 12)->nullable();
            $table->text('final_diagnosis')->nullable();
            $table->text('course')->nullable();
            $table->text('procedures_done')->nullable();
            $table->text('discharge_medication')->nullable();
            $table->text('discharge_advice')->nullable();
            $table->date('follow_up_on')->nullable();
            $table->timestamp('summary_signed_at')->nullable();
            $table->foreignId('summary_signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_private')->default(false);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'admission_no']);
            $table->index(['shop_id', 'status']);
        });

        Schema::create('bed_stays', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('bed_id')->constrained()->restrictOnDelete();
            $table->decimal('daily_rate', 12, 2);
            $table->timestamp('from_at');
            $table->timestamp('to_at')->nullable();
            $table->timestamps();

            $table->index(['bed_id', 'to_at']);
        });

        Schema::table('sales', function (Blueprint $table) {
            $table->foreignId('admission_id')->nullable()->constrained()->nullOnDelete();
        });

        Schema::table('health_claims', function (Blueprint $table) {
            $table->foreign('admission_id')->references('id')->on('admissions')->nullOnDelete();
        });

        Schema::table('lab_orders', function (Blueprint $table) {
            $table->foreignId('admission_id')->nullable()->after('visit_id')->constrained()->nullOnDelete();
        });

        Schema::create('operation_theatres', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('theatre_bookings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('operation_theatre_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('anaesthetist_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('service_item_id')->nullable()->constrained()->nullOnDelete();
            $table->string('procedure_name', 150);
            $table->decimal('price', 12, 2)->default(0);
            $table->timestamp('starts_at');
            $table->unsignedSmallInteger('duration_minutes')->default(60);
            $table->string('status', 12)->default('booked');
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['operation_theatre_id', 'starts_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('theatre_bookings');
        Schema::dropIfExists('operation_theatres');
        Schema::table('lab_orders', fn (Blueprint $table) => $table->dropConstrainedForeignId('admission_id'));
        Schema::table('health_claims', fn (Blueprint $table) => $table->dropForeign(['admission_id']));
        Schema::table('sales', fn (Blueprint $table) => $table->dropConstrainedForeignId('admission_id'));
        Schema::dropIfExists('bed_stays');
        Schema::dropIfExists('admissions');
        Schema::dropIfExists('beds');
        Schema::dropIfExists('ward_rooms');
        Schema::dropIfExists('wards');
    }
};
