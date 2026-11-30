<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Education group P2: subjects and who teaches them in each section, grading
 * scales, exams with their papers and marks, the weekly timetable, transport
 * routes, academy batches with the teacher's fee share (and its payroll
 * locks), certificates, and students on the fingerprint device or QR card.
 * Every new column on an existing table is blank or defaulted, so existing
 * rows read as before.
 *
 * Still no B-Form / CNIC. A student's home address is kept encrypted, for
 * transport and the ID card only. Fingerprints stay on the device: only the
 * guardian's consent (who and when) is kept here.
 *
 * The "result_alerts" plan feature (results sent automatically on publish)
 * starts on for the Premium and Commerce plans, the couriers migration's
 * pattern; every other plan gets it off.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            // The pass mark for its papers, as a percentage of the paper's marks.
            $table->decimal('pass_percent', 5, 2)->default(33);
            $table->unsignedSmallInteger('sort_order')->default(0);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        // Who teaches each subject in each section: timetable, marks entry and fee share all ask this.
        Schema::create('section_subjects', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('class_section_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            // The teacher's share of this section's tuition collected (only when the school counts tuition).
            $table->decimal('share_percent', 5, 2)->default(0);
            $table->timestamps();

            $table->unique(['class_section_id', 'subject_id']);
            $table->index('employee_id');
        });

        Schema::create('grading_scales', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 60);
            // [{min: 80, grade: "A+", remark: "Excellent"}, ...], highest first.
            $table->json('bands');
            $table->boolean('is_default')->default(false);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::table('school_classes', function (Blueprint $table) {
            $table->foreignId('grading_scale_id')->nullable()->after('sort_order')->constrained()->nullOnDelete();
        });

        Schema::create('batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->foreignId('subject_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->decimal('monthly_fee', 12, 2)->default(0);
            // The teacher's share of this batch's fees collected.
            $table->decimal('share_percent', 5, 2)->default(0);
            // ISO weekdays it meets (1 = Monday) and its time, for the teacher clash check.
            $table->json('days')->nullable();
            $table->time('starts_at')->nullable();
            $table->time('ends_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('batch_students', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('batch_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->date('joined_on');
            $table->date('left_on')->nullable();
            $table->timestamps();

            $table->unique(['batch_id', 'student_id']);
            $table->index('student_id');
        });

        Schema::create('exams', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->date('held_on')->nullable();
            $table->string('status', 10)->default('draft');
            $table->timestamp('published_at')->nullable();
            $table->foreignId('published_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'status']);
        });

        // One paper of an exam: a subject for a whole class, or a batch's test.
        Schema::create('exam_papers', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('school_class_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('batch_id')->nullable()->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->restrictOnDelete();
            $table->decimal('max_marks', 6, 2);
            $table->decimal('pass_marks', 6, 2);
            $table->timestamps();

            $table->unique(['exam_id', 'school_class_id', 'subject_id']);
            $table->unique(['exam_id', 'batch_id']);
        });

        Schema::create('exam_marks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_paper_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->decimal('marks', 6, 2)->nullable();
            $table->boolean('absent')->default(false);
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['exam_paper_id', 'student_id']);
            $table->index('student_id');
        });

        // A student's result sent to the family (once each, automatic or by the button).
        Schema::create('exam_result_notices', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('exam_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->timestamp('notified_at')->nullable();
            $table->timestamps();

            $table->unique(['exam_id', 'student_id']);
        });

        Schema::create('timetable_periods', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('schedule', 10)->default('weekday');
            $table->unsignedTinyInteger('number');
            $table->time('starts_at');
            $table->time('ends_at');
            $table->boolean('is_break')->default(false);
            $table->timestamps();

            $table->unique(['shop_id', 'schedule', 'number']);
        });

        Schema::create('timetable_slots', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('class_section_id')->constrained()->cascadeOnDelete();
            // ISO weekday, 1 = Monday ... 6 = Saturday.
            $table->unsignedTinyInteger('weekday');
            $table->foreignId('timetable_period_id')->constrained()->cascadeOnDelete();
            $table->foreignId('subject_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['class_section_id', 'weekday', 'timetable_period_id'], 'timetable_slots_section_day_period_unique');
            $table->index(['shop_id', 'weekday', 'employee_id']);
        });

        Schema::create('transport_routes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->string('name', 80);
            $table->decimal('monthly_fee', 12, 2)->default(0);
            $table->string('vehicle', 60)->nullable();
            $table->string('driver_name', 80)->nullable();
            $table->string('driver_phone', 30)->nullable();
            $table->text('stops')->nullable();
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->unique(['shop_id', 'name']);
        });

        Schema::create('student_certificates', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('student_id')->constrained()->cascadeOnDelete();
            $table->string('kind', 12);
            $table->string('number', 20);
            $table->date('issued_on');
            $table->text('conduct')->nullable();
            // What it said when issued (class, dates), so a reprint matches the original.
            $table->json('details')->nullable();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamps();

            $table->unique(['shop_id', 'number']);
        });

        Schema::create('fee_share_locks', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('employee_id')->constrained()->cascadeOnDelete();
            $table->foreignId('payslip_id')->unique()->constrained()->cascadeOnDelete();
            $table->date('period');
            $table->decimal('computed', 12, 2);
            $table->decimal('adjustment', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::table('students', function (Blueprint $table) {
            // Encrypted (the model casts it): for transport pickup and, if the school chooses, the ID card.
            $table->text('home_address')->nullable()->after('roll_no');
            $table->foreignId('transport_route_id')->nullable()->after('home_address')->constrained()->nullOnDelete();
            $table->string('transport_stop', 80)->nullable()->after('transport_route_id');
            // On the shop's one PIN range with members and staff (BiometricDevices::nextPin).
            $table->unsignedInteger('attendance_pin')->nullable()->after('transport_stop');
            $table->string('badge_token', 40)->nullable()->unique()->after('attendance_pin');
            $table->timestamp('biometric_consent_at')->nullable()->after('badge_token');
            $table->foreignId('biometric_consent_by')->nullable()->after('biometric_consent_at')->constrained('users')->nullOnDelete();
            $table->string('biometric_consent_guardian', 100)->nullable()->after('biometric_consent_by');
            // The ID card: null follows the school's setting.
            $table->boolean('card_show_phone')->nullable()->after('biometric_consent_guardian');
            $table->boolean('card_show_address')->nullable()->after('card_show_phone');

            $table->unique(['shop_id', 'attendance_pin']);
        });

        Schema::table('student_attendances', function (Blueprint $table) {
            // Null = marked by the teacher; device / qr = a punch or card scan.
            $table->string('source', 10)->nullable()->after('status');
        });

        Schema::table('sale_items', function (Blueprint $table) {
            $table->foreignId('batch_id')->nullable()->after('fee_period')->constrained()->nullOnDelete();
        });

        Schema::table('fee_heads', function (Blueprint $table) {
            $table->boolean('teacher_share')->default(false)->after('concession_applies');
            // The one head transport routes bill under (each route sets its own amount).
            $table->boolean('for_transport')->default(false)->after('teacher_share');
        });

        Schema::table('shops', function (Blueprint $table) {
            $table->string('fee_share_basis', 20)->default('after_concessions')->after('fee_late_fine');
            $table->string('fee_share_scope', 20)->default('batches')->after('fee_share_basis');
            $table->boolean('friday_timetable')->default(false)->after('fee_share_scope');
            $table->time('student_late_after')->nullable()->after('friday_timetable');
            $table->boolean('id_card_show_phone')->default(false)->after('student_late_after');
            $table->boolean('id_card_show_address')->default(false)->after('id_card_show_phone');
            $table->boolean('result_alerts_enabled')->default(false)->after('couriers_enabled');
        });

        foreach (DB::table('plans')->whereNotNull('feature_flags')->get(['id', 'feature_flags']) as $plan) {
            $flags = json_decode((string) $plan->feature_flags, true) ?: [];

            if ($flags !== []) {
                DB::table('plans')->where('id', $plan->id)->update(['feature_flags' => json_encode($flags + ['result_alerts' => false])]);
            }
        }

        foreach (DB::table('plans')->whereIn('name', ['Premium', 'Commerce'])->get(['id', 'feature_flags']) as $plan) {
            $flags = json_decode((string) $plan->feature_flags, true) ?: [];
            DB::table('plans')->where('id', $plan->id)->update(['feature_flags' => json_encode(['result_alerts' => true] + $flags)]);
            DB::table('shops')->where('plan_id', $plan->id)->update(['result_alerts_enabled' => true]);
        }
    }

    public function down(): void
    {
        foreach (DB::table('plans')->whereNotNull('feature_flags')->get(['id', 'feature_flags']) as $plan) {
            $flags = json_decode((string) $plan->feature_flags, true) ?: [];
            unset($flags['result_alerts']);
            DB::table('plans')->where('id', $plan->id)->update(['feature_flags' => $flags === [] ? null : json_encode($flags)]);
        }

        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['fee_share_basis', 'fee_share_scope', 'friday_timetable', 'student_late_after', 'id_card_show_phone', 'id_card_show_address', 'result_alerts_enabled']));
        Schema::table('fee_heads', fn (Blueprint $table) => $table->dropColumn(['teacher_share', 'for_transport']));
        Schema::table('sale_items', fn (Blueprint $table) => $table->dropConstrainedForeignId('batch_id'));
        Schema::table('student_attendances', fn (Blueprint $table) => $table->dropColumn('source'));
        Schema::table('students', function (Blueprint $table) {
            $table->dropUnique(['shop_id', 'attendance_pin']);
            $table->dropConstrainedForeignId('transport_route_id');
            $table->dropConstrainedForeignId('biometric_consent_by');
            $table->dropColumn(['home_address', 'transport_stop', 'attendance_pin', 'badge_token', 'biometric_consent_at', 'biometric_consent_guardian', 'card_show_phone', 'card_show_address']);
        });
        Schema::table('school_classes', fn (Blueprint $table) => $table->dropConstrainedForeignId('grading_scale_id'));

        foreach (['fee_share_locks', 'student_certificates', 'transport_routes', 'timetable_slots', 'timetable_periods', 'exam_result_notices', 'exam_marks', 'exam_papers', 'exams', 'batch_students', 'batches', 'grading_scales', 'section_subjects', 'subjects'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
