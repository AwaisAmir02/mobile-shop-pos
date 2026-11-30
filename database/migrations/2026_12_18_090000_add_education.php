<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Education group P1 (school, college, academy / tuition centre): classes and
 * sections, students and their families, fee heads and class fees, monthly
 * fee vouchers (Sales with fee lines), charges waiting for the next voucher,
 * and daily student attendance. Every new column on an existing table is
 * blank or defaulted, so existing rows read as before.
 *
 * Kept to the minimum about children: no B-Form / CNIC, no medical notes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('school_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('class_sections', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->string('name', 40);
            $table->timestamps();

            $table->unique(['school_class_id', 'name']);
        });

        // Who teaches a section: a teacher whose role is limited to their own classes sees only these.
        Schema::create('class_section_teacher', function (Blueprint $table) {
            $table->id();
            $table->foreignId('class_section_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();

            $table->unique(['class_section_id', 'employee_id']);
        });

        Schema::create('students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            // The family: who pays and who the school messages. Siblings share it.
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->string('name', 100);
            $table->string('guardian_relation', 20)->nullable();
            $table->string('gender', 10)->nullable();
            $table->date('date_of_birth')->nullable();
            $table->string('admission_no', 20);
            $table->date('admitted_on');
            $table->foreignId('class_section_id')->nullable()->constrained()->nullOnDelete();
            $table->string('roll_no', 20)->nullable();
            $table->string('status', 10)->default('active');
            $table->date('left_on')->nullable();
            $table->string('left_reason', 150)->nullable();
            $table->string('photo_path')->nullable();
            $table->decimal('concession_percent', 5, 2)->default(0);
            $table->timestamp('erased_at')->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'admission_no']);
            $table->index(['shop_id', 'status', 'class_section_id']);
        });

        Schema::create('student_enrollments', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('class_section_id')->nullable()->constrained()->nullOnDelete();
            $table->date('from_date');
            $table->date('to_date')->nullable();
            $table->timestamps();
        });

        Schema::create('fee_heads', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->string('frequency', 12);
            $table->json('months')->nullable();
            $table->boolean('concession_applies')->default(false);
            $table->boolean('is_active')->default(true);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('class_fees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_head_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            $table->unique(['school_class_id', 'fee_head_id']);
        });

        // One student's own amount for a head (a scholarship, transport for those who use it); 0 = exempt.
        Schema::create('student_fees', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('fee_head_id')->constrained()->cascadeOnDelete();
            $table->decimal('amount', 12, 2);
            $table->timestamps();

            $table->unique(['student_id', 'fee_head_id']);
        });

        Schema::create('fee_vouchers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('sale_id')->unique()->constrained()->restrictOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->date('period');
            $table->date('issued_on');
            $table->date('due_on');
            $table->foreignId('replaces_voucher_id')->nullable()->constrained('fee_vouchers')->nullOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->timestamp('due_reminded_at')->nullable();
            $table->timestamp('fined_at')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'period']);
            $table->index(['customer_id', 'period']);
        });

        Schema::create('fee_charges', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->foreignId('student_id')->nullable()->constrained()->nullOnDelete();
            $table->string('kind', 12);
            $table->foreignId('fee_head_id')->nullable()->constrained()->nullOnDelete();
            $table->string('description', 120);
            $table->decimal('amount', 12, 2);
            $table->string('status', 10)->default('pending');
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            // A late fine: the overdue voucher it is for.
            $table->foreignId('fee_voucher_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->index(['customer_id', 'status']);
        });

        Schema::create('student_attendances', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('class_section_id')->nullable()->constrained()->nullOnDelete();
            $table->date('date');
            $table->string('status', 10);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('alerted_at')->nullable();
            $table->timestamps();

            $table->unique(['student_id', 'date']);
            $table->index(['shop_id', 'date', 'class_section_id']);
        });

        // A fee line on a voucher: whose it is, for which head and month.
        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('student_id')->nullable()->after('membership_id')->constrained()->nullOnDelete();
            $table->foreignId('fee_head_id')->nullable()->after('student_id')->constrained()->nullOnDelete();
            $table->date('fee_period')->nullable()->after('fee_head_id');

            $table->index(['student_id', 'fee_head_id', 'fee_period']);
        });

        Schema::table('roles', function (Blueprint $table) {
            $table->boolean('own_classes_only')->default(false)->after('permissions');
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->boolean('school_alerts_enabled')->default(true)->after('service_reminders_enabled');
            $table->unsignedTinyInteger('fee_due_day')->default(10)->after('school_alerts_enabled');
            $table->decimal('fee_late_fine', 10, 2)->default(0)->after('fee_due_day');
        });
    }

    public function down(): void
    {
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['school_alerts_enabled', 'fee_due_day', 'fee_late_fine']));
        Schema::table('roles', fn (Blueprint $table) => $table->dropColumn('own_classes_only'));
        Schema::table('sale_items', function (Blueprint $table) {
            $table->dropIndex(['student_id', 'fee_head_id', 'fee_period']);
            $table->dropConstrainedForeignId('student_id');
            $table->dropConstrainedForeignId('fee_head_id');
            $table->dropColumn('fee_period');
        });
        Schema::dropIfExists('student_attendances');
        Schema::dropIfExists('fee_charges');
        Schema::dropIfExists('fee_vouchers');
        Schema::dropIfExists('student_fees');
        Schema::dropIfExists('class_fees');
        Schema::dropIfExists('fee_heads');
        Schema::dropIfExists('student_enrollments');
        Schema::dropIfExists('students');
        Schema::dropIfExists('class_section_teacher');
        Schema::dropIfExists('class_sections');
        Schema::dropIfExists('school_classes');
    }
};
