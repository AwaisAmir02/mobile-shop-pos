<?php

namespace App\Actions;

use App\Enums\CateringEquipmentSource;
use App\Enums\CateringStatus;
use App\Models\CateringEvent;
use App\Models\CateringEventEquipment;
use App\Models\CateringEventStaff;
use App\Models\Employee;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Running a catering event: who works it and when they arrive, what it takes
 * along (the caterer's own or rented, from whom, at what cost, and whether
 * it came back) and the timings of the day. All of it goes on the event
 * sheet (BEO, CateringBeoPdfService). The costs typed here are shown on the
 * event only: staff are paid through payroll and rentals through expenses.
 */
class CateringCrew
{
    public const MAX_ROWS = 60;

    /** @param  list<array{employee_id?: mixed, name?: ?string, role?: ?string, arrive_at?: ?string, cost?: mixed}>  $rows */
    public static function saveStaff(CateringEvent $event, array $rows): void
    {
        self::assertEditable($event);
        $rows = self::filled($rows, ['employee_id', 'name']);
        $items = [];

        foreach ($rows as $i => $row) {
            $employee = blank($row['employee_id'] ?? null) ? null
                : (Employee::withoutGlobalScopes()->where('shop_id', $event->shop_id)->find((int) $row['employee_id'])
                    ?? throw ValidationException::withMessages(["staff.{$i}.employee_id" => 'Choose one of your staff.']));
            $name = filled($row['name'] ?? null) ? mb_substr(trim((string) $row['name']), 0, 120) : $employee?->name;
            $items[] = [
                'employee_id' => $employee?->id, 'name' => $name,
                'role' => filled($row['role'] ?? null) ? mb_substr(trim((string) $row['role']), 0, 60) : $employee?->designation,
                'arrive_at' => self::time($row['arrive_at'] ?? null, "staff.{$i}.arrive_at"),
                'cost' => self::money($row['cost'] ?? null, "staff.{$i}.cost"),
            ];
        }

        DB::transaction(function () use ($event, $items) {
            CateringEventStaff::withoutGlobalScopes()->where('catering_event_id', $event->id)->delete();

            foreach ($items as $item) {
                CateringEventStaff::create($item + ['shop_id' => $event->shop_id, 'catering_event_id' => $event->id]);
            }
        });
    }

    /**
     * Rows already marked back keep that mark when they are saved unchanged.
     *
     * @param  list<array{id?: mixed, item?: ?string, quantity?: mixed, source?: ?string, supplier?: ?string, cost?: mixed}>  $rows
     */
    public static function saveEquipment(CateringEvent $event, array $rows): void
    {
        self::assertEditable($event);
        $rows = self::filled($rows, ['item']);
        $returned = CateringEventEquipment::withoutGlobalScopes()->where('catering_event_id', $event->id)->pluck('returned_at', 'id');
        $items = [];

        foreach ($rows as $i => $row) {
            $quantity = (string) ($row['quantity'] ?? '');
            $source = CateringEquipmentSource::tryFrom((string) ($row['source'] ?? '')) ?? CateringEquipmentSource::Own;

            if (! ctype_digit($quantity) || (int) $quantity < 1 || (int) $quantity > 100000) {
                throw ValidationException::withMessages(["equipment.{$i}.quantity" => 'How many? A whole number.']);
            }

            $items[] = [
                'item' => mb_substr(trim((string) $row['item']), 0, 120), 'quantity' => (int) $quantity, 'source' => $source,
                'supplier' => $source === CateringEquipmentSource::Rented && filled($row['supplier'] ?? null) ? mb_substr(trim((string) $row['supplier']), 0, 120) : null,
                'cost' => self::money($row['cost'] ?? null, "equipment.{$i}.cost"),
                'returned_at' => $returned[(int) ($row['id'] ?? 0)] ?? null,
            ];
        }

        DB::transaction(function () use ($event, $items) {
            CateringEventEquipment::withoutGlobalScopes()->where('catering_event_id', $event->id)->delete();

            foreach ($items as $item) {
                CateringEventEquipment::create($item + ['shop_id' => $event->shop_id, 'catering_event_id' => $event->id]);
            }
        });
    }

    /** Ticked back after the event, or unticked. Allowed once billed too: equipment comes back after the bill. */
    public static function markReturned(CateringEventEquipment $equipment, bool $returned): void
    {
        $equipment->update(['returned_at' => $returned ? now() : null]);
    }

    /** @param  list<array{time?: ?string, what?: ?string}>  $rows */
    public static function saveSchedule(CateringEvent $event, array $rows): void
    {
        self::assertEditable($event);
        $schedule = [];

        foreach (self::filled($rows, ['what']) as $i => $row) {
            $schedule[] = [
                'time' => self::time($row['time'] ?? null, "schedule.{$i}.time") ?? throw ValidationException::withMessages(["schedule.{$i}.time" => 'When?']),
                'what' => mb_substr(trim((string) $row['what']), 0, 160),
            ];
        }

        usort($schedule, fn (array $a, array $b) => strcmp($a['time'], $b['time']));
        $event->update(['schedule' => $schedule === [] ? null : $schedule]);
    }

    /** What the staff and equipment typed for it come to. @return array{staff: float, equipment: float, rented: float} */
    public static function costs(CateringEvent $event): array
    {
        $equipment = $event->equipment;

        return [
            'staff' => round((float) $event->staff->sum('cost'), 2),
            'equipment' => round((float) $equipment->sum('cost'), 2),
            'rented' => round((float) $equipment->where('source', CateringEquipmentSource::Rented)->sum('cost'), 2),
        ];
    }

    protected static function assertEditable(CateringEvent $event): void
    {
        if ($event->status === CateringStatus::Cancelled) {
            throw ValidationException::withMessages(['event' => 'This event was cancelled.']);
        }
    }

    /** @return array<int, array<string, mixed>> rows with something in one of $keys, at most MAX_ROWS, their own indexes kept */
    protected static function filled(array $rows, array $keys): array
    {
        $rows = array_filter(array_values($rows), fn ($row) => collect($keys)->contains(fn (string $key) => filled($row[$key] ?? null)));

        if (count($rows) > self::MAX_ROWS) {
            throw ValidationException::withMessages(['event' => 'At most '.self::MAX_ROWS.' rows.']);
        }

        return $rows;
    }

    protected static function time(mixed $value, string $key): ?string
    {
        if (blank($value)) {
            return null;
        }

        if (! preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', (string) $value)) {
            throw ValidationException::withMessages([$key => 'A time like 18:30.']);
        }

        return (string) $value;
    }

    protected static function money(mixed $value, string $key): ?float
    {
        if (blank($value)) {
            return null;
        }

        if (! is_numeric($value) || (float) $value < 0 || (float) $value > 10000000) {
            throw ValidationException::withMessages([$key => 'Enter an amount, or leave it blank.']);
        }

        return round((float) $value, 2);
    }
}
