<?php

namespace App\Actions;

use App\Enums\AttendanceStatus;
use App\Enums\EducationTool;
use App\Enums\ExamStatus;
use App\Enums\FeatureKey;
use App\Models\Exam;
use App\Enums\SaleStatus;
use App\Enums\StudentStatus;
use App\Models\FeeVoucher;
use App\Models\Shop;
use App\Models\StudentAttendance;
use App\Services\WhatsApp\CustomerNotifications;
use Illuminate\Support\Collection;
use Throwable;

/**
 * Automatic WhatsApp messages to parents (Education group), sent once each by
 * school:alerts through the school's own WhatsApp Business number:
 *
 * - a child marked absent today (absence_alert),
 * - a new fee voucher, issued in the last 3 days (fee_voucher),
 * - a fee voucher due in the next 2 days and still unpaid (fee_voucher again,
 *   as the reminder);
 * - each child's result of an exam published in the last 14 days
 *   (exam_result), only for schools whose plan has Automatic exam results;
 *   others send them with the Send results button (Exams::sendResults).
 *
 * The ServiceReminders pattern: only for schools with Customer Messages on and
 * connected, whose sub-type uses the tool, and that haven't switched school
 * alerts off (shops.school_alerts_enabled). Each is marked before sending, so
 * a failure is logged in Customer Messages and never retried in a loop; the
 * screens keep a link to send it by hand on WhatsApp at any time. Outside
 * WhatsApp's 24-hour window the approved template is used, which needs Meta's
 * approval first.
 */
class SchoolAlerts
{
    public const NOTICE_DAYS = 3;

    public const REMIND_DAYS_BEFORE = 2;

    /** Results of an exam published longer ago than this aren't sent automatically (a feature turned on later). */
    public const RESULT_DAYS = 14;

    /** @return array{absences: int, vouchers: int, reminders: int, results: int} sent */
    public static function sendDue(CustomerNotifications $notifications, int $limit = 300): array
    {
        $sent = ['absences' => 0, 'vouchers' => 0, 'reminders' => 0, 'results' => 0];

        foreach (self::dueAbsences($limit) as $absence) {
            $absence->forceFill(['alerted_at' => now()])->save();
            $sent['absences'] += self::attempt(fn () => $notifications->absenceAlert($absence));
        }

        foreach (self::dueVoucherNotices($limit) as $voucher) {
            $voucher->forceFill(['notified_at' => now()])->save();
            $sent['vouchers'] += self::attempt(fn () => $notifications->feeVoucher($voucher));
        }

        foreach (self::dueReminders($limit) as $voucher) {
            $voucher->forceFill(['due_reminded_at' => now()])->save();
            $sent['reminders'] += self::attempt(fn () => $notifications->feeVoucher($voucher));
        }

        foreach (self::dueResultExams() as $exam) {
            $sent['results'] += Exams::sendResults($exam, $notifications, $limit)['sent'];
        }

        return $sent;
    }

    /** @return Collection<int, StudentAttendance> today's absences, not yet alerted */
    public static function dueAbsences(int $limit = 300): Collection
    {
        return StudentAttendance::withoutGlobalScopes()
            ->with('student')
            ->whereIn('shop_id', self::shopIds(EducationTool::StudentAttendance))
            ->where('status', AttendanceStatus::Absent->value)
            ->whereNull('alerted_at')
            ->whereDate('date', now('Asia/Karachi')->toDateString())
            ->whereHas('student', fn ($q) => $q->withoutGlobalScopes()->where('status', StudentStatus::Active->value))
            ->orderBy('id')
            ->limit($limit)
            ->get();
    }

    /** @return Collection<int, FeeVoucher> new vouchers not yet sent to the family */
    public static function dueVoucherNotices(int $limit = 300): Collection
    {
        return self::standing(FeeVoucher::withoutGlobalScopes()
            ->whereIn('shop_id', self::shopIds(EducationTool::Fees))
            ->whereNull('notified_at')
            ->where('issued_on', '>=', now('Asia/Karachi')->subDays(self::NOTICE_DAYS)->toDateString())
            ->orderBy('id')
            ->limit($limit)
            ->get());
    }

    /** @return Collection<int, FeeVoucher> unpaid vouchers due soon, not yet reminded */
    public static function dueReminders(int $limit = 300): Collection
    {
        $today = now('Asia/Karachi');

        return self::standing(FeeVoucher::withoutGlobalScopes()
            ->whereIn('shop_id', self::shopIds(EducationTool::Fees))
            ->whereNull('due_reminded_at')
            ->whereBetween('due_on', [$today->toDateString(), $today->copy()->addDays(self::REMIND_DAYS_BEFORE)->toDateString()])
            // The notice itself went out today: no reminder on the same day.
            ->where(fn ($q) => $q->whereNull('notified_at')->orWhere('notified_at', '<', $today->copy()->startOfDay()->utc()))
            ->orderBy('due_on')
            ->limit($limit)
            ->get());
    }

    /** @return Collection<int, Exam> published lately, at schools whose plan sends results automatically */
    public static function dueResultExams(): Collection
    {
        return Exam::withoutGlobalScopes()
            ->whereIn('shop_id', self::shopIds(EducationTool::Exams, FeatureKey::ResultAlerts))
            ->where('status', ExamStatus::Published->value)
            ->where('published_at', '>=', now()->subDays(self::RESULT_DAYS))
            ->orderBy('published_at')
            ->get();
    }

    /** @return list<int> */
    protected static function shopIds(EducationTool $tool, ?FeatureKey $feature = null): array
    {
        return Shop::query()
            ->where('whatsapp_messaging_enabled', true)
            ->where('school_alerts_enabled', true)
            ->when($feature !== null, fn ($q) => $q->where($feature->column(), true))
            ->whereNotNull('business_category')
            ->get(['id', 'business_category', 'business_addons'])
            ->filter(fn (Shop $shop) => $shop->usesTool($tool))
            ->pluck('id')
            ->all();
    }

    /** Leaves out cancelled vouchers and those already paid. */
    protected static function standing(Collection $vouchers): Collection
    {
        return $vouchers->load(['sale' => fn ($q) => $q->withoutGlobalScopes()])
            ->filter(fn (FeeVoucher $v) => $v->sale?->status !== SaleStatus::Cancelled && $v->amountDue() > 0)
            ->values();
    }

    protected static function attempt(callable $send): int
    {
        try {
            $notification = $send();

            return $notification->status === \App\Enums\NotificationStatus::Sent ? 1 : 0;
        } catch (Throwable $e) {
            report($e);

            return 0;
        }
    }
}
