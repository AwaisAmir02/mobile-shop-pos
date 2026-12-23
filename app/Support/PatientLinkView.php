<?php

namespace App\Support;

use App\Enums\ClinicalStatus;
use App\Enums\HealthTool;
use App\Enums\LabOrderStatus;
use App\Models\Admission;
use App\Models\Customer;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\PatientPrescription;
use App\Models\Shop;
use App\Models\Visit;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The patients part of a payer's link (/k/…): one row per patient on the
 * account, each behind its own code (PatientAccess). Before the code, a row
 * shows the patient's first name and where the code goes, nothing else. After
 * it, the patient's signed prescriptions and reports, never one from a visit
 * or admission marked "don't make available online", and never the notes.
 *
 * Null for every shop that isn't a clinic or hospital with the results link
 * on its plan, and for a payer with no patients, so their page is unchanged.
 */
class PatientLinkView
{
    public const RECORDS = 10;

    /** @return array{patients: Collection<int, array{patient: Patient, granted: bool, available: bool, phone: ?string, prescriptions: Collection, reports: Collection}>}|null */
    public static function section(Customer $payer, Shop $shop): ?array
    {
        if (! $shop->isHealth() || ! $shop->usesTool(HealthTool::ResultsLink)) {
            return null;
        }

        $patients = Patient::withoutGlobalScopes()->where('shop_id', $shop->id)->where('customer_id', $payer->id)->orderBy('id')->get();

        if ($patients->isEmpty()) {
            return null;
        }

        return ['patients' => $patients->map(function (Patient $patient) use ($payer) {
            $patient->setRelation('payer', $payer);
            $granted = PatientAccess::granted($patient);

            return [
                'patient' => $patient,
                'granted' => $granted,
                'available' => PatientAccess::available($patient),
                'phone' => PatientAccess::maskedPhone($patient),
                'prescriptions' => $granted ? self::prescriptions($patient)->limit(self::RECORDS)->get() : collect(),
                'reports' => $granted ? self::reports($patient)->limit(self::RECORDS)->get() : collect(),
            ];
        })];
    }

    /** @return Builder<PatientPrescription> signed, from a visit that may be shown online, newest first */
    public static function prescriptions(Patient $patient): Builder
    {
        return PatientPrescription::withoutGlobalScopes()->with(['employee' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('shop_id', $patient->shop_id)->where('patient_id', $patient->id)
            ->where('status', ClinicalStatus::Signed->value)
            ->whereNotIn('visit_id', self::privateVisits($patient))
            ->orderByDesc('signed_at');
    }

    /** @return Builder<LabOrder> signed, from no visit or admission marked private, newest first */
    public static function reports(Patient $patient): Builder
    {
        return LabOrder::withoutGlobalScopes()
            ->where('shop_id', $patient->shop_id)->where('patient_id', $patient->id)
            ->where('status', LabOrderStatus::Done->value)->whereNotNull('signed_at')
            ->where(fn (Builder $q) => $q->whereNull('visit_id')->orWhereNotIn('visit_id', self::privateVisits($patient)))
            ->where(fn (Builder $q) => $q->whereNull('admission_id')->orWhereNotIn('admission_id', Admission::withoutGlobalScopes()
                ->where('patient_id', $patient->id)->where('is_private', true)->select('id')))
            ->orderByDesc('signed_at');
    }

    protected static function privateVisits(Patient $patient): Builder
    {
        return Visit::withoutGlobalScopes()->where('patient_id', $patient->id)->where('is_private', true)->select('id');
    }
}
