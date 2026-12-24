<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\BloodComponent;
use App\Enums\BloodDiscardReason;
use App\Enums\BloodGroup;
use App\Enums\BloodRequestStatus;
use App\Enums\BloodRequestUrgency;
use App\Enums\BloodUnitStatus;
use App\Enums\CrossmatchResult;
use App\Enums\ReactionSeverity;
use App\Enums\SaleLineKind;
use App\Enums\TransfusionReactionKind;
use App\Models\Admission;
use App\Models\BloodCrossmatch;
use App\Models\BloodIssue;
use App\Models\BloodRequest;
use App\Models\BloodUnit;
use App\Models\EmergencyArrival;
use App\Models\Patient;
use App\Models\Sale;
use App\Models\Shop;
use App\Models\TransfusionReaction;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\DoseSchedule;
use App\Support\RegisterNumbers;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * What goes out of the blood bank's shelf (BloodStock keeps the shelf;
 * units come from donations here, BloodDonors, or a regional centre). A
 * doctor requests blood for a patient; the bank groups the patient,
 * cross-matches red cells (a compatible one is held for them) and signs each
 * unit out to whoever carries it to the ward. Only an emergency request may
 * be released before the cross-match, on a named doctor's word, with group
 * O-negative red cells or AB plasma if the patient isn't grouped yet. A unit
 * returned unused within half an hour goes back on the shelf; later, it is
 * thrown away. Reactions are reported against the unit given.
 */
class BloodBank
{
    /** Minutes a unit may be out of the bank and still go back on the shelf. */
    public const RETURN_MINUTES = 30;

    /** @return array<string, list<mixed>> */
    public static function requestRules(): array
    {
        return [
            'component' => ['required', Rule::enum(BloodComponent::class)],
            'units' => ['required', 'integer', 'min:1', 'max:20'],
            'urgency' => ['required', Rule::enum(BloodRequestUrgency::class)],
            'indication' => ['nullable', 'string', 'max:500'],
            'employee_id' => ['required', 'integer'],
            'patient_group' => ['nullable', Rule::enum(BloodGroup::class)],
        ];
    }

    /** A doctor's request for a patient, tied to their admission or their wait in the ER. */
    public static function request(Patient $patient, array $fields, User $user): BloodRequest
    {
        $data = validator($fields, self::requestRules(), ['employee_id.required' => 'Name the requesting doctor.'])->validate();

        if (Doctors::forEmployee($patient->shop_id, (int) $data['employee_id']) === null) {
            throw ValidationException::withMessages(['employee_id' => 'Name the requesting doctor.']);
        }

        return DB::transaction(function () use ($patient, $data, $user) {
            $admission = Admission::withoutGlobalScopes()->where('patient_id', $patient->id)->open()->first(['id']);
            $arrival = $admission ? null : EmergencyArrival::withoutGlobalScopes()->where('patient_id', $patient->id)->waiting()->first(['id']);
            $group = ($data['patient_group'] ?? null) ?: null;

            $request = new BloodRequest([
                'patient_id' => $patient->id,
                'admission_id' => $admission?->id,
                'emergency_arrival_id' => $arrival?->id,
                'component' => $data['component'],
                'units' => $data['units'],
                'urgency' => $data['urgency'],
                'indication' => trim((string) ($data['indication'] ?? '')) ?: null,
                'employee_id' => $data['employee_id'],
                'patient_group' => $group,
                'grouped_by' => $group ? $user->id : null,
                'grouped_at' => $group ? now() : null,
                'requested_at' => now(),
                'user_id' => $user->id,
            ]);
            $request->shop_id = $patient->shop_id;
            $request->request_no = RegisterNumbers::next(BloodRequest::class, 'request_no', 'BQ', $patient->shop_id);
            $request->save();
            AuditTrail::record($request, AccessAction::Created, $request->request_no, $user);

            return $request;
        });
    }

    /** The patient's grouping by the bank, which units are matched against. */
    public static function groupPatient(BloodRequest $request, BloodGroup $group, User $user): BloodRequest
    {
        self::assertOpen($request);

        if ($request->patient_group !== null && $request->patient_group !== $group && $request->crossmatches()->exists()) {
            throw ValidationException::withMessages(['group' => 'Units are already cross-matched on '.$request->patient_group->label().'. Start a new request.']);
        }

        $request->forceFill(['patient_group' => $group, 'grouped_by' => $user->id, 'grouped_at' => now()])->save();
        AuditTrail::record($request, AccessAction::Updated, 'Patient grouped', $user);

        return $request;
    }

    /** A cross-match of a red-cell unit against the patient; a compatible unit is held for the request. */
    public static function crossmatch(BloodRequest $request, BloodUnit $unit, CrossmatchResult $result, ?string $method, User $user): BloodCrossmatch
    {
        self::assertOpen($request);

        if (! $request->component->isRedCells()) {
            throw ValidationException::withMessages(['unit' => 'Only red cells are cross-matched; issue plasma and platelets by group.']);
        }

        return DB::transaction(function () use ($request, $unit, $result, $method, $user) {
            $unit = BloodUnit::withoutGlobalScopes()->lockForUpdate()->findOrFail($unit->id);
            self::assertSuits($request, $unit);

            if ($unit->status !== BloodUnitStatus::Available) {
                throw ValidationException::withMessages(['unit' => 'Unit '.$unit->unit_no.' isn\'t free on the shelf.']);
            }

            $match = new BloodCrossmatch(['blood_request_id' => $request->id, 'blood_unit_id' => $unit->id, 'result' => $result,
                'method' => mb_substr(trim((string) $method), 0, 60) ?: null, 'done_at' => now(), 'user_id' => $user->id]);
            $match->shop_id = $request->shop_id;
            $match->save();

            if ($result === CrossmatchResult::Compatible) {
                $unit->forceFill(['status' => BloodUnitStatus::Reserved, 'reserved_request_id' => $request->id])->save();
            }

            AuditTrail::record($request, AccessAction::Updated, 'Cross-matched '.$unit->unit_no, $user);

            return $match;
        });
    }

    /**
     * Signs a unit out to the patient. Red cells need a compatible cross-match,
     * unless an emergency request is released early on $releasedBy's word.
     */
    public static function issue(BloodRequest $request, BloodUnit $unit, string $receivedBy, User $user, ?int $releasedBy = null): BloodIssue
    {
        self::assertOpen($request);

        if (trim($receivedBy) === '') {
            throw ValidationException::withMessages(['receivedBy' => 'Who is taking it to the patient?']);
        }

        return DB::transaction(function () use ($request, $unit, $receivedBy, $user, $releasedBy) {
            $unit = BloodUnit::withoutGlobalScopes()->lockForUpdate()->findOrFail($unit->id);
            $early = self::releaseCheck($request, $unit, $releasedBy);

            $issue = new BloodIssue([
                'blood_request_id' => $request->id,
                'blood_unit_id' => $unit->id,
                'patient_id' => $request->patient_id,
                'issued_at' => now(),
                'user_id' => $user->id,
                'received_by' => mb_substr(trim($receivedBy), 0, 100),
                'released_by_employee_id' => $early ? $releasedBy : null,
            ]);
            $issue->shop_id = $request->shop_id;
            $issue->save();
            $unit->forceFill(['status' => BloodUnitStatus::Issued, 'reserved_request_id' => $request->id])->save();
            $issue->forceFill(['sale_id' => self::charge($request, $unit, $user)?->id])->save();

            if (self::issuedCount($request) >= $request->units) {
                $request->forceFill(['status' => BloodRequestStatus::Done])->save();
            }

            AuditTrail::record($issue, AccessAction::Created, $unit->unit_no.($early ? ', before cross-match' : ''), $user);

            return $issue;
        });
    }

    /** A unit brought back unused: on the shelf again within half an hour, else thrown away. Its charge is cancelled either way. */
    public static function returnUnit(BloodIssue $issue, string $reason, User $user): BloodIssue
    {
        if ($issue->isReturned()) {
            throw ValidationException::withMessages(['issue' => 'This unit has already come back.']);
        }

        if ($issue->transfusion_started_at !== null) {
            throw ValidationException::withMessages(['issue' => 'The transfusion has started; a unit can\'t come back after that.']);
        }

        if (trim($reason) === '') {
            throw ValidationException::withMessages(['returnReason' => 'Say why it came back.']);
        }

        return DB::transaction(function () use ($issue, $reason, $user) {
            $unit = BloodUnit::withoutGlobalScopes()->lockForUpdate()->findOrFail($issue->blood_unit_id);
            $inTime = $issue->issued_at->diffInMinutes(now()) <= self::RETURN_MINUTES && ! $unit->isExpired();
            $issue->forceFill(['returned_at' => now(), 'return_reason' => mb_substr(trim($reason), 0, 200), 'returned_by' => $user->id])->save();

            if ($inTime) {
                $unit->forceFill(['status' => BloodUnitStatus::Available, 'reserved_request_id' => null])->save();
            } else {
                $unit->forceFill(['status' => BloodUnitStatus::Discarded, 'reserved_request_id' => null, 'discard_reason' => BloodDiscardReason::ReturnedLate,
                    'discarded_at' => now(), 'discarded_by' => $user->id])->save();
            }

            if ($issue->sale_id !== null && ($sale = Sale::withoutGlobalScopes()->find($issue->sale_id)) !== null && ! $sale->isCancelled()) {
                CancelSale::handle($sale, $user->id, 'Blood unit returned unused');
            }

            $request = BloodRequest::withoutGlobalScopes()->findOrFail($issue->blood_request_id);

            if ($request->status === BloodRequestStatus::Done) {
                $request->forceFill(['status' => BloodRequestStatus::Open])->save();
            }

            AuditTrail::record($issue, AccessAction::Updated, $inTime ? 'Returned to the shelf' : 'Returned late, discarded', $user);

            return $issue;
        });
    }

    /** When the transfusion started and ended, as the ward reports it. */
    public static function transfusion(BloodIssue $issue, ?string $startedAt, ?string $endedAt, User $user): BloodIssue
    {
        if ($issue->isReturned()) {
            throw ValidationException::withMessages(['issue' => 'This unit came back unused.']);
        }

        $start = filled($startedAt) ? Carbon::parse($startedAt, DoseSchedule::TIMEZONE)->utc() : null;
        $end = filled($endedAt) ? Carbon::parse($endedAt, DoseSchedule::TIMEZONE)->utc() : null;

        if ($start === null) {
            throw ValidationException::withMessages(['startedAt' => 'When did it start?']);
        }

        if ($start->lt($issue->issued_at->copy()->subMinute()) || $start->isFuture() || ($end !== null && ($end->lt($start) || $end->isFuture()))) {
            throw ValidationException::withMessages(['startedAt' => 'Those times don\'t fit: after the issue, ending after it starts, and not in the future.']);
        }

        $issue->forceFill(['transfusion_started_at' => $start, 'transfusion_ended_at' => $end])->save();
        AuditTrail::record($issue, AccessAction::Updated, $end ? 'Transfusion completed' : 'Transfusion started', $user);

        return $issue;
    }

    /** @return array<string, list<mixed>> */
    public static function reactionRules(): array
    {
        return [
            'noticed_at' => ['required', 'date'],
            'kind' => ['required', Rule::enum(TransfusionReactionKind::class)],
            'severity' => ['required', Rule::enum(ReactionSeverity::class)],
            'details' => ['nullable', 'string', 'max:2000'],
            'action_taken' => ['nullable', 'string', 'max:2000'],
        ];
    }

    /** A reaction reported against the unit given; written once. */
    public static function reportReaction(BloodIssue $issue, array $fields, User $user): TransfusionReaction
    {
        $data = validator($fields, self::reactionRules())->validate();
        $at = Carbon::parse($data['noticed_at'], DoseSchedule::TIMEZONE)->utc();

        if ($issue->isReturned()) {
            throw ValidationException::withMessages(['issue' => 'This unit came back unused.']);
        }

        if ($at->lt($issue->issued_at->copy()->subMinute()) || $at->isFuture()) {
            throw ValidationException::withMessages(['noticed_at' => 'It was noticed after the unit went out, and not in the future.']);
        }

        $reaction = new TransfusionReaction([
            'blood_issue_id' => $issue->id,
            'patient_id' => $issue->patient_id,
            'noticed_at' => $at,
            'kind' => $data['kind'],
            'severity' => $data['severity'],
            'details' => trim((string) ($data['details'] ?? '')) ?: null,
            'action_taken' => trim((string) ($data['action_taken'] ?? '')) ?: null,
            'user_id' => $user->id,
        ]);
        $reaction->shop_id = $issue->shop_id;
        $reaction->save();
        AuditTrail::record($reaction, AccessAction::Created, null, $user);

        return $reaction;
    }

    /** Cancels an open request: units held for it go back on the shelf. */
    public static function cancel(BloodRequest $request, User $user): BloodRequest
    {
        self::assertOpen($request);

        return DB::transaction(function () use ($request, $user) {
            BloodUnit::withoutGlobalScopes()->where('reserved_request_id', $request->id)->where('status', BloodUnitStatus::Reserved->value)
                ->update(['status' => BloodUnitStatus::Available->value, 'reserved_request_id' => null]);
            $request->forceFill(['status' => self::issuedCount($request) > 0 ? BloodRequestStatus::Done : BloodRequestStatus::Cancelled])->save();
            AuditTrail::record($request, AccessAction::Updated, 'Closed', $user);

            return $request;
        });
    }

    /** Units out to the patient and not brought back. */
    public static function issuedCount(BloodRequest $request): int
    {
        return BloodIssue::withoutGlobalScopes()->where('blood_request_id', $request->id)->whereNull('returned_at')->count();
    }

    /** Whether $unit may go out on $request; true when it goes before a cross-match. */
    protected static function releaseCheck(BloodRequest $request, BloodUnit $unit, ?int $releasedBy): bool
    {
        if ($unit->component !== $request->component) {
            throw ValidationException::withMessages(['unit' => 'The request is for '.mb_strtolower($request->component->label()).'.']);
        }

        if (! in_array($unit->status, [BloodUnitStatus::Available, BloodUnitStatus::Reserved], true) || $unit->isExpired()) {
            throw ValidationException::withMessages(['unit' => 'Unit '.$unit->unit_no.' isn\'t on the shelf in date.']);
        }

        if ($unit->status === BloodUnitStatus::Reserved && $unit->reserved_request_id !== $request->id) {
            throw ValidationException::withMessages(['unit' => 'Unit '.$unit->unit_no.' is held for another patient.']);
        }

        $matched = $request->component->isRedCells() && $unit->status === BloodUnitStatus::Reserved
            && BloodCrossmatch::withoutGlobalScopes()->where('blood_request_id', $request->id)->where('blood_unit_id', $unit->id)
                ->where('result', CrossmatchResult::Compatible->value)->exists();

        if (! $request->component->isRedCells() || $matched) {
            self::assertSuits($request, $unit);

            return false;
        }

        if ($request->urgency !== BloodRequestUrgency::Emergency || $releasedBy === null) {
            throw ValidationException::withMessages(['unit' => 'Cross-match the unit first. Only an emergency request goes out before it, on a doctor\'s word.']);
        }

        if (Doctors::forEmployee($request->shop_id, $releasedBy) === null) {
            throw ValidationException::withMessages(['releasedBy' => 'Name the doctor releasing it.']);
        }

        self::assertSuits($request, $unit);

        return true;
    }

    /** The unit's group suits the patient's; an ungrouped patient gets only the universal group (O-negative red cells, AB plasma). */
    protected static function assertSuits(BloodRequest $request, BloodUnit $unit): void
    {
        if ($unit->blood_group === null) {
            throw ValidationException::withMessages(['unit' => 'Unit '.$unit->unit_no.' isn\'t grouped yet.']);
        }

        $patient = $request->patient_group;

        if ($patient === null && $request->urgency !== BloodRequestUrgency::Emergency) {
            throw ValidationException::withMessages(['unit' => 'Group the patient first.']);
        }

        $suits = $patient !== null
            ? $unit->blood_group->suits($patient, $request->component)
            : in_array($unit->blood_group, $request->component->isRedCells() ? [BloodGroup::ONeg] : [BloodGroup::AbPos, BloodGroup::AbNeg], true);

        if (! $suits) {
            throw ValidationException::withMessages(['unit' => 'Unit '.$unit->unit_no.' ('.$unit->blood_group->label().') doesn\'t suit '
                .($patient ? 'a '.$patient->label().' patient' : 'an ungrouped patient').'.']);
        }
    }

    /** The processing charge for the unit, if the hospital set one: on the admission's running bill, or the patient's dues. */
    protected static function charge(BloodRequest $request, BloodUnit $unit, User $user): ?Sale
    {
        $fees = Shop::query()->find($request->shop_id, ['id', 'blood_fees'])?->blood_fees ?? [];
        $fee = round((float) ($fees[$unit->component->value] ?? 0), 2);

        if ($fee <= 0) {
            return null;
        }

        $line = ['kind' => SaleLineKind::Custom->value, 'name' => 'Blood processing · '.$unit->component->label().' · '.$unit->unit_no, 'unit_price' => (string) $fee,
            'quantity' => 1];
        $admission = Admission::withoutGlobalScopes()->where('patient_id', $request->patient_id)->open()->first();

        if ($admission !== null) {
            return Admissions::charge($admission, [$line], $user);
        }

        return CreateSale::handle(
            lines: [],
            invoiceDiscount: 0,
            customerId: $request->patient->customer_id,
            userId: $user->id,
            saleDate: Carbon::now(DoseSchedule::TIMEZONE)->toDateString(),
            amountPaid: 0,
            shopId: $request->shop_id,
            services: [$line],
        );
    }

    protected static function assertOpen(BloodRequest $request): void
    {
        if (! $request->isOpen()) {
            throw ValidationException::withMessages(['request' => 'Request '.$request->request_no.' is '.mb_strtolower($request->status->label()).'.']);
        }
    }
}
