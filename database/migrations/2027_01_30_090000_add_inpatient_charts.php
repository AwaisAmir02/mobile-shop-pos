<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A hospital admission's chart: the doctor's medicine orders and every dose
 * given against them (the MAR), vitals taken during the stay (with the extra
 * readings an ICU charts), and dated doctor's and nursing notes. Chart rows
 * are never edited or deleted: a wrong one is struck out with a reason and
 * stays visible. Free text is encrypted; the readings are plain, to chart.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('wards', function (Blueprint $table) {
            // An ICU or HDU: its patients' vitals are charted hourly, with the ICU readings.
            $table->boolean('is_icu')->default(false)->after('department_id');
        });

        Schema::create('medication_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('medicine', 150);
            $table->string('dose', 60);
            $table->string('route', 16);
            $table->string('frequency', 10);
            // The clock times its doses are due ("08:00"), from the frequency unless the doctor set them.
            $table->json('times')->nullable();
            $table->dateTime('starts_at');
            // A course with an end (5 days of an antibiotic); null runs until stopped or discharge.
            $table->dateTime('ends_at')->nullable();
            $table->text('instructions')->nullable();
            // The ordering doctor's staff record; user_id is who typed it (a nurse taking a phone order).
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('stopped_at')->nullable();
            $table->foreignId('stopped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('stop_reason', 150)->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'admission_id']);
        });

        Schema::create('medication_doses', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('medication_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            // The scheduled time it was for; null for a dose given when needed (SOS).
            $table->dateTime('due_at')->nullable();
            $table->dateTime('recorded_at');
            $table->string('status', 10);
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 150)->nullable();
            $table->timestamps();

            $table->index(['medication_order_id', 'due_at']);
            $table->index(['shop_id', 'admission_id', 'recorded_at']);
        });

        Schema::create('inpatient_vitals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->dateTime('taken_at');
            $table->unsignedSmallInteger('bp_systolic')->nullable();
            $table->unsignedSmallInteger('bp_diastolic')->nullable();
            $table->unsignedSmallInteger('pulse')->nullable();
            $table->decimal('temperature', 4, 1)->nullable();
            $table->unsignedTinyInteger('resp_rate')->nullable();
            $table->unsignedTinyInteger('spo2')->nullable();
            $table->decimal('sugar', 5, 1)->nullable();
            $table->unsignedTinyInteger('pain')->nullable();
            // The ICU's readings: consciousness, breathing support and the fluid balance.
            $table->unsignedTinyInteger('gcs')->nullable();
            $table->string('respiratory_support', 16)->nullable();
            $table->unsignedTinyInteger('fio2')->nullable();
            $table->unsignedTinyInteger('peep')->nullable();
            $table->smallInteger('cvp')->nullable();
            $table->unsignedSmallInteger('intake_ml')->nullable();
            $table->unsignedSmallInteger('output_ml')->nullable();
            $table->text('note')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 150)->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'admission_id', 'taken_at']);
        });

        Schema::create('inpatient_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 10);
            $table->dateTime('written_at');
            $table->text('body');
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('void_reason', 150)->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'admission_id', 'written_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('inpatient_notes');
        Schema::dropIfExists('inpatient_vitals');
        Schema::dropIfExists('medication_doses');
        Schema::dropIfExists('medication_orders');
        Schema::table('wards', fn (Blueprint $table) => $table->dropColumn('is_icu'));
    }
};
