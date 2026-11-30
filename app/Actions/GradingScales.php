<?php

namespace App\Actions;

use App\Models\GradingScale;
use App\Models\SchoolClass;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Grading scales (Education group P2): one default for the school, and any
 * class may use another instead (primary against Matric). The grade of a
 * result is by percentage; passing is decided by the papers' pass marks, not
 * the grade (ExamResults).
 */
class GradingScales
{
    /**
     * @param  list<array{min: mixed, grade: mixed, remark?: mixed}>  $bands
     */
    public static function save(int $shopId, string $name, array $bands, bool $isDefault, ?GradingScale $scale = null): GradingScale
    {
        validator(['name' => $name], [
            'name' => ['required', 'string', 'max:60', Rule::unique('grading_scales', 'name')->where('shop_id', $shopId)->ignore($scale?->id)],
        ], ['name.unique' => 'There is already a scale with that name.'])->validate();

        $clean = [];

        foreach ($bands as $i => $band) {
            $grade = trim((string) ($band['grade'] ?? ''));
            $min = $band['min'] ?? '';

            if ($grade === '' && ($min === '' || $min === null)) {
                continue;
            }

            if ($grade === '' || ! is_numeric($min) || (float) $min < 0 || (float) $min > 100) {
                throw ValidationException::withMessages(['bands.'.$i => 'Each grade needs a name and a lowest percentage from 0 to 100.']);
            }

            $clean[] = ['min' => round((float) $min, 2), 'grade' => mb_substr($grade, 0, 10), 'remark' => mb_substr(trim((string) ($band['remark'] ?? '')), 0, 40)];
        }

        if ($clean === []) {
            throw ValidationException::withMessages(['bands' => 'Add at least one grade.']);
        }

        if (count(array_unique(array_column($clean, 'min'))) !== count($clean)) {
            throw ValidationException::withMessages(['bands' => 'Two grades start at the same percentage.']);
        }

        usort($clean, fn ($a, $b) => $b['min'] <=> $a['min']);

        return DB::transaction(function () use ($shopId, $name, $clean, $isDefault, $scale) {
            $scale ??= new GradingScale;
            $scale->shop_id = $shopId;
            $scale->fill(['name' => trim($name), 'bands' => $clean]);
            $scale->is_default = $isDefault || ! GradingScale::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_default', true)->whereKeyNot($scale->id ?? 0)->exists();
            $scale->save();

            if ($scale->is_default) {
                GradingScale::withoutGlobalScopes()->where('shop_id', $shopId)->whereKeyNot($scale->id)->update(['is_default' => false]);
            }

            return $scale;
        });
    }

    public static function remove(GradingScale $scale): void
    {
        if ($scale->is_default) {
            throw ValidationException::withMessages(['scale' => 'Make another scale the default before removing this one.']);
        }

        // Classes using it go back to the default (the foreign key nulls them).
        $scale->delete();
    }

    /** A class's scale: its own, else the school's default, else the starter scale (unsaved). */
    public static function for(int $shopId, ?SchoolClass $class): GradingScale
    {
        if ($class?->grading_scale_id !== null) {
            $own = GradingScale::withoutGlobalScopes()->find($class->grading_scale_id);

            if ($own !== null) {
                return $own;
            }
        }

        return GradingScale::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_default', true)->first()
            ?? new GradingScale(['name' => 'Standard', 'bands' => GradingScale::STARTER, 'is_default' => true]);
    }

    public static function setForClass(SchoolClass $class, ?int $scaleId): void
    {
        if ($scaleId !== null && ! GradingScale::withoutGlobalScopes()->where('shop_id', $class->shop_id)->whereKey($scaleId)->exists()) {
            throw ValidationException::withMessages(['gradingScale' => 'Choose one of your scales.']);
        }

        $class->forceFill(['grading_scale_id' => $scaleId])->save();
    }

    public static function createStarter(int $shopId): void
    {
        if (GradingScale::withoutGlobalScopes()->where('shop_id', $shopId)->exists()) {
            return;
        }

        $scale = new GradingScale(['name' => 'Standard', 'bands' => GradingScale::STARTER, 'is_default' => true]);
        $scale->shop_id = $shopId;
        $scale->save();
    }
}
