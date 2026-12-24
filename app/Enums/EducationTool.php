<?php

namespace App\Enums;

/**
 * The tools a school, college or academy uses, the ServiceTradeTool pattern:
 * which sub-type gets which is decided in one place,
 * BusinessCategory::educationTools(), and a school that also runs an evening
 * academy (business_addons) gets both lists. A shop asks with
 * Shop::usesTool(), and a screen behind one is routed with the shop.tool
 * middleware (404 without it).
 *
 * Values are shared with the other tool enums in the shop.tool middleware,
 * so no value may repeat across them ('attendance' is staff attendance, a
 * ServiceTradeTool that education shops also use).
 */
enum EducationTool: string
{
    /** Students and their families, classes and sections, enrolment and promotion. */
    case Students = 'students';
    /** Fee heads, class fees, concessions, monthly fee vouchers, collection and defaulters. */
    case Fees = 'fees';
    /** Daily attendance per class, marked by the teacher, with absence alerts to parents. */
    case StudentAttendance = 'student_attendance';
    /** Subjects, exams, marks, grading, positions and report cards (P2). */
    case Exams = 'exams';
    /** The weekly timetable per section, with teacher clash checks (P2). */
    case Timetable = 'timetable';
    /** Transport routes, each with its monthly fee, and who rides them (P2). */
    case Transport = 'transport';
    /** Academy batches by subject, each with a teacher, a monthly fee and the teacher's fee share (P2). */
    case Batches = 'batches';
    /** The daily homework diary per section, shown to parents on their link and sent on WhatsApp. */
    case Homework = 'homework';
    /** Books and copies, issue and return to students, late fines on the next fee voucher. */
    case Library = 'library';
    /** College only: classes run in semesters, with course registration, GPA, CGPA, transcripts and semester fees. */
    case Semesters = 'semesters';
}
