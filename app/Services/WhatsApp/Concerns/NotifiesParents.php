<?php

namespace App\Services\WhatsApp\Concerns;

use App\Actions\Exams;
use App\Actions\Homework;
use App\Enums\NotificationType;
use App\Models\Customer;
use App\Models\CustomerNotification;
use App\Models\ExamResultNotice;
use App\Models\FeeVoucher;
use App\Models\HomeworkEntry;
use App\Models\HomeworkNotice;
use App\Models\Shop;
use App\Models\StudentAttendance;
use App\ReportQueries\ExamResults;
use App\ReportQueries\FeeVoucherRegister;

/**
 * The Education group's messages to parents (CustomerNotifications), each
 * through serviceReminder: plain text inside WhatsApp's 24-hour window, its
 * approved template outside it. The family (the student's customer) is the
 * one messaged; the link is the family's own (/k/), where the details open
 * behind the parent code.
 */
trait NotifiesParents
{
    public function absenceAlert(StudentAttendance $absence): CustomerNotification
    {
        $student = $absence->student()->withoutGlobalScopes()->firstOrFail();
        $date = $absence->date->format('D j M');

        return $this->serviceReminder($student->customer_id, $absence->shop_id, NotificationType::AbsenceAlert, $absence, 'absence_alert',
            fn (Customer $c, Shop $shop) => ['name' => $c->name, 'student' => $student->name, 'shop' => $shop->invoiceDisplayName(), 'date' => $date],
            fn (Customer $c, Shop $shop) => [$c->name, $student->name, $shop->invoiceDisplayName(), $date]);
    }

    /** A child's exam result (Education P2): marks, percentage and position, and the family's link for the report card. */
    public function examResult(ExamResultNotice $notice): CustomerNotification
    {
        $student = $notice->student()->withoutGlobalScopes()->firstOrFail();
        $exam = $notice->exam()->withoutGlobalScopes()->firstOrFail();
        $result = (new ExamResults($exam))->forStudent($student);
        $values = [
            'student' => $student->name,
            'exam' => $exam->name,
            'obtained' => Exams::number($result['obtained']),
            'total' => Exams::number($result['total']),
            'percent' => Exams::number($result['percent']),
            'position' => Exams::positionLabel($result),
        ];

        return $this->serviceReminder($student->customer_id, $notice->shop_id, NotificationType::ExamResult, $notice, 'exam_result',
            fn (Customer $c, Shop $shop) => ['name' => $c->name] + $values + ['link' => $c->ledgerUrl()],
            fn (Customer $c, Shop $shop) => [$c->name, $values['student'], $values['exam'], $values['obtained'], $values['total'], $values['percent'], $values['position'], $c->ledgerUrl()]);
    }

    /** A family's fee voucher: when it is issued, and again as a reminder shortly before it is due. */
    public function feeVoucher(FeeVoucher $voucher): CustomerNotification
    {
        $names = (new FeeVoucherRegister($voucher->shop_id, $voucher->period->format('Y-m')))->studentNames([$voucher->sale_id])[$voucher->sale_id] ?? '';
        $about = $voucher->periodLabel().' fee voucher '.$voucher->number().($names !== '' ? ' for '.$names : '');
        $amount = self::money($voucher->amountDue());
        $due = $voucher->due_on->format('j M Y');

        return $this->serviceReminder($voucher->customer_id, $voucher->shop_id, NotificationType::FeeVoucher, $voucher, 'fee_voucher',
            fn (Customer $c, Shop $shop) => ['name' => $c->name, 'shop' => $shop->invoiceDisplayName(), 'about' => $about, 'amount' => $amount, 'due' => $due, 'link' => $c->ledgerUrl()],
            fn (Customer $c, Shop $shop) => [$c->name, $shop->invoiceDisplayName(), $about, $amount, $due, $c->ledgerUrl()]);
    }

    /** A child's homework diary for a day: the subjects set, and the family's link to read it. */
    public function homeworkDiary(HomeworkNotice $notice): CustomerNotification
    {
        $student = $notice->student()->withoutGlobalScopes()->firstOrFail();
        $entries = HomeworkEntry::withoutGlobalScopes()->with(['subject' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('class_section_id', $notice->class_section_id)->whereDate('set_on', $notice->set_on->toDateString())->orderBy('id')->get()
            ->sortBy(fn (HomeworkEntry $e) => [$e->subject?->sort_order ?? -1, $e->subjectLabel()])->values();
        $values = ['student' => $student->name, 'date' => $notice->set_on->format('D j M'), 'subjects' => Homework::subjectsText($entries)];

        return $this->serviceReminder($student->customer_id, $notice->shop_id, NotificationType::HomeworkDiary, $notice, 'homework_diary',
            fn (Customer $c, Shop $shop) => ['name' => $c->name] + $values + ['link' => $c->ledgerUrl()],
            fn (Customer $c, Shop $shop) => [$c->name, $values['student'], $values['date'], $values['subjects'], $c->ledgerUrl()]);
    }
}
