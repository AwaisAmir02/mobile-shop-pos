<?php

namespace App\Actions;

use App\Enums\EducationTool;
use App\Enums\FeeFrequency;
use App\Models\ClassFee;
use App\Models\FeeHead;
use App\Models\SchoolClass;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * The fee structure (Education group): the kinds of fee and what each costs
 * per class. A change applies to vouchers issued after it; vouchers already
 * issued keep their amounts (reissue an unpaid one to pick it up).
 */
class FeeHeads
{
    /** What a new school starts with; the amounts are left for the school to fill in per class. */
    public const STARTERS = [
        ['name' => 'Tuition fee', 'frequency' => FeeFrequency::Monthly, 'concession_applies' => true, 'teacher_share' => true],
        ['name' => 'Admission fee', 'frequency' => FeeFrequency::OneOff],
        ['name' => 'Annual charges', 'frequency' => FeeFrequency::SetMonths, 'months' => [4]],
        ['name' => 'Exam fee', 'frequency' => FeeFrequency::OneOff],
    ];

    /** @param  array{name: string, frequency: string, months?: list<int>, concession_applies?: bool, teacher_share?: bool, is_active?: bool}  $fields  teacher_share left out keeps what it was */
    public static function save(int $shopId, array $fields, ?FeeHead $head = null): FeeHead
    {
        $data = validator($fields, [
            'name' => ['required', 'string', 'max:60', Rule::unique('fee_heads', 'name')->where('shop_id', $shopId)->ignore($head?->id)],
            'frequency' => ['required', Rule::enum(FeeFrequency::class)],
            'months' => ['nullable', 'array'],
            'months.*' => ['integer', 'between:1,12'],
            'concession_applies' => ['boolean'],
            'per_credit_hour' => ['boolean'],
            'teacher_share' => ['boolean'],
            'is_active' => ['boolean'],
        ], [], ['name' => 'fee name'])->validate();

        $frequency = FeeFrequency::from($data['frequency']);
        $months = $frequency === FeeFrequency::SetMonths ? array_values(array_unique(array_map('intval', $data['months'] ?? []))) : null;

        if ($frequency === FeeFrequency::PerSemester && ! Shop::findOrFail($shopId)->usesTool(EducationTool::Semesters)) {
            throw ValidationException::withMessages(['frequency' => 'Semester fees are for a college with semesters.']);
        }

        if ($frequency === FeeFrequency::SetMonths && $months === []) {
            throw ValidationException::withMessages(['months' => 'Tick the months it is charged in.']);
        }

        $months ??= [];
        sort($months);
        $head ??= new FeeHead(['sort_order' => (int) FeeHead::withoutGlobalScopes()->where('shop_id', $shopId)->max('sort_order') + 1]);
        $head->shop_id = $shopId;
        $head->fill([
            'name' => trim($data['name']),
            'frequency' => $frequency,
            'months' => $frequency === FeeFrequency::SetMonths ? $months : null,
            'per_credit_hour' => $frequency === FeeFrequency::PerSemester && (bool) ($data['per_credit_hour'] ?? false),
            'concession_applies' => (bool) ($data['concession_applies'] ?? false),
            'is_active' => (bool) ($data['is_active'] ?? true),
            'teacher_share' => array_key_exists('teacher_share', $data) ? (bool) $data['teacher_share'] : (bool) $head->teacher_share,
        ])->save();

        return $head;
    }

    /**
     * What each fee head costs for a class: head id => amount; blank (or 0)
     * removes it, so the class isn't charged that head.
     *
     * @param  array<int, mixed>  $amounts
     */
    public static function setClassFees(SchoolClass $class, array $amounts): void
    {
        $heads = FeeHead::withoutGlobalScopes()->where('shop_id', $class->shop_id)->pluck('id')->all();

        DB::transaction(function () use ($class, $amounts, $heads) {
            foreach ($amounts as $headId => $amount) {
                if (! in_array((int) $headId, $heads, true)) {
                    continue;
                }

                if ($amount === '' || $amount === null || (is_numeric($amount) && (float) $amount == 0.0)) {
                    ClassFee::withoutGlobalScopes()->where('school_class_id', $class->id)->where('fee_head_id', (int) $headId)->delete();

                    continue;
                }

                if (! is_numeric($amount) || (float) $amount < 0) {
                    throw ValidationException::withMessages(['classFees.'.$headId => 'Enter an amount, or leave it blank.']);
                }

                ClassFee::withoutGlobalScopes()->updateOrCreate(
                    ['school_class_id' => $class->id, 'fee_head_id' => (int) $headId],
                    ['shop_id' => $class->shop_id, 'amount' => round((float) $amount, 2)],
                );
            }
        });
    }

    /** A new school's starter heads, once. */
    public static function createStarters(int $shopId): void
    {
        if (FeeHead::withoutGlobalScopes()->where('shop_id', $shopId)->exists()) {
            return;
        }

        foreach (self::STARTERS as $i => $starter) {
            $head = new FeeHead([
                'name' => $starter['name'],
                'frequency' => $starter['frequency'],
                'months' => $starter['months'] ?? null,
                'concession_applies' => $starter['concession_applies'] ?? false,
                'teacher_share' => $starter['teacher_share'] ?? false,
                'sort_order' => $i + 1,
            ]);
            $head->shop_id = $shopId;
            $head->save();
        }
    }
}
