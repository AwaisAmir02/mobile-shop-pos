<?php

namespace App\Enums;

use App\Models\Admission;
use App\Models\BirthRecord;
use App\Models\BloodDonation;
use App\Models\BloodDonor;
use App\Models\BloodIssue;
use App\Models\BloodRequest;
use App\Models\DeathRecord;
use App\Models\EmergencyArrival;
use App\Models\InpatientNote;
use App\Models\InpatientVital;
use App\Models\LabOrder;
use App\Models\MedicationDose;
use App\Models\MedicationOrder;
use App\Models\MedicoLegalCase;
use App\Models\Patient;
use App\Models\PatientPrescription;
use App\Models\Shop;
use App\Models\TransfusionReaction;
use App\Models\Visit;

/**
 * The kinds of record the access log covers (App\Support\AuditTrail), stored
 * by value so a renamed class never orphans a trail. Another group's records
 * join by adding a case here and implementing App\Contracts\Auditable.
 */
enum AuditSubject: string
{
    case Patient = 'patient';
    case Visit = 'visit';
    case Prescription = 'prescription';
    case LabOrder = 'lab_order';
    case Admission = 'admission';
    case MedicationOrder = 'medication_order';
    case MedicationDose = 'medication_dose';
    case InpatientVital = 'inpatient_vital';
    case InpatientNote = 'inpatient_note';
    case EmergencyArrival = 'emergency_arrival';
    case MedicoLegalCase = 'medico_legal_case';
    case BirthRecord = 'birth_record';
    case DeathRecord = 'death_record';
    case BloodDonor = 'blood_donor';
    case BloodDonation = 'blood_donation';
    case BloodRequest = 'blood_request';
    case BloodIssue = 'blood_issue';
    case TransfusionReaction = 'transfusion_reaction';
    /** A shop-wide switch about who may see the records (the owner's clinical access). */
    case Setting = 'setting';

    /** @return class-string<\Illuminate\Database\Eloquent\Model> */
    public function modelClass(): string
    {
        return match ($this) {
            self::Patient => Patient::class,
            self::Visit => Visit::class,
            self::Prescription => PatientPrescription::class,
            self::LabOrder => LabOrder::class,
            self::Admission => Admission::class,
            self::MedicationOrder => MedicationOrder::class,
            self::MedicationDose => MedicationDose::class,
            self::InpatientVital => InpatientVital::class,
            self::InpatientNote => InpatientNote::class,
            self::EmergencyArrival => EmergencyArrival::class,
            self::MedicoLegalCase => MedicoLegalCase::class,
            self::BirthRecord => BirthRecord::class,
            self::DeathRecord => DeathRecord::class,
            self::BloodDonor => BloodDonor::class,
            self::BloodDonation => BloodDonation::class,
            self::BloodRequest => BloodRequest::class,
            self::BloodIssue => BloodIssue::class,
            self::TransfusionReaction => TransfusionReaction::class,
            self::Setting => Shop::class,
        };
    }

    public function label(): string
    {
        return match ($this) {
            self::Patient => 'Patient record',
            self::Visit => 'Visit note',
            self::Prescription => 'Prescription',
            self::LabOrder => 'Lab test',
            self::Admission => 'Admission',
            self::MedicationOrder => 'Medicine order',
            self::MedicationDose => 'Medicine dose',
            self::InpatientVital => 'Vitals',
            self::InpatientNote => 'Chart note',
            self::EmergencyArrival => 'Emergency arrival',
            self::MedicoLegalCase => 'Medico-legal case',
            self::BirthRecord => 'Birth record',
            self::DeathRecord => 'Death record',
            self::BloodDonor => 'Blood donor',
            self::BloodDonation => 'Blood donation',
            self::BloodRequest => 'Blood request',
            self::BloodIssue => 'Blood issued',
            self::TransfusionReaction => 'Transfusion reaction',
            self::Setting => 'Access setting',
        };
    }
}
