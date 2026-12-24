<?php

namespace App\Http\Controllers;

use App\Contracts\Auditable;
use App\Enums\AccessAction;
use App\Enums\HealthTool;
use App\Enums\ShopScreen;
use App\Models\Admission;
use App\Models\Appointment;
use App\Models\BirthRecord;
use App\Models\BloodIssue;
use App\Models\DeathRecord;
use App\Models\LabOrder;
use App\Models\MedicoLegalCase;
use App\Models\Patient;
use App\Models\PatientPrescription;
use App\Services\HealthPdfService;
use App\Support\AuditTrail;
use App\Support\PatientScope;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * The Health printouts. The token slip and an admission's bill are the
 * front desk's; a prescription, a lab report and a discharge summary are
 * clinical records: the clinical permission, the doctor's own-patients
 * limit, and a line in the patient's access log for every print.
 */
class HealthPrintController extends Controller
{
    public const KINDS = ['token', 'prescription', 'lab', 'discharge', 'bill', 'birth', 'death', 'mlc', 'blood'];

    public function __invoke(Request $request, string $kind, int $id, HealthPdfService $pdf): StreamedResponse
    {
        return match ($kind) {
            'token' => $pdf->token(Appointment::findOrFail($id)),
            'bill' => $pdf->admissionBill(Admission::findOrFail($id)),
            'prescription' => $pdf->prescription($this->clinical($request, PatientPrescription::findOrFail($id))),
            'lab' => $pdf->labReport($this->clinical($request, LabOrder::findOrFail($id))),
            'discharge' => $pdf->dischargeSummary($this->clinical($request, Admission::findOrFail($id))),
            'birth' => $pdf->birthSlip($this->clinical($request, $this->register($request, BirthRecord::findOrFail($id)), 'mother_patient_id')),
            'death' => $pdf->deathCertificate($this->clinical($request, $this->register($request, DeathRecord::findOrFail($id)))),
            'blood' => $pdf->bloodIssue($this->clinical($request, $this->register($request, BloodIssue::findOrFail($id), HealthTool::BloodBank))),
            'mlc' => $pdf->mlcReport($this->clinical($request, $this->register($request, MedicoLegalCase::findOrFail($id), HealthTool::Emergency))),
        };
    }

    /** The registers are their own tools on the plan: births and deaths, the ER's medico-legal register, the blood bank. */
    protected function register(Request $request, Model $record, HealthTool $tool = HealthTool::BirthsDeaths): Model
    {
        abort_unless($request->user()->shop->usesTool($tool), 404);

        return $record;
    }

    /**
     * @template T of Model&Auditable
     *
     * @param  T  $record
     * @return T
     */
    protected function clinical(Request $request, Model&Auditable $record, string $patientColumn = 'patient_id'): Model&Auditable
    {
        $user = $request->user();
        abort_unless($user->hasAccessTo(ShopScreen::HealthClinical), 403);
        abort_unless(PatientScope::allows($user, Patient::findOrFail($record->getAttribute($patientColumn))), 404);
        AuditTrail::record($record, AccessAction::Printed, null, $user);

        return $record;
    }
}
