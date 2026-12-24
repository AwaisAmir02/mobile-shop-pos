<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Semesters for a college (EducationTool::Semesters): a class taught in
 * semesters, course codes and credit hours on subjects, the shop's grade
 * point table, each student's registered courses with their grades, and
 * semester fees (fee heads per semester or per credit hour, a voucher's
 * semester). Every existing class stays annual and every fee head as it is.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_classes', function (Blueprint $table) {
            $table->string('academic_mode', 12)->default('annual')->after('grading_scale_id');
        });

        Schema::table('subjects', function (Blueprint $table) {
            $table->string('code', 20)->nullable()->after('name');
            $table->decimal('credit_hours', 3, 1)->nullable()->after('pass_percent');
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->json('gpa_bands')->nullable();
        });

        Schema::table('fee_heads', function (Blueprint $table) {
            $table->boolean('per_credit_hour')->default(false)->after('months');
        });

        Schema::create('semesters', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            $table->date('starts_on');
            $table->date('ends_on');
            $table->string('status', 12)->default('open');
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
            $table->unique(['shop_id', 'name']);
            $table->index(['shop_id', 'starts_on']);
        });

        Schema::create('course_registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('semester_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->decimal('credit_hours', 3, 1);
            $table->boolean('is_repeat')->default(false);
            $table->string('status', 12)->default('registered');
            $table->decimal('marks', 5, 2)->nullable();
            $table->string('grade', 10)->nullable();
            $table->decimal('grade_points', 3, 2)->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();
            $table->unique(['semester_id', 'student_id', 'subject_id']);
            $table->index(['student_id', 'subject_id']);
        });

        Schema::table('fee_vouchers', function (Blueprint $table) {
            $table->foreignId('semester_id')->nullable()->after('period')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('fee_vouchers', function (Blueprint $table) {
            $table->dropConstrainedForeignId('semester_id');
        });
        Schema::dropIfExists('course_registrations');
        Schema::dropIfExists('semesters');
        Schema::table('fee_heads', fn (Blueprint $table) => $table->dropColumn('per_credit_hour'));
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn('gpa_bands'));
        Schema::table('subjects', fn (Blueprint $table) => $table->dropColumn(['code', 'credit_hours']));
        Schema::table('school_classes', fn (Blueprint $table) => $table->dropColumn('academic_mode'));
    }
};
