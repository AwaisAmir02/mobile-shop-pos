<?php

namespace App\Actions;

use App\Contracts\Auditable;
use App\Enums\AccessAction;
use App\Enums\InpatientNoteKind;
use App\Enums\RespiratorySupport;
use App\Models\Admission;
use App\Models\InpatientNote;
use App\Models\InpatientVital;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\DoseSchedule;
use App\Support\PatientScope;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * An admission's running chart: vitals taken through the stay (a ward's
 * basics, an ICU's hourly readings with breathing support and fluids) and
 * dated doctor's and nursing notes. Entries are written once; a wrong one is
 * struck out with a reason and entered again (Concerns\StrikesOut). The
 * chart closes at discharge.
 */
class InpatientCharts
{
    /** How long a ward or an ICU patient may go without vitals before the nursing station flags it, in hours. */
    public const WARD_VITALS_HOURS = 6;

    public const ICU_VITALS_HOURS = 1;

    /** @return array<string, list<mixed>> the readings' plausible ranges, the OPD visit's where they overlap */
    public static function vitalRules(): array
    {
        return [
            'taken_at' => ['required', 'date'],
            'bp_systolic' => ['nullable', 'integer', 'min:40', 'max:300'],
            'bp_diastolic' => ['nullable', 'integer', 'min:20', 'max:200'],
            'pulse' => ['nullable', 'integer', 'min:20', 'max:250'],
            'temperature' => ['nullable', 'numeric', 'min:90', 'max:110'],
            'resp_rate' => ['nullable', 'integer', 'min:4', 'max:80'],
            'spo2' => ['nullable', 'integer', 'min:50', 'max:100'],
            'sugar' => ['nullable', 'numeric', 'min:10', 'max:900'],
            'pain' => ['nullable', 'integer', 'min:0', 'max:10'],
            'gcs' => ['nullable', 'integer', 'min:3', 'max:15'],
            'respiratory_support' => ['nullable', Rule::enum(RespiratorySupport::class)],
            'fio2' => ['nullable', 'integer', 'min:21', 'max:100'],
            'peep' => ['nullable', 'integer', 'min:0', 'max:30'],
            'cvp' => ['nullable', 'integer', 'min:-5', 'max:40'],
            'intake_ml' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'output_ml' => ['nullable', 'integer', 'min:0', 'max:10000'],
            'note' => ['nullable', 'string', 'max:500'],
        ];
    }

    /** @param  array<string, mixed>  $fields  vitalRules() keys; taken_at in Pakistan time */
    public static function addVitals(Admission $admission, array $fields, User $user): InpatientVital
    {
        $fields = array_map(fn ($v) => is_string($v) && trim($v) === '' ? null : $v, $fields);
        $data = validator($fields, self::vitalRules())->validate();
        $readings = array_filter(array_intersect_key($data, array_flip(InpatientVital::READINGS)), fn ($v) => $v !== null);

        if ($readings === []) {
            throw ValidationException::withMessages(['vitals' => 'Enter at least one reading.']);
        }

        if (($data['bp_systolic'] ?? null) xor ($data['bp_diastolic'] ?? null)) {
            throw ValidationException::withMessages(['bp_systolic' => 'Enter both numbers of the blood pressure.']);
        }

        $takenAt = self::when($admission, $data['taken_at'], 'taken_at');
        $vital = new InpatientVital($readings + [
            'admission_id' => $admission->id,
            'patient_id' => $admission->patient_id,
            'taken_at' => $takenAt,
            'note' => trim((string) ($data['note'] ?? '')) ?: null,
            'user_id' => $user->id,
        ]);
        $vital->shop_id = $admission->shop_id;
        $vital->save();

        AuditTrail::record($vital, AccessAction::Created, null, $user);

        return $vital;
    }

    public static function addNote(Admission $admission, InpatientNoteKind $kind, string $body, ?string $writtenAt, User $user): InpatientNote
    {
        $body = trim($body);

        if ($body === '') {
            throw ValidationException::withMessages(['noteBody' => 'Write the note.']);
        }

        if (mb_strlen($body) > 4000) {
            throw ValidationException::withMessages(['noteBody' => 'Keep a note under 4,000 characters.']);
        }

        $note = new InpatientNote([
            'admission_id' => $admission->id,
            'patient_id' => $admission->patient_id,
            'kind' => $kind,
            'written_at' => self::when($admission, $writtenAt ?: now(DoseSchedule::TIMEZONE)->format('Y-m-d H:i'), 'noteAt'),
            'body' => $body,
            'employee_id' => PatientScope::employeeIdFor($user),
            'user_id' => $user->id,
        ]);
        $note->shop_id = $admission->shop_id;
        $note->save();

        AuditTrail::record($note, AccessAction::Created, $kind->label(), $user);

        return $note;
    }

    /** Marks a chart entry (a dose, vitals, a note) entered in error. It stays on the chart, crossed out. */
    public static function strikeOut(Model&Auditable $entry, string $reason, User $user): void
    {
        $reason = trim($reason);

        if ($reason === '') {
            throw ValidationException::withMessages(['strikeReason' => 'Say why it is being struck out.']);
        }

        DB::transaction(function () use ($entry, $reason, $user) {
            $entry = $entry->newQueryWithoutScopes()->lockForUpdate()->findOrFail($entry->getKey());

            if ($entry->getAttribute('voided_at') !== null) {
                throw ValidationException::withMessages(['strikeReason' => 'This entry is already struck out.']);
            }

            $entry->forceFill(['voided_at' => now(), 'voided_by' => $user->id, 'void_reason' => mb_substr($reason, 0, 150)])->save();
            AuditTrail::record($entry, AccessAction::StruckOut, null, $user);
        });
    }

    /** When it happened, Pakistan time: during the stay and not ahead of now. */
    protected static function when(Admission $admission, string $typed, string $field): Carbon
    {
        if (! $admission->isOpen()) {
            throw ValidationException::withMessages([$field => 'The patient has left: the chart is closed.']);
        }

        $at = Carbon::parse($typed, DoseSchedule::TIMEZONE)->utc();

        if ($at->greaterThan(now()->addMinutes(5))) {
            throw ValidationException::withMessages([$field => 'That time hasn\'t come yet.']);
        }

        if ($at->lessThan($admission->admitted_at->copy()->subMinute())) {
            throw ValidationException::withMessages([$field => 'That is before the admission.']);
        }

        return $at;
    }
}
