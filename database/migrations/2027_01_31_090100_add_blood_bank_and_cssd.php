<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A hospital's own blood bank, kept the way the blood transfusion authority
 * asks: donors and their deferrals, each donation's pre-donation checks,
 * grouping and infection screening, the bags (units) made from it or
 * received from a regional blood centre, patients' requests with their
 * grouping and cross-matches, every issue signed out, and transfusion
 * reactions. Screening markers, deferral reasons, indications and reaction
 * details are encrypted; the plain status beside each is what the bank
 * works by. And the sterile supply department (CSSD): instrument sets, the
 * sterilizer loads they went through, and where each sterile pack went.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            // Processing charge per blood component, billed when a unit is issued; empty or 0 means not billed.
            $table->json('blood_fees')->nullable();
        });

        Schema::create('blood_donors', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('donor_no', 20);
            $table->string('name', 100);
            $table->text('cnic')->nullable();
            $table->string('phone', 20)->nullable();
            $table->string('gender', 8)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('blood_group', 8)->nullable();
            $table->date('deferred_until')->nullable();
            $table->boolean('deferred_permanently')->default(false);
            $table->text('deferral_reason')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'donor_no']);
            $table->index(['shop_id', 'name']);
        });

        Schema::create('blood_donations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('donation_no', 20);
            $table->foreignId('blood_donor_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);
            // A replacement donor gives for this patient.
            $table->foreignId('for_patient_id')->nullable()->constrained('patients')->nullOnDelete();
            $table->dateTime('collected_at');
            $table->decimal('weight_kg', 5, 1);
            $table->decimal('hb', 4, 1);
            $table->unsignedSmallInteger('bp_systolic');
            $table->unsignedSmallInteger('bp_diastolic');
            $table->unsignedSmallInteger('pulse');
            $table->unsignedSmallInteger('volume_ml');
            $table->text('donor_reaction')->nullable();
            $table->string('blood_group', 8)->nullable();
            $table->foreignId('grouped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('grouped_at')->nullable();
            $table->string('screening', 14)->default('pending');
            $table->text('tti_results')->nullable();
            $table->foreignId('screened_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('screened_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'donation_no']);
            $table->index(['blood_donor_id', 'collected_at']);
        });

        Schema::create('blood_requests', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('request_no', 20);
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->foreignId('admission_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('emergency_arrival_id')->nullable()->constrained()->nullOnDelete();
            $table->string('component', 16);
            $table->unsignedSmallInteger('units');
            $table->string('urgency', 12);
            $table->text('indication')->nullable();
            // The requesting doctor.
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->string('patient_group', 8)->nullable();
            $table->foreignId('grouped_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('grouped_at')->nullable();
            $table->string('status', 12)->default('open');
            $table->dateTime('requested_at');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'request_no']);
            $table->index(['shop_id', 'status']);
            $table->index(['patient_id']);
        });

        Schema::create('blood_units', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('unit_no', 30);
            $table->foreignId('blood_donation_id')->nullable()->constrained()->nullOnDelete();
            $table->string('component', 16);
            $table->string('blood_group', 8)->nullable();
            $table->unsignedSmallInteger('volume_ml')->nullable();
            $table->dateTime('collected_at')->nullable();
            $table->dateTime('expires_at');
            $table->string('status', 12);
            // Received already screened from a regional blood centre or another bank.
            $table->string('received_from', 100)->nullable();
            $table->foreignId('reserved_request_id')->nullable()->constrained('blood_requests')->nullOnDelete();
            $table->string('discard_reason', 20)->nullable();
            $table->string('discard_note', 200)->nullable();
            $table->dateTime('discarded_at')->nullable();
            $table->foreignId('discarded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'unit_no']);
            $table->index(['shop_id', 'status', 'component', 'blood_group']);
            $table->index(['shop_id', 'expires_at']);
        });

        Schema::create('blood_crossmatches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blood_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blood_unit_id')->constrained()->cascadeOnDelete();
            $table->string('result', 14);
            $table->string('method', 60)->nullable();
            $table->dateTime('done_at');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['blood_request_id']);
        });

        Schema::create('blood_issues', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blood_request_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blood_unit_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->dateTime('issued_at');
            // Signed out by (the bank) and to (the nurse or attendant who carried it).
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('received_by', 100);
            // An emergency release before the cross-match, on this doctor's word.
            $table->foreignId('released_by_employee_id')->nullable()->constrained('employees')->nullOnDelete();
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->dateTime('transfusion_started_at')->nullable();
            $table->dateTime('transfusion_ended_at')->nullable();
            $table->dateTime('returned_at')->nullable();
            $table->string('return_reason', 200)->nullable();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['blood_request_id']);
            $table->index(['patient_id']);
        });

        Schema::create('transfusion_reactions', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('blood_issue_id')->constrained()->cascadeOnDelete();
            $table->foreignId('patient_id')->constrained()->cascadeOnDelete();
            $table->dateTime('noticed_at');
            $table->string('kind', 20);
            $table->string('severity', 10);
            $table->text('details')->nullable();
            $table->text('action_taken')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'noticed_at']);
        });

        Schema::create('sterile_sets', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('code', 30);
            $table->string('name', 100);
            $table->string('contents', 500)->nullable();
            // How long a pack stays sterile on the shelf after its cycle.
            $table->unsignedSmallInteger('shelf_days')->default(30);
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['shop_id', 'code']);
        });

        Schema::create('sterilization_cycles', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('cycle_no', 20);
            $table->string('method', 12);
            $table->string('machine', 60)->nullable();
            $table->dateTime('run_at');
            $table->string('result', 10)->default('pending');
            $table->string('note', 200)->nullable();
            $table->foreignId('checked_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('checked_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'cycle_no']);
            $table->index(['shop_id', 'run_at']);
        });

        Schema::create('sterile_packs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sterilization_cycle_id')->constrained()->cascadeOnDelete();
            $table->foreignId('sterile_set_id')->constrained()->cascadeOnDelete();
            $table->date('sterile_until');
            // Where it went: a ward, an operation theatre, or somewhere named.
            $table->foreignId('ward_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('operation_theatre_id')->nullable()->constrained()->nullOnDelete();
            $table->string('issued_to', 100)->nullable();
            $table->dateTime('issued_at')->nullable();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->dateTime('returned_at')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'issued_at']);
            $table->index(['sterile_set_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sterile_packs');
        Schema::dropIfExists('sterilization_cycles');
        Schema::dropIfExists('sterile_sets');
        Schema::dropIfExists('transfusion_reactions');
        Schema::dropIfExists('blood_issues');
        Schema::dropIfExists('blood_crossmatches');
        Schema::dropIfExists('blood_units');
        Schema::dropIfExists('blood_requests');
        Schema::dropIfExists('blood_donations');
        Schema::dropIfExists('blood_donors');
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn('blood_fees'));
    }
};
