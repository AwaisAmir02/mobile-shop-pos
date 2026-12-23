<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\ClinicalStatus;
use App\Enums\MedicineFrequency;
use App\Enums\MedicineTiming;
use App\Models\PatientPrescription;
use App\Models\PatientPrescriptionItem;
use App\Models\Product;
use App\Models\User;
use App\Models\Visit;
use App\Support\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The doctor's prescription for a visit: medicines picked from the
 * dispensary's stock or typed in, each with a dose, how often, for how many
 * days and when. Written while open; signing fixes it. A change after that
 * is a new prescription (the medicines), or an amendment (the notes).
 */
class PatientPrescriptions
{
    public const MAX_ITEMS = 30;

    public static function create(Visit $visit, User $user): PatientPrescription
    {
        $prescription = new PatientPrescription([
            'visit_id' => $visit->id,
            'patient_id' => $visit->patient_id,
            'employee_id' => $visit->employee_id,
        ]);
        $prescription->shop_id = $visit->shop_id;
        $prescription->save();

        AuditTrail::record($prescription, AccessAction::Created, null, $user);

        return $prescription;
    }

    /**
     * Replaces the medicines and notes of an open prescription.
     *
     * @param  list<array{product_id?: mixed, medicine?: ?string, dose?: ?string, frequency?: ?string, days?: mixed, timing?: ?string, instructions?: ?string, quantity?: mixed}>  $items
     */
    public static function save(PatientPrescription $prescription, array $items, ?string $notes, User $user): PatientPrescription
    {
        if ($prescription->status === ClinicalStatus::Signed) {
            throw ValidationException::withMessages(['prescription' => 'This prescription is signed: write a new one to change the medicines.']);
        }

        $rows = self::rows($prescription->shop_id, $items);

        return DB::transaction(function () use ($prescription, $rows, $notes, $user) {
            $prescription->items()->delete();

            foreach ($rows as $i => $row) {
                $item = new PatientPrescriptionItem($row + ['patient_prescription_id' => $prescription->id, 'sort_order' => $i]);
                $item->shop_id = $prescription->shop_id;
                $item->save();
            }

            $notes = trim((string) $notes);
            $prescription->forceFill(['notes' => $notes === '' ? null : mb_substr($notes, 0, 2000)])->save();
            AuditTrail::record($prescription, AccessAction::Updated, count($rows).' '.str('medicine')->plural(count($rows)), $user);

            return $prescription->load('items');
        });
    }

    public static function sign(PatientPrescription $prescription, User $user): void
    {
        if ($prescription->items()->doesntExist()) {
            throw ValidationException::withMessages(['prescription' => 'Add at least one medicine before signing.']);
        }

        ClinicalRecords::sign($prescription, $user, ['status' => ClinicalStatus::Signed]);
    }

    /** How many to give out: what the doctor wrote, else doses a day × days for a dose that's a number. */
    public static function quantityFor(?string $dose, ?MedicineFrequency $frequency, ?int $days, mixed $given): ?string
    {
        if ($given !== null && $given !== '' && is_numeric($given)) {
            return (string) max(0, round((float) $given, 3));
        }

        $first = trim((string) strtok((string) $dose, ' '));
        $perDose = is_numeric($first) ? (float) $first : null;
        $perDay = $frequency?->perDay();

        return $perDose !== null && $perDay !== null && $days ? (string) ceil($perDose * $perDay * $days) : null;
    }

    /** @return list<array<string, mixed>> */
    protected static function rows(int $shopId, array $items): array
    {
        $rows = [];

        foreach (array_values($items) as $i => $item) {
            $product = ! empty($item['product_id']) ? Product::withoutGlobalScopes()->where('shop_id', $shopId)->find((int) $item['product_id']) : null;

            if (! empty($item['product_id']) && $product === null) {
                throw ValidationException::withMessages(["items.{$i}.product_id" => 'That medicine isn\'t in your dispensary.']);
            }

            $medicine = trim((string) ($item['medicine'] ?? '')) ?: $product?->name;

            if ($medicine === null || $medicine === '') {
                continue;
            }

            $frequency = MedicineFrequency::tryFrom((string) ($item['frequency'] ?? ''));
            $days = isset($item['days']) && $item['days'] !== '' ? max(1, min(365, (int) $item['days'])) : null;
            $dose = trim((string) ($item['dose'] ?? '')) ?: null;

            $rows[] = [
                'product_id' => $product?->id,
                'medicine' => mb_substr($medicine, 0, 150),
                'dose' => $dose === null ? null : mb_substr($dose, 0, 60),
                'frequency' => $frequency,
                'days' => $days,
                'timing' => MedicineTiming::tryFrom((string) ($item['timing'] ?? '')),
                'instructions' => trim((string) ($item['instructions'] ?? '')) === '' ? null : mb_substr(trim((string) $item['instructions']), 0, 200),
                'quantity' => self::quantityFor($dose, $frequency, $days, $item['quantity'] ?? null),
            ];
        }

        if (count($rows) > self::MAX_ITEMS) {
            throw ValidationException::withMessages(['items' => 'A prescription holds up to '.self::MAX_ITEMS.' medicines.']);
        }

        return $rows;
    }
}
