<?php

namespace App\Actions;

use App\Enums\AppointmentStatus;
use App\Models\Appointment;
use App\Models\Patient;
use Illuminate\Validation\ValidationException;

/**
 * The OPD: doctor appointments and walk-in tokens, one design whether the
 * clinic has one doctor or twenty. A booking is an Appointment (the shared
 * clash check, the online booking page and the waitlist come with it) that
 * names the patient; its one service is the consultation at the doctor's
 * fee. Walk-in tokens count per doctor per day, because each doctor has
 * their own queue at the door.
 */
class Opd
{
    /** How long one consultation holds a doctor's time. */
    public const SLOT_MINUTES = 15;

    public const CONSULTATION = 'Consultation';

    public const EMERGENCY = 'Emergency consultation';

    /** Books a time with a doctor, or (no time) gives the next walk-in token for that doctor today. */
    public static function book(Patient $patient, int $doctorEmployeeId, string $date, ?string $time, ?string $notes, ?int $userId): Appointment
    {
        $doctor = Doctors::forEmployee($patient->shop_id, $doctorEmployeeId);

        if ($doctor === null || ! $doctor->is_active) {
            throw ValidationException::withMessages(['doctor' => 'Choose one of your doctors.']);
        }

        return Appointments::book([
            'customer_id' => $patient->customer_id,
            'patient_id' => $patient->id,
            'employee_id' => $doctorEmployeeId,
            'date' => $date,
            'time' => $time,
            'walk_in' => $time === null || $time === '',
            'queue_per_staff' => true,
            'notes' => $notes,
        ], [[
            'name' => self::CONSULTATION,
            'price' => (string) (float) $doctor->consultation_fee,
            'duration_minutes' => self::SLOT_MINUTES,
        ]], $patient->shop_id, $userId);
    }

    /** A booked patient arrived: they join the doctor's waiting list. */
    public static function arrived(Appointment $appointment): Appointment
    {
        if ($appointment->status !== AppointmentStatus::Booked) {
            throw ValidationException::withMessages(['appointment' => 'Only a booked appointment can be marked arrived.']);
        }

        return Appointments::move($appointment, AppointmentStatus::Waiting);
    }

    /** "Token 7" for a walk-in, the time for a booking. */
    public static function tokenLabel(Appointment $appointment): string
    {
        return $appointment->walk_in
            ? 'Token '.$appointment->queue_number
            : (string) $appointment->starts_at?->copy()->timezone('Asia/Karachi')->format('g:i A');
    }
}
