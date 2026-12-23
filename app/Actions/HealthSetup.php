<?php

namespace App\Actions;

use App\Enums\BusinessCategory;
use App\Enums\LabKind;
use App\Enums\PayerKind;
use App\Enums\TypeModule;
use App\Models\Department;
use App\Models\HealthPayer;
use App\Models\LabTest;
use App\Models\LabTestParameter;
use App\Models\Shop;
use App\Models\User;
use App\Support\AuditTrail;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A clinic's or hospital's own lists and switches: departments, the tests
 * it offers with their parameters and ranges, whether the owner sees
 * clinical records, alerts on or off, and switching the dispensary's stock
 * on. Starters come with a new shop: a few common tests with their
 * parameters and units but no ranges (each lab's analyser has its own, so
 * the clinic types them in), Sehat Card on the payer list, and a General
 * department for a hospital.
 */
class HealthSetup
{
    public const STARTER_TESTS = [
        ['Complete Blood Count (CBC)', LabKind::Lab, 'Blood', [['Haemoglobin', 'g/dL'], ['WBC', '×10³/µL'], ['Platelets', '×10³/µL']]],
        ['Blood Sugar (Random)', LabKind::Lab, 'Blood', [['Glucose', 'mg/dL']]],
        ['Urine Routine Examination', LabKind::Lab, 'Urine', [['Colour', null], ['Protein', null], ['Pus cells', '/HPF']]],
        ['Chest X-ray', LabKind::Radiology, null, []],
    ];

    public static function createStarters(Shop $shop): void
    {
        foreach (self::STARTER_TESTS as [$name, $kind, $sample, $parameters]) {
            if (LabTest::withoutGlobalScopes()->where('shop_id', $shop->id)->where('name', $name)->exists()) {
                continue;
            }

            self::saveTest($shop->id, ['name' => $name, 'kind' => $kind->value, 'sample' => $sample, 'price' => 0],
                array_map(fn ($p) => ['name' => $p[0], 'unit' => $p[1]], $parameters));
        }

        if (HealthPayer::withoutGlobalScopes()->where('shop_id', $shop->id)->doesntExist()) {
            HealthClaims::savePayer($shop->id, 'Sehat Card', PayerKind::SehatCard, null);
        }

        if ($shop->business_category === BusinessCategory::Hospital) {
            Department::withoutGlobalScopes()->firstOrCreate(['shop_id' => $shop->id, 'name' => 'General']);
        }
    }

    public static function saveDepartment(int $shopId, string $name, bool $active = true, ?Department $department = null): Department
    {
        $name = mb_substr(trim($name), 0, 60);
        $taken = Department::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', $name)->when($department, fn ($q) => $q->whereKeyNot($department->id))->exists();

        if ($name === '' || $taken) {
            throw ValidationException::withMessages(['departmentName' => $name === '' ? 'Type the department\'s name.' : $name.' is already a department.']);
        }

        $department ??= new Department;
        $department->shop_id = $shopId;
        $department->fill(['name' => $name, 'is_active' => $active])->save();

        return $department;
    }

    /**
     * Saves a test and replaces its parameters. Orders already made keep the
     * names and ranges they were made with.
     *
     * @param  array{name: string, kind?: string, sample?: ?string, price?: mixed, is_active?: bool}  $fields
     * @param  list<array{name?: ?string, unit?: ?string, range_low?: mixed, range_high?: mixed, range_text?: ?string}>  $parameters
     */
    public static function saveTest(int $shopId, array $fields, array $parameters, ?LabTest $test = null): LabTest
    {
        $name = mb_substr(trim((string) ($fields['name'] ?? '')), 0, 100);

        if ($name === '') {
            throw ValidationException::withMessages(['testName' => 'Type the test\'s name.']);
        }

        if (LabTest::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', $name)->when($test, fn ($q) => $q->whereKeyNot($test->id))->exists()) {
            throw ValidationException::withMessages(['testName' => $name.' is already on your list.']);
        }

        return DB::transaction(function () use ($shopId, $fields, $parameters, $test, $name) {
            $test ??= new LabTest;
            $test->shop_id = $shopId;
            $test->fill([
                'name' => $name,
                'kind' => LabKind::tryFrom((string) ($fields['kind'] ?? '')) ?? LabKind::Lab,
                'sample' => trim((string) ($fields['sample'] ?? '')) === '' ? null : mb_substr(trim((string) $fields['sample']), 0, 40),
                'price' => max(0, round((float) ($fields['price'] ?? 0), 2)),
                'is_active' => (bool) ($fields['is_active'] ?? true),
            ])->save();

            $test->parameters()->delete();

            foreach (array_values($parameters) as $i => $parameter) {
                $label = mb_substr(trim((string) ($parameter['name'] ?? '')), 0, 80);

                if ($label === '') {
                    continue;
                }

                $low = self::number($parameter['range_low'] ?? null);
                $high = self::number($parameter['range_high'] ?? null);

                if ($low !== null && $high !== null && $low > $high) {
                    throw ValidationException::withMessages(["parameters.{$i}.range_low" => 'The low end of '.$label.'\'s range is above the high end.']);
                }

                $row = new LabTestParameter([
                    'lab_test_id' => $test->id,
                    'name' => $label,
                    'unit' => trim((string) ($parameter['unit'] ?? '')) === '' ? null : mb_substr(trim((string) $parameter['unit']), 0, 20),
                    'range_low' => $low,
                    'range_high' => $high,
                    'range_text' => trim((string) ($parameter['range_text'] ?? '')) === '' ? null : mb_substr(trim((string) $parameter['range_text']), 0, 60),
                    'sort_order' => $i,
                ]);
                $row->shop_id = $shopId;
                $row->save();
            }

            return $test->load('parameters');
        });
    }

    /** Whether the owner sees clinical records; every change is kept in the shop's access log. */
    public static function setOwnerClinicalAccess(Shop $shop, bool $on, User $owner): void
    {
        if ($shop->ownerSeesClinical() === $on) {
            return;
        }

        $shop->update(['owner_clinical_access' => $on]);
        AuditTrail::recordSetting($shop, $on ? 'Owner can see clinical records' : 'Owner can\'t see clinical records', $owner);
    }

    /** The dispensary sells from the shop's one stock, with expiry dates on its batches. */
    public static function startDispensary(Shop $shop): void
    {
        if (! $shop->showsModule(TypeModule::Stock)) {
            $shop->setModule(TypeModule::Stock, true);
        }

        if (! $shop->expiry_tracking_enabled) {
            $shop->update(['expiry_tracking_enabled' => true]);
        }
    }

    protected static function number(mixed $value): ?float
    {
        return $value === null || $value === '' || ! is_numeric($value) ? null : round((float) $value, 3);
    }
}
