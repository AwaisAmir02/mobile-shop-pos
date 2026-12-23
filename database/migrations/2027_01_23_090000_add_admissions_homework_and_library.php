<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Schools, colleges and academies: the parents' online admission form (an
 * enquiry like any other, with the child's details), the daily homework
 * diary per section, and the library (books, copies, loans, late fines that
 * go on the family's next fee voucher).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->boolean('admission_form_enabled')->default(false);
            $table->string('admission_token', 40)->nullable()->unique();
            // Loan days, books per student and the late fine (App\Support\LibraryRules).
            $table->json('library_settings')->nullable();
        });

        // A school's admission enquiry: the child it is for, filled in by the parent or the front desk.
        Schema::table('enquiries', function (Blueprint $table) {
            $table->string('student_name', 120)->nullable()->after('interest');
            $table->date('student_dob')->nullable()->after('student_name');
            $table->string('student_gender', 10)->nullable()->after('student_dob');
            $table->foreignId('school_class_id')->nullable()->after('student_gender')->constrained('school_classes')->nullOnDelete();
        });

        Schema::create('homework_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('class_section_id')->constrained('class_sections')->cascadeOnDelete();
            $table->foreignId('subject_id')->nullable()->constrained()->nullOnDelete();
            $table->date('set_on');
            $table->date('due_on')->nullable();
            $table->string('work', 1000);
            $table->string('note', 500)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            // When the day's diary was sent to the section's parents with this entry on it.
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->index(['shop_id', 'class_section_id', 'set_on']);
        });

        // One message per child per diary day, made before it is sent (the ExamResultNotice pattern).
        Schema::create('homework_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('class_section_id')->constrained('class_sections')->cascadeOnDelete();
            $table->date('set_on');
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['student_id', 'class_section_id', 'set_on'], 'homework_notices_student_day_unique');
        });

        Schema::create('library_books', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('title', 200);
            $table->string('author', 150)->nullable();
            $table->string('isbn', 20)->nullable();
            $table->string('publisher', 150)->nullable();
            $table->string('category', 60)->nullable();
            $table->string('shelf', 40)->nullable();
            // Charged to the family when a copy is lost (optional).
            $table->decimal('replacement_price', 10, 2)->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index(['shop_id', 'title']);
        });

        Schema::create('library_copies', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('library_book_id')->constrained('library_books')->cascadeOnDelete();
            // The number written or stuck on the book; the shop's own running count.
            $table->unsignedInteger('accession_no');
            $table->string('status', 12)->default('available');
            $table->string('note', 255)->nullable();
            $table->timestamps();

            $table->unique(['shop_id', 'accession_no']);
            $table->index(['library_book_id', 'status']);
        });

        Schema::create('library_loans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('library_copy_id')->constrained('library_copies')->cascadeOnDelete();
            $table->foreignId('library_book_id')->constrained('library_books')->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->date('issued_on');
            $table->date('due_on');
            $table->date('returned_on')->nullable();
            $table->string('status', 12)->default('issued');
            $table->unsignedSmallInteger('renewals')->default(0);
            // Fixed when it comes back (or is lost): the days late it was charged for and the fine.
            $table->unsignedSmallInteger('late_days')->default(0);
            $table->decimal('fine_amount', 10, 2)->default(0);
            $table->decimal('lost_charge', 10, 2)->default(0);
            // The fee charges waiting for (or on) the family's voucher.
            $table->foreignId('fine_charge_id')->nullable()->constrained('fee_charges')->nullOnDelete();
            $table->foreignId('lost_charge_id')->nullable()->constrained('fee_charges')->nullOnDelete();
            $table->foreignId('issued_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('returned_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status', 'due_on']);
            $table->index(['student_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('library_loans');
        Schema::dropIfExists('library_copies');
        Schema::dropIfExists('library_books');
        Schema::dropIfExists('homework_notices');
        Schema::dropIfExists('homework_entries');

        Schema::table('enquiries', function (Blueprint $table) {
            $table->dropConstrainedForeignId('school_class_id');
            $table->dropColumn(['student_name', 'student_dob', 'student_gender']);
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->dropUnique(['admission_token']);
            $table->dropColumn(['admission_form_enabled', 'admission_token', 'library_settings']);
        });
    }
};
