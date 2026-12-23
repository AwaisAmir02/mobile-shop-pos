<?php

namespace App\Enums;

use App\Models\Admission;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\PatientPrescription;
use App\Models\Shop;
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
            self::Setting => 'Access setting',
        };
    }
}
