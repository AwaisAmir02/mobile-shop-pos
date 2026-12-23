<?php

namespace App\Actions;

use App\Enums\ClaimDocument;
use App\Enums\ClaimStatus;
use App\Enums\PayerKind;
use App\Models\Admission;
use App\Models\HealthClaim;
use App\Models\HealthPayer;
use App\Models\Patient;
use App\Models\Visit;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Panel and insurance claims, tracked only: which payer, which visit or
 * admission, how much was claimed, approved and paid, the papers still
 * missing, and where it stands. The money itself comes in through Receive
 * Payment on the payer account, so dues stay in one place.
 */
class HealthClaims
{
    public static function savePayer(int $shopId, string $name, PayerKind $kind, ?string $contact, bool $active = true, ?HealthPayer $payer = null): HealthPayer
    {
        $name = mb_substr(trim($name), 0, 80);

        if ($name === '') {
            throw ValidationException::withMessages(['payerName' => 'Type the insurer or panel\'s name.']);
        }

        $taken = HealthPayer::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', $name)->when($payer, fn ($q) => $q->whereKeyNot($payer->id))->exists();

        if ($taken) {
            throw ValidationException::withMessages(['payerName' => $name.' is already on your list.']);
        }

        $payer ??= new HealthPayer;
        $payer->shop_id = $shopId;
        $payer->fill(['name' => $name, 'kind' => $kind, 'contact' => trim((string) $contact) ?: null, 'is_active' => $active])->save();

        return $payer;
    }

    /** @param  list<string>  $documents  ClaimDocument values ready */
    public static function open(Patient $patient, HealthPayer $payer, ?Visit $visit, ?Admission $admission, float $amount, ?string $memberNo, array $documents, ?int $userId): HealthClaim
    {
        if ($payer->shop_id !== $patient->shop_id || ! $payer->is_active) {
            throw ValidationException::withMessages(['payer' => 'Choose one of your panels or insurers.']);
        }

        foreach ([$visit, $admission] as $record) {
            if ($record !== null && $record->patient_id !== $patient->id) {
                throw ValidationException::withMessages(['claim' => 'That record is another patient\'s.']);
            }
        }

        $claim = new HealthClaim([
            'health_payer_id' => $payer->id,
            'patient_id' => $patient->id,
            'visit_id' => $visit?->id,
            'admission_id' => $admission?->id,
            'member_no' => trim((string) $memberNo) === '' ? null : mb_substr(trim((string) $memberNo), 0, 40),
            'amount_claimed' => max(0, round($amount, 2)),
            'documents' => self::documents($documents),
            'user_id' => $userId,
        ]);
        $claim->shop_id = $patient->shop_id;
        $claim->save();

        return $claim;
    }

    /** Moves the claim on: submitted, approved (with the amount), rejected, or paid (with the amount received). */
    public static function move(HealthClaim $claim, ClaimStatus $status, ?float $amount = null, ?string $notes = null, ?string $on = null): HealthClaim
    {
        $allowed = match ($claim->status) {
            ClaimStatus::Draft => [ClaimStatus::Submitted],
            ClaimStatus::Submitted => [ClaimStatus::Approved, ClaimStatus::Rejected],
            ClaimStatus::Approved => [ClaimStatus::Paid, ClaimStatus::Rejected],
            ClaimStatus::Rejected => [ClaimStatus::Submitted],
            ClaimStatus::Paid => [],
        };

        if (! in_array($status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => 'A '.strtolower($claim->status->label()).' claim can\'t be marked '.strtolower($status->label()).'.']);
        }

        $date = Carbon::parse($on ?? now('Asia/Karachi')->toDateString())->toDateString();
        $changes = ['status' => $status];

        match ($status) {
            ClaimStatus::Submitted => $changes += ['submitted_on' => $date, 'decided_on' => null],
            ClaimStatus::Approved => $changes += ['decided_on' => $date, 'amount_approved' => round($amount ?? (float) $claim->amount_claimed, 2)],
            ClaimStatus::Rejected => $changes += ['decided_on' => $date, 'amount_approved' => null],
            ClaimStatus::Paid => $changes += ['paid_on' => $date, 'amount_paid' => round($amount ?? (float) $claim->amount_approved, 2)],
            ClaimStatus::Draft => null,
        };

        if (trim((string) $notes) !== '') {
            $changes['notes'] = mb_substr(trim((string) $notes), 0, 500);
        }

        $claim->forceFill($changes)->save();

        return $claim;
    }

    /** @param  list<string>  $documents */
    public static function setDocuments(HealthClaim $claim, array $documents): void
    {
        $claim->forceFill(['documents' => self::documents($documents)])->save();
    }

    /** @return list<string> */
    protected static function documents(array $documents): array
    {
        return array_values(array_intersect(array_map(fn (ClaimDocument $d) => $d->value, ClaimDocument::cases()), $documents));
    }
}
