<?php

namespace App\Actions;

use App\Models\BodyMeasurement;
use App\Models\Customer;
use App\Models\WorkoutPlan;
use App\Support\PhoneNumber;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * A gym or personal-training member's progress: dated body measurements and
 * the workout plans their trainer wrote. Plans are free text; a new plan does
 * not replace an old one, the newest by start date is simply the current one.
 */
class MemberProgress
{
    /** Records a set of measurements, or corrects one. At least one measurement is needed. */
    public static function saveMeasurement(Customer $customer, array $input, ?BodyMeasurement $row = null): BodyMeasurement
    {
        $rules = ['measured_on' => ['required', 'date', 'before_or_equal:today'], 'note' => ['nullable', 'string', 'max:500']];
        foreach (array_keys(BodyMeasurement::FIELDS) as $field) {
            $rules[$field] = ['nullable', 'numeric', 'min:0', $field === 'body_fat_pct' ? 'max:80' : 'max:500'];
        }
        $data = Validator::make($input, $rules, [], self::labels())->validate();

        $values = collect(array_keys(BodyMeasurement::FIELDS))->mapWithKeys(fn ($f) => [$f => self::number($data[$f] ?? null)]);
        if ($values->filter(fn ($v) => $v !== null)->isEmpty()) {
            throw ValidationException::withMessages(['weight_kg' => 'Enter at least one measurement.']);
        }

        $attributes = $values->all() + ['measured_on' => $data['measured_on'], 'note' => trim((string) ($data['note'] ?? '')) ?: null];
        if ($row !== null) {
            $row->update($attributes);

            return $row;
        }

        return BodyMeasurement::create($attributes + ['customer_id' => $customer->id, 'user_id' => Auth::id()]);
    }

    /** Writes a new plan, or corrects one. The trainer must be one of the shop's staff. */
    public static function savePlan(Customer $customer, array $input, ?WorkoutPlan $plan = null): WorkoutPlan
    {
        $data = Validator::make($input, [
            'title' => ['required', 'string', 'max:120'],
            'starts_on' => ['required', 'date'],
            'workout' => ['required', 'string', 'max:5000'],
            'diet' => ['nullable', 'string', 'max:3000'],
            'employee_id' => ['nullable', 'integer', Rule::exists('employees', 'id')->where('shop_id', $customer->shop_id)],
        ], [], ['employee_id' => 'trainer', 'starts_on' => 'start date'])->validate();

        $attributes = [
            'title' => trim($data['title']), 'starts_on' => $data['starts_on'], 'workout' => trim($data['workout']),
            'diet' => trim((string) ($data['diet'] ?? '')) ?: null, 'employee_id' => $data['employee_id'] ?? null,
        ];
        if ($plan !== null) {
            $plan->update($attributes);

            return $plan;
        }

        return WorkoutPlan::create($attributes + ['customer_id' => $customer->id, 'user_id' => Auth::id()]);
    }

    /** The member's current plan: the newest that has started, or failing that the next one. */
    public static function currentPlan(Customer $customer): ?WorkoutPlan
    {
        $plans = WorkoutPlan::query()->where('customer_id', $customer->id);

        return (clone $plans)->whereDate('starts_on', '<=', today())->orderByDesc('starts_on')->orderByDesc('id')->first()
            ?? $plans->orderBy('starts_on')->orderBy('id')->first();
    }

    /**
     * For each measured field: the first and latest reading and the change between
     * them. Fields measured fewer than twice are left out.
     *
     * @param  Collection<int, BodyMeasurement>  $rows  oldest first
     * @return array<string, array{label: string, unit: string, first: float, latest: float, change: float}>
     */
    public static function changes(Collection $rows): array
    {
        $out = [];
        foreach (BodyMeasurement::FIELDS as $field => [$label, $unit]) {
            $readings = $rows->pluck($field)->filter(fn ($v) => $v !== null)->values();
            if ($readings->count() < 2) {
                continue;
            }
            $out[$field] = [
                'label' => $label, 'unit' => $unit, 'first' => $readings->first(), 'latest' => $readings->last(),
                'change' => round($readings->last() - $readings->first(), 2),
            ];
        }

        return $out;
    }

    /** The plan as a WhatsApp message to the member. */
    public static function shareText(WorkoutPlan $plan, Customer $customer, string $shopName): string
    {
        return collect([
            "Assalam o Alaikum {$customer->name}, your plan from {$shopName}:",
            "*{$plan->title}* (from {$plan->starts_on->format('d M Y')})".($plan->trainer ? ", trainer {$plan->trainer->name}" : ''),
            $plan->workout,
            $plan->diet ? "*Diet*\n{$plan->diet}" : null,
        ])->filter()->implode("\n\n");
    }

    /** A wa.me link with the plan, to the member's number when they have one. */
    public static function shareUrl(WorkoutPlan $plan, Customer $customer, string $shopName): string
    {
        $phone = $customer->phone ? ltrim((string) PhoneNumber::normalize($customer->phone), '+') : '';

        return 'https://wa.me/'.$phone.'?text='.rawurlencode(self::shareText($plan, $customer, $shopName));
    }

    private static function number(mixed $value): ?float
    {
        return $value === null || $value === '' ? null : round((float) $value, 2);
    }

    /** @return array<string, string> */
    private static function labels(): array
    {
        return collect(BodyMeasurement::FIELDS)->map(fn ($f) => strtolower($f[0]))->all() + ['measured_on' => 'date'];
    }
}
