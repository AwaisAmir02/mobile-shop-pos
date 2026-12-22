<?php

namespace App\Actions;

use App\Enums\CheckKind;
use App\Models\InspectionCheck;
use Illuminate\Support\Collection;
use Illuminate\Validation\ValidationException;

/** Answers to a product's checks, kept as each check stood, so a later change to the plan leaves old inspections alone. */
final class InspectionResults
{
    public const PASS = 'pass';

    public const FAIL = 'fail';

    /**
     * @param  Collection<int, InspectionCheck>  $checks
     * @param  array<int|string, mixed>  $answers  check id => 'pass' / 'fail', or what was measured
     * @return list<array{name: string, kind: string, limits: string, value: string, passed: bool}>
     */
    public static function check(Collection $checks, array $answers): array
    {
        $results = [];

        foreach ($checks as $check) {
            $answer = trim((string) ($answers[$check->id] ?? ''));
            $key = 'results.'.$check->id;

            if ($check->kind === CheckKind::PassFail) {
                if (! in_array($answer, [self::PASS, self::FAIL], true)) {
                    throw ValidationException::withMessages([$key => 'Say whether '.$check->name.' passed.']);
                }

                $passed = $answer === self::PASS;
                $value = $passed ? 'Pass' : 'Fail';
            } else {
                if (! is_numeric($answer) || abs((float) $answer) > 9999999999) {
                    throw ValidationException::withMessages([$key => 'Enter what '.$check->name.' measured.']);
                }

                $measured = round((float) $answer, 4);
                $passed = ($check->min === null || $measured >= $check->min) && ($check->max === null || $measured <= $check->max);
                $value = rtrim(rtrim(number_format($measured, 4, '.', ''), '0'), '.').($check->unit !== null ? ' '.$check->unit : '');
            }

            $results[] = ['name' => $check->name, 'kind' => $check->kind->value, 'limits' => $check->limits(), 'value' => $value, 'passed' => $passed];
        }

        return $results;
    }
}
