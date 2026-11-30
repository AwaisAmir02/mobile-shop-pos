<?php

namespace App\Actions;

use App\Enums\CertificateKind;
use App\Enums\StudentStatus;
use App\Models\Customer;
use App\Models\Student;
use App\Models\StudentCertificate;
use App\Support\CustomerDuesStatement;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Leaving and character certificates (Education group P2), printed by
 * StudentCertificatePdfService and numbered per school (LC-0001, CC-0001).
 *
 * - A leaving certificate only for a student marked Left. If their family
 *   still owes fees the school is warned (duesWarning) but not stopped.
 * - A character certificate carries the school's own words on conduct.
 * - No B-Form or CNIC number, ever.
 *
 * What a certificate says (class, dates) is kept on it when issued, so a
 * reprint matches the original even after the student's record changes or
 * is erased.
 */
class StudentCertificates
{
    public static function issue(Student $student, CertificateKind $kind, string $issuedOn, ?string $conduct, ?int $userId): StudentCertificate
    {
        if ($kind === CertificateKind::Leaving && $student->status !== StudentStatus::Left) {
            throw ValidationException::withMessages(['certificate' => 'Mark the student as left first. A leaving certificate is for a student who has left.']);
        }

        if ($student->erased_at !== null) {
            throw ValidationException::withMessages(['certificate' => 'This student\'s details were erased, so there is nothing to certify.']);
        }

        $conduct = trim((string) $conduct);

        if ($kind === CertificateKind::Character && $conduct === '') {
            throw ValidationException::withMessages(['conduct' => 'Write what the school says about the student\'s conduct.']);
        }

        try {
            $on = CarbonImmutable::parse($issuedOn)->toDateString();
        } catch (\Throwable) {
            throw ValidationException::withMessages(['issuedOn' => 'Choose the date.']);
        }

        return DB::transaction(function () use ($student, $kind, $on, $conduct, $userId) {
            $student->loadMissing(['section' => fn ($q) => $q->withoutGlobalScopes()->with(['schoolClass' => fn ($c) => $c->withoutGlobalScopes()]), 'family' => fn ($q) => $q->withoutGlobalScopes()]);

            $certificate = new StudentCertificate([
                'student_id' => $student->id,
                'kind' => $kind,
                'number' => self::nextNumber($student->shop_id, $kind),
                'issued_on' => $on,
                'conduct' => $conduct !== '' ? mb_substr($conduct, 0, 1000) : null,
                'details' => [
                    'name' => $student->name,
                    'admission_no' => $student->admission_no,
                    'guardian' => $student->family?->name,
                    'relation' => $student->guardian_relation,
                    'date_of_birth' => $student->date_of_birth?->toDateString(),
                    'class' => $student->classLabel(),
                    'admitted_on' => $student->admitted_on?->toDateString(),
                    'left_on' => $student->left_on?->toDateString(),
                    'left_reason' => $student->left_reason,
                ],
                'user_id' => $userId,
            ]);
            $certificate->shop_id = $student->shop_id;
            $certificate->save();

            return $certificate;
        });
    }

    /** What the family still owes, to warn before a leaving certificate (never to block it); null when nothing. */
    public static function duesWarning(Student $student): ?string
    {
        $family = Customer::withoutGlobalScopes()->find($student->customer_id);
        $owed = $family !== null ? round(CustomerDuesStatement::for($family)->total(), 2) : 0.0;

        return $owed > 0 ? 'The family still owes Rs '.number_format($owed, 2).'. You can still issue the certificate.' : null;
    }

    public static function nextNumber(int $shopId, CertificateKind $kind): string
    {
        $prefix = $kind->prefix().'-';
        $last = StudentCertificate::withoutGlobalScopes()->where('shop_id', $shopId)->where('number', 'like', $prefix.'%')->lockForUpdate()
            ->pluck('number')->map(fn (string $no) => (int) substr($no, strlen($prefix)))->max() ?? 0;

        return $prefix.str_pad((string) ($last + 1), 4, '0', STR_PAD_LEFT);
    }
}
