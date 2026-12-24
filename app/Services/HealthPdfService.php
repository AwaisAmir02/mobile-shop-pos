<?php

namespace App\Services;

use App\Actions\Admissions;
use App\Actions\ClinicalRecords;
use App\Actions\Doctors;
use App\Actions\Opd;
use App\Models\Admission;
use App\Models\Appointment;
use App\Models\BirthRecord;
use App\Models\BloodCrossmatch;
use App\Models\BloodIssue;
use App\Models\Customer;
use App\Models\DeathRecord;
use App\Models\LabOrder;
use App\Models\MedicoLegalCase;
use App\Models\Patient;
use App\Models\PatientPrescription;
use App\Models\Shop;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A clinic's printouts: the prescription and lab report on its letterhead
 * with the doctor's registration number, the discharge summary, the birth
 * slip and death certificate, the OPD token slip and an admission's bill. Urdu lines print in Roman Urdu, as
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

    /** The birth notification the family takes to the union council or NADRA, on the hospital's letterhead. */
    public function birthSlip(BirthRecord $record): StreamedResponse
    {
        $record->loadMissing('mother', 'admission');

        return $this->stream('pdf.health.birth-slip', $record->shop_id, $record->mother, $record->record_no, [
            'record' => $record,
            'doctor' => Doctors::forEmployee($record->shop_id, $record->employee_id),
            'date' => Carbon::instance($record->born_at)->timezone('Asia/Karachi'),
            'amendments' => ClinicalRecords::amendments($record),
        ]);
    }

    public function deathCertificate(DeathRecord $record): StreamedResponse
    {
        $record->loadMissing('patient', 'admission', 'arrival');

        return $this->stream('pdf.health.death-certificate', $record->shop_id, $record->patient, $record->record_no, [
            'record' => $record,
            'doctor' => Doctors::forEmployee($record->shop_id, $record->employee_id),
            'date' => Carbon::instance($record->died_at)->timezone('Asia/Karachi'),
            'amendments' => ClinicalRecords::amendments($record),
        ]);
    }

    /** The slip that goes with a bag of blood to the bedside: what was matched, who signed it out, and the checks there. */
    public function bloodIssue(BloodIssue $issue): StreamedResponse
    {
        $issue->loadMissing('unit', 'patient', 'user', 'releasedBy', 'request.admission');
        $request = $issue->request;

        return $this->stream('pdf.health.blood-issue', $issue->shop_id, $issue->patient, $issue->unit->unit_no, [
            'issue' => $issue,
            'unit' => $issue->unit,
            'request' => $request,
            'match' => BloodCrossmatch::withoutGlobalScopes()->where('blood_request_id', $request->id)->where('blood_unit_id', $issue->blood_unit_id)->latest('id')->first(),
            'doctor' => Doctors::forEmployee($issue->shop_id, $request->employee_id),
            'date' => Carbon::instance($issue->issued_at)->timezone('Asia/Karachi'),
        ]);
    }

    /** The medico-legal report: the police's copy of the MLC register entry. */
    public function mlcReport(MedicoLegalCase $record): StreamedResponse
    {
        $record->loadMissing('patient', 'admission', 'arrival');

        return $this->stream('pdf.health.mlc-report', $record->shop_id, $record->patient, $record->mlc_no, [
            'record' => $record,
            'doctor' => Doctors::forEmployee($record->shop_id, $record->employee_id),
            'date' => Carbon::instance($record->reported_at)->timezone('Asia/Karachi'),
            'amendments' => ClinicalRecords::amendments($record),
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
