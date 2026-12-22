<?php

namespace App\Support;

use App\Actions\MaintenanceJobs;
use App\Enums\ServiceTradeTool;
use App\Models\Shop;
use App\Models\StaffPunch;
use App\Models\WorkCentre;
use App\Models\WorkCentreClosure;
use Carbon\CarbonImmutable;
use Carbon\CarbonPeriod;
use Illuminate\Support\Collection;

/**
 * What each work centre can work, day by day, in minutes: its hours on the
 * days it works, nothing on a day it or the factory is shut or it is down
 * for maintenance, and less when it is short of people. People come from
 * staff attendance where the shop records it and the centre has its staff
 * named (the punches of that day, up to today; the named staff after today,
 * and today until anyone punches); otherwise from the centre's usual headcount.
 */
final class CapacityCalendar
{
    /**
     * @param  Collection<int, WorkCentre>  $centres  with staff loaded
     * @return array<int, array<string, array{minutes: float, people: int, closed: ?string}>> centre id => date => the day
     */
    public static function days(Shop $shop, Collection $centres, string $from, string $to): array
    {
        $dates = array_map(fn ($day) => $day->toDateString(), iterator_to_array(CarbonPeriod::create($from, $to)));
        $closures = WorkCentreClosure::withoutGlobalScopes()->where('shop_id', $shop->id)->whereBetween('closed_on', [$from, $to])->get();
        $shut = [];

        foreach ($closures as $closure) {
            $shut[$closure->work_centre_id ?? 0][$closure->closed_on->toDateString()] = $closure->reason ?? 'Shut';
        }

        // A machine down for maintenance or a breakdown works no hours those days.
        foreach (MaintenanceJobs::downtime($shop, $from, $to) as $centreId => $downDays) {
            foreach ($downDays as $date => $why) {
                $shut[$centreId][$date] ??= $why;
            }
        }

        $present = $shop->usesTool(ServiceTradeTool::StaffAttendance) ? self::present($shop->id, $centres, $from, $to) : null;
        $today = BatchExpiry::today();
        $days = [];

        foreach ($centres as $centre) {
            $staff = $centre->staff->modelKeys();

            foreach ($dates as $date) {
                $closed = $shut[0][$date] ?? $shut[$centre->id][$date] ?? (! $centre->worksOn(CarbonImmutable::parse($date)->isoWeekday()) ? 'Not a working day' : null);
                $people = $centre->usualPeople();

                if ($present !== null && $staff !== []) {
                    $here = count(array_intersect($staff, $present[$date] ?? []));
                    $people = $date > $today || ($date === $today && $here === 0) ? count($staff) : $here;
                }

                $share = $centre->crew > 0 ? min(1, $people / $centre->crew) : 1;
                $days[$centre->id][$date] = ['minutes' => $closed !== null ? 0.0 : round($centre->hours_per_day * 60 * $share, 2), 'people' => $people, 'closed' => $closed];
            }
        }

        return $days;
    }

    /** @return array<string, list<int>> date => employees with a punch that day, up to today */
    private static function present(int $shopId, Collection $centres, string $from, string $to): array
    {
        $employees = $centres->flatMap(fn (WorkCentre $centre) => $centre->staff->modelKeys())->unique()->values()->all();
        $to = min($to, BatchExpiry::today());

        if ($employees === [] || $to < $from) {
            return [];
        }

        $present = [];
        StaffPunch::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('employee_id', $employees)
            ->whereBetween('punched_at', [CarbonImmutable::parse($from, 'Asia/Karachi')->startOfDay()->utc(), CarbonImmutable::parse($to, 'Asia/Karachi')->endOfDay()->utc()])
            ->get(['employee_id', 'punched_at'])
            ->each(function (StaffPunch $punch) use (&$present) {
                $present[$punch->punched_at->copy()->timezone('Asia/Karachi')->toDateString()][] = (int) $punch->employee_id;
            });

        return array_map(fn (array $ids) => array_values(array_unique($ids)), $present);
    }
}
