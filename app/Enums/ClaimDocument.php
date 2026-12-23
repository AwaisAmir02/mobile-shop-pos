<?php

namespace App\Enums;

/** A paper a claim usually needs; the claim ticks the ones ready. */
enum ClaimDocument: string
{
    case ItemizedBill = 'itemized_bill';
    case DischargeSummary = 'discharge_summary';
    case Prescription = 'prescription';
    case LabReports = 'lab_reports';
    case IdCopy = 'id_copy';
    case Referral = 'referral';

    public function label(): string
    {
        return match ($this) {
            self::ItemizedBill => 'Itemised bill',
            self::DischargeSummary => 'Discharge summary',
            self::Prescription => 'Prescription',
            self::LabReports => 'Lab reports',
            self::IdCopy => 'CNIC / card copy',
            self::Referral => 'Referral or authorisation letter',
        };
    }
}
