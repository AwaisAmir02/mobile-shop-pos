<?php

namespace App\Services;

use App\Actions\Admissions;
use App\Actions\ClinicalRecords;
use App\Actions\Doctors;
use App\Actions\Opd;
use App\Models\Admission;
use App\Models\Appointment;
use App\Models\Customer;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\PatientPrescription;
use App\Models\Shop;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A clinic's printouts: the prescription and lab report on its letterhead
 * with the doctor's registration number, the discharge summary, the OPD
 * token slip and an admission's bill. Urdu lines print in Roman Urdu, as
 * the app writes Urdu everywhere: the PDF engine can't join Urdu script.
 */
class HealthPdfService
{
    public function prescription(PatientPrescription $prescription): StreamedResponse
    {
        $prescription->loadMissing('items', 'patient', 'visit');

        return $this->stream('pdf.health.prescription', $prescription->shop_id, $prescription->patient, $prescription->number(), [
            'prescription' => $prescription,
            'doctor' => Doctors::forEmployee($prescription->shop_id, $prescription->employee_id),
            'date' => Carbon::instance($prescription->signed_at ?? $prescription->created_at)->timezone('Asia/Karachi'),
            'amendments' => ClinicalRecords::amendments($prescription),
        ]);
    }

    public function labReport(LabOrder $order): StreamedResponse
    {
        $order->loadMissing('results', 'patient');

        return $this->stream('pdf.health.lab-report', $order->shop_id, $order->patient, $order->number(), [
            'order' => $order,
            'doctor' => Doctors::forEmployee($order->shop_id, $order->employee_id),
            'signer' => $order->signed_by ? User::find($order->signed_by)?->name : null,
            'date' => Carbon::instance($order->signed_at ?? $order->created_at)->timezone('Asia/Karachi'),
            'amendments' => ClinicalRecords::amendments($order),
        ]);
    }

    public function dischargeSummary(Admission $admission): StreamedResponse
    {
        return $this->stream('pdf.health.discharge-summary', $admission->shop_id, $admission->patient, $admission->admission_no.'-summary', [
            'admission' => $admission,
            'doctor' => Doctors::forEmployee($admission->shop_id, $admission->employee_id),
            'date' => Carbon::instance($admission->discharged_at ?? now())->timezone('Asia/Karachi'),
            'amendments' => ClinicalRecords::amendments($admission),
        ]);
    }

    public function admissionBill(Admission $admission): StreamedResponse
    {
        $bill = Admissions::runningBill($admission);

        return $this->stream('pdf.health.admission-bill', $admission->shop_id, $admission->patient, $admission->admission_no.'-bill', [
            'admission' => $admission,
            'bill' => $bill,
            'pendingRoom' => $admission->isOpen() ? Admissions::roomDays($admission) : [],
            'payer' => Customer::withoutGlobalScopes()->find($admission->customer_id),
            'doctor' => null,
            'date' => now('Asia/Karachi'),
        ]);
    }

    public function token(Appointment $appointment): StreamedResponse
    {
        $label = Opd::tokenLabel($appointment);
        $output = Pdf::loadView('pdf.health.opd-token', [
            'shop' => Shop::findOrFail($appointment->shop_id),
            'appointment' => $appointment,
            'patient' => $appointment->patient_id ? Patient::withoutGlobalScopes()->find($appointment->patient_id) : null,
            'doctor' => Doctors::forEmployee($appointment->shop_id, $appointment->employee_id),
            'label' => $label,
        ])->setPaper([0, 0, 226.77, 340])->output();

        return response()->streamDownload(fn () => print ($output), str($label)->slug().'.pdf');
    }

    protected function stream(string $view, int $shopId, Patient $patient, string $name, array $data): StreamedResponse
    {
        $output = Pdf::loadView($view, $data + ['shop' => Shop::findOrFail($shopId), 'patient' => $patient])->setPaper('a4')->output();

        return response()->streamDownload(fn () => print ($output), $name.'.pdf');
    }
}
