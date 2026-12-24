<?php

namespace App\Enums;

enum NotificationType: string
{
    case OrderUpdate = 'order_update';
    case RepairReady = 'repair_ready';
    case PaymentReminder = 'payment_reminder';
    case RestockAlert = 'restock_alert';
    case ReviewRequest = 'review_request';
    /** One message to many customers (App\Actions\Broadcasts), only inside WhatsApp's 24-hour window. */
    case Broadcast = 'broadcast';
    /** Services P2, automatic: a booking coming up, a membership ending, a unit due for service. */
    case AppointmentReminder = 'appointment_reminder';
    case RenewalReminder = 'membership_renewal';
    case ServiceDue = 'service_due';
    /** A full time on the booking page freed up for someone on its waitlist. */
    case WaitlistOpening = 'waitlist_opening';
    /** Education group, automatic: a child marked absent, a new fee voucher or one due soon. */
    case AbsenceAlert = 'absence_alert';
    case FeeVoucher = 'fee_voucher';
    /** Education P2: a child's exam result, on publish (plans with the feature) or by the Send results button. */
    case ExamResult = 'exam_result';
    /** A child's homework diary for the day, by the Send to parents button. */
    case HomeworkDiary = 'homework_diary';

    /** Courier group: a parcel's receiver told where it is, or sent the code the rider asks for. */
    case ParcelUpdate = 'parcel_update';

    /** Health group, automatic: a patient's appointment coming up, or a report ready on their link. Never what it is about. */
    case PatientReminder = 'patient_reminder';
    case RecordReady = 'record_ready';
    /** An online or social order the shop asks the buyer to confirm before it ships (App\Actions\OrderConfirmations). */
    case OrderConfirmation = 'order_confirm';

    /** The WhatsApp feature a shop needs on to send this. Order updates are part of ordering. */
    public function feature(): FeatureKey
    {
        return $this === self::OrderUpdate ? FeatureKey::WhatsAppOrdering : FeatureKey::WhatsAppMessaging;
    }

    public function pausesAtMessageLimit(): bool
    {
        return in_array($this, [self::ParcelUpdate, self::PaymentReminder, self::RestockAlert, self::ReviewRequest, self::Broadcast, self::AppointmentReminder,
            self::RenewalReminder, self::ServiceDue, self::WaitlistOpening, self::AbsenceAlert, self::FeeVoucher, self::ExamResult, self::HomeworkDiary,
            self::PatientReminder, self::RecordReady, self::OrderConfirmation], true);
    }

    public function label(): string
    {
        return match ($this) {
            self::OrderUpdate => 'Order update',
            self::RepairReady => 'Repair ready',
            self::PaymentReminder => 'Payment reminder',
            self::RestockAlert => 'Back in stock',
            self::ReviewRequest => 'Review request',
            self::Broadcast => 'Broadcast',
            self::AppointmentReminder => 'Appointment reminder',
            self::RenewalReminder => 'Renewal reminder',
            self::ServiceDue => 'Service due',
            self::WaitlistOpening => 'Waitlist place',
            self::AbsenceAlert => 'Absence alert',
            self::FeeVoucher => 'Fee voucher',
            self::ExamResult => 'Exam result',
            self::HomeworkDiary => 'Homework diary',
            self::ParcelUpdate => 'Parcel update',
            self::PatientReminder => 'Patient reminder',
            self::RecordReady => 'Record ready',
            self::OrderConfirmation => 'Order confirmation',
        };
    }
}
