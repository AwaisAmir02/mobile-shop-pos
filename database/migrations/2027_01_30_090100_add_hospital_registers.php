<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A hospital's registers: emergency arrivals with their triage and what
 * happened next, medico-legal cases (MLC) for the police, and the birth and
 * death registers. The registers' clinical text (injuries, cause of death,
 * delivery notes) is encrypted, with a plain ICD-10 code beside the cause of
 * death to count by. A register entry is corrected by an amendment, never
 * edited silently.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('emergency_arrivals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->string('er_no', 20);
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->dateTime('arrived_at');
            $table->string('arrival_mode', 16);
            $table->string('brought_by', 100)->nullable();
            $table->string('triage', 8)->nullable();
            $table->dateTime('triaged_at')->nullable();
            $table->text('complaint')->nullable();
            // The ER doctor who saw them.
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('seen_at')->nullable();
            $table->string('outcome', 16)->default('waiting');
            $table->dateTime('outcome_at')->nullable();
            $table->foreignId('admission_id')->nullable()->constrained()->nullOnDelete();
            $table->string('referred_to', 150)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'er_no']);
            $table->index(['shop_id', 'arrived_at']);
            $table->index(['shop_id', 'outcome']);
        });

        Schema::create('medico_legal_cases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('mlc_no', 20);
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            // Where the case came in: the ER, an admission, or both.
            $table->foreignId('emergency_arrival_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('admission_id')->nullable()->constrained()->nullOnDelete();
            $table->string('case_type', 20);
            $table->dateTime('reported_at');
            $table->dateTime('incident_at')->nullable();
            $table->string('brought_by', 100)->nullable();
            $table->string('police_station', 100)->nullable();
            $table->dateTime('police_informed_at')->nullable();
            $table->string('officer_name', 100)->nullable();
            $table->string('officer_rank', 40)->nullable();
            $table->string('officer_number', 30)->nullable();
            // The police docket / rapat number the officer brings.
            $table->string('docket_no', 40)->nullable();
            $table->text('findings')->nullable();
            // The medical officer who examined them.
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'mlc_no']);
            $table->index(['shop_id', 'reported_at']);
        });

        Schema::create('birth_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('record_no', 20);
            // The mother's admission.
            $table->foreignId('admission_id')->constrained()->cascadeOnDelete();
            $table->foreignId('mother_patient_id')->constrained('patients')->cascadeOnDelete();
            $table->dateTime('born_at');
            $table->string('gender', 10)->nullable();
            $table->unsignedSmallInteger('weight_grams')->nullable();
            $table->string('delivery', 12);
            $table->string('outcome', 12)->default('live');
            $table->string('father_name', 100)->nullable();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->text('notes')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'record_no']);
            $table->index(['shop_id', 'born_at']);
        });

        Schema::create('death_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('record_no', 20);
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('emergency_arrival_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('died_at');
            $table->text('cause')->nullable();
            $table->string('icd_code', 10)->nullable();
            $table->string('icd_label', 150)->nullable();
            // The doctor who certifies the death.
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->string('next_of_kin', 100)->nullable();
            $table->string('kin_relation', 30)->nullable();
            $table->string('kin_phone', 20)->nullable();
            $table->text('kin_cnic')->nullable();
            $table->string('body_handed_to', 100)->nullable();
            $table->dateTime('body_handed_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'record_no']);
            // A person dies once.
            $table->unique(['shop_id', 'patient_id']);
            $table->index(['shop_id', 'died_at']);
            $table->index(['shop_id', 'icd_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('death_records');
        Schema::dropIfExists('birth_records');
        Schema::dropIfExists('medico_legal_cases');
        Schema::dropIfExists('emergency_arrivals');
    }
};
