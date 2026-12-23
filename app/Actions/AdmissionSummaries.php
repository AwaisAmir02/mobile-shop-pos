<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Models\Admission;
use App\Models\User;
use App\Support\AuditTrail;
use Illuminate\Validation\ValidationException;

/**
 * The discharge summary: final diagnosis, course in hospital, procedures
 * done, medicines and advice on discharge, follow-up. Written by the
 * attending doctor, signed once (then printed and shared), amended after
 * that like every other signed record.
 */
class AdmissionSummaries
{
    public static function save(Admission $admission, array $fields, User $user): Admission
    {
        if ($admission->summarySigned()) {
            throw ValidationException::withMessages(['summary' => 'The summary is signed: correct it with an amendment.']);
        }

        $data = [];

        foreach (Admission::SUMMARY_FIELDS as $field) {
            if (array_key_exists($field, $fields)) {
                $value = trim((string) $fields[$field]);
                $data[$field] = $value === '' ? null : ($field === 'follow_up_on' ? $value : mb_substr($value, 0, 4000));
            }
        }

        $admission->forceFill($data);
        $changed = array_keys($admission->getDirty());
        $admission->save();

        if ($changed !== []) {
            AuditTrail::record($admission, AccessAction::Updated, mb_substr('Summary: '.implode(', ', $changed), 0, 150), $user);
        }

        return $admission;
    }

    public static function sign(Admission $admission, User $user): void
    {
        if ($admission->final_diagnosis === null && $admission->course === null) {
            throw ValidationException::withMessages(['summary' => 'Write the final diagnosis or the course in hospital before signing.']);
        }

        ClinicalRecords::sign($admission, $user, [], 'summary_signed_at', 'summary_signed_by');
    }
}
