<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Hospitals & Clinics: departments and doctors, patients (each with the
 * payer account that settles their bills), visits with their consultation
 * record, prescriptions, amendments to signed records, lab and radiology
 * orders with parameter results, and panel / insurance claims.
 *
 * Clinical free text (complaint, examination, diagnosis note, advice,
 * allergies, conditions, lab values, the CNIC) is encrypted by the models, so
 * those columns are text. Coded and numeric fields (ICD-10 code, vitals,
 * dates, statuses) stay plain to be searched and reported on. Every new
 * column on an existing table is blank or defaulted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('departments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        // A staff member who sees patients: the registration number printed on prescriptions, the fee and their share.
        Schema::create('doctors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->unique()->constrained()->cascadeOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->string('specialty', 80)->nullable();
            $table->string('qualifications', 120)->nullable();
            $table->string('registration_no', 40)->nullable();
            $table->decimal('consultation_fee', 12, 2)->default(0);
            $table->decimal('share_percent', 5, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();
        });

        Schema::create('patients', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // The payer: whose account the bills go on (the patient themselves, a parent, a son).
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('mr_no', 20);
            $table->string('name', 100);
            $table->string('relation', 20)->nullable();
            $table->string('gender', 10)->nullable();
            $table->date('date_of_birth')->nullable();
            // Only the age was given: the date of birth is the 1st of January of that year.
            $table->boolean('dob_estimated')->default(false);
            // The patient's own phone: their one-time codes go here, never to the payer's.
            $table->string('phone', 20)->nullable();
            $table->text('cnic')->nullable();
            // A keyed hash of the CNIC, to find a patient by it without decrypting every row.
            $table->string('cnic_hash', 64)->nullable();
            $table->text('allergies')->nullable();
            $table->text('conditions')->nullable();
            $table->string('photo_path')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'mr_no']);
            $table->index(['shop_id', 'cnic_hash']);
            $table->index(['shop_id', 'name']);
        });

        Schema::table('appointments', function (Blueprint $table) {
            $table->foreignId('patient_id')->nullable()->after('customer_id')->constrained()->nullOnDelete();
        });

        Schema::create('visits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('department_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('appointment_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('visited_at');
            $table->text('complaint')->nullable();
            $table->unsignedSmallInteger('bp_systolic')->nullable();
            $table->unsignedSmallInteger('bp_diastolic')->nullable();
            $table->unsignedSmallInteger('pulse')->nullable();
            $table->decimal('temperature', 4, 1)->nullable();
            $table->decimal('weight', 5, 1)->nullable();
            $table->decimal('sugar', 5, 1)->nullable();
            $table->text('examination')->nullable();
            $table->text('diagnosis')->nullable();
            $table->string('icd_code', 10)->nullable();
            $table->string('icd_label', 150)->nullable();
            $table->text('advice')->nullable();
            $table->date('follow_up_on')->nullable();
            // "Don't make this visit's record available online": nothing of it on the patient's link.
            $table->boolean('is_private')->default(false);
            $table->string('status', 10)->default('open');
            $table->timestamp('signed_at')->nullable();
            $table->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'patient_id', 'visited_at']);
            $table->index(['shop_id', 'employee_id', 'visited_at']);
            $table->index(['shop_id', 'icd_code']);
        });

        Schema::create('patient_prescriptions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('visit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->text('notes')->nullable();
            $table->string('status', 10)->default('open');
            $table->timestamp('signed_at')->nullable();
            $table->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            // The dispensary's bill that gave it out (Dispensing).
            $table->foreignId('dispense_sale_id')->nullable()->constrained('sales')->nullOnDelete();
            $table->timestamp('dispensed_at')->nullable();
            $table->timestamps();
        });

        Schema::create('patient_prescription_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_prescription_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            $table->string('medicine', 150);
            $table->string('dose', 60)->nullable();
            $table->string('frequency', 10)->nullable();
            $table->unsignedSmallInteger('days')->nullable();
            $table->string('timing', 12)->nullable();
            $table->string('instructions', 200)->nullable();
            $table->decimal('quantity', 12, 3)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
        });

        // A change to a signed record, kept beside the original, which is never rewritten.
        Schema::create('clinical_amendments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('subject_type', 30);
            $table->unsignedBigInteger('subject_id');
            $table->string('field', 40);
            $table->text('before')->nullable();
            $table->text('after')->nullable();
            $table->string('reason', 200);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['subject_type', 'subject_id']);
        });

        Schema::create('lab_tests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('kind', 10)->default('lab');
            $table->string('sample', 40)->nullable();
            $table->decimal('price', 12, 2)->default(0);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('lab_test_parameters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lab_test_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->string('unit', 20)->nullable();
            $table->decimal('range_low', 12, 3)->nullable();
            $table->decimal('range_high', 12, 3)->nullable();
            // A range in words, for results that aren't numbers ("Negative").
            $table->string('range_text', 60)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
        });

        Schema::create('lab_orders', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('visit_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('lab_test_id')->nullable()->constrained()->nullOnDelete();
            $table->string('test_name', 100);
            $table->string('kind', 10)->default('lab');
            $table->decimal('price', 12, 2)->default(0);
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status', 12)->default('ordered');
            $table->string('outsourced_to', 100)->nullable();
            $table->string('attachment_path')->nullable();
            $table->string('attachment_name', 150)->nullable();
            $table->text('result_note')->nullable();
            $table->timestamp('signed_at')->nullable();
            $table->foreignId('signed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
            $table->index(['shop_id', 'patient_id']);
        });

        Schema::create('lab_order_results', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lab_order_id')->constrained()->cascadeOnDelete();
            $table->foreignId('lab_test_parameter_id')->nullable()->constrained()->nullOnDelete();
            $table->string('name', 80);
            $table->string('unit', 20)->nullable();
            $table->text('value')->nullable();
            $table->decimal('range_low', 12, 3)->nullable();
            $table->decimal('range_high', 12, 3)->nullable();
            $table->string('range_text', 60)->nullable();
            $table->string('flag', 10)->nullable();
            $table->unsignedSmallInteger('sort_order')->default(0);
        });

        // Who pays instead of the patient: an insurer, a TPA, a company panel, Sehat Card. Each shop keeps its own list.
        Schema::create('health_payers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 100);
            $table->string('kind', 12);
            $table->string('contact', 100)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('health_claims', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('health_payer_id')->constrained()->restrictOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('visit_id')->nullable()->constrained()->nullOnDelete();
            $table->unsignedBigInteger('admission_id')->nullable();
            $table->string('member_no', 60)->nullable();
            $table->decimal('amount_claimed', 12, 2)->default(0);
            $table->decimal('amount_approved', 12, 2)->nullable();
            $table->decimal('amount_paid', 12, 2)->nullable();
            $table->string('status', 12)->default('draft');
            $table->date('submitted_on')->nullable();
            $table->date('decided_on')->nullable();
            $table->date('paid_on')->nullable();
            $table->json('documents')->nullable();
            $table->string('notes', 300)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });

        Schema::table('shops', function (Blueprint $table) {
            // Null: the sub-type's default (a clinic's owner sees clinical records, a hospital's doesn't).
            $table->boolean('owner_clinical_access')->nullable();
            $table->boolean('health_alerts_enabled')->default(true);
        });

        Schema::table('roles', function (Blueprint $table) {
            // A doctor's role that sees only the patients they treat (App\Support\PatientScope).
            $table->boolean('own_patients_only')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('own_patients_only'));
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['owner_clinical_access', 'health_alerts_enabled']));
        Schema::table('appointments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('patient_id');
        });

        foreach (['health_claims', 'health_payers', 'lab_order_results', 'lab_orders', 'lab_test_parameters', 'lab_tests', 'clinical_amendments',
            'patient_prescription_items', 'patient_prescriptions', 'visits', 'patients', 'doctors', 'departments'] as $name) {
            Schema::dropIfExists($name);
        }
    }
};
