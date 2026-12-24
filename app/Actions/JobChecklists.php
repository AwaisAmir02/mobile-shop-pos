<?php

namespace App\Actions;

use App\Enums\CheckResult;
use App\Models\ChecklistTemplate;
use App\Models\JobCard;
use App\Models\JobCardCheck;
use App\Models\Shop;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * A job card's inspection checklist: items copied from a ready-made list or
 * one the shop saved, then each marked OK, Fault or N/A with a note. The list
 * is the job's own, so editing a saved list never changes jobs already started.
 */
final class JobChecklists
{
    public const MAX_ITEMS = 60;

    /** Ready-made lists every workshop starts with, by name. */
    public const STARTERS = [
        'AC service' => [
            'Indoor filters cleaned', 'Indoor coil and blower cleaned', 'Outdoor coil cleaned', 'Drain pipe clear',
            'Gas pressure checked', 'Running current checked', 'Remote and display working', 'Cooling at the vent checked',
        ],
        'Vehicle check' => [
            'Engine oil level', 'Coolant level', 'Brake fluid', 'Brakes', 'Tyres and pressure', 'Battery', 'Lights and indicators',
            'Horn', 'Wipers', 'Belts and hoses', 'Body scratches and dents noted',
        ],
        'Bike check' => ['Engine oil level', 'Brakes', 'Chain slack and lube', 'Tyres and pressure', 'Lights and indicators', 'Horn', 'Clutch and gears', 'Battery'],
        'Appliance check' => ['Powers on', 'Body and panel damage noted', 'Plug and cable', 'Earthing', 'Runs a full cycle', 'Unusual noise or smell', 'Accessories received'],
    ];

    /** Saved lists first, then the ready-made ones not shadowed by a saved list of the same name. */
    public static function templates(Shop $shop): array
    {
        $own = ChecklistTemplate::withoutGlobalScopes()->where('shop_id', $shop->id)->orderBy('name')->get();

        return $own->mapWithKeys(fn ($t) => [$t->name => ['items' => $t->items, 'id' => $t->id]])->all()
            + collect(self::STARTERS)->map(fn ($items) => ['items' => $items, 'id' => null])->all();
    }

    /** Adds a list's items after any the job already has (an item already on it is skipped). */
    public static function apply(JobCard $job, array $items): int
    {
        return DB::transaction(function () use ($job, $items) {
            $have = $job->checks()->pluck('label')->map(fn ($l) => mb_strtolower($l))->all();
            $position = (int) $job->checks()->max('position');
            $added = 0;
            foreach ($items as $label) {
                $label = mb_substr(trim((string) $label), 0, 150);
                if ($label === '' || in_array(mb_strtolower($label), $have, true)) {
                    continue;
                }
                if ($job->checks()->count() >= self::MAX_ITEMS) {
                    throw ValidationException::withMessages(['newCheck' => 'A checklist keeps up to '.self::MAX_ITEMS.' items.']);
                }
                $job->checks()->create(['shop_id' => $job->shop_id, 'label' => $label, 'position' => ++$position]);
                $have[] = mb_strtolower($label);
                $added++;
            }

            return $added;
        });
    }

    public static function mark(JobCardCheck $check, ?CheckResult $result, ?string $note, ?int $userId): void
    {
        $note = trim((string) $note);
        $check->update([
            'result' => $result, 'note' => $note !== '' ? mb_substr($note, 0, 300) : null,
            'checked_by' => $result ? $userId : null, 'checked_at' => $result ? now() : null,
        ]);
    }

    /** Saves the job's list under a name to start other jobs from (replacing a saved list of that name). */
    public static function saveTemplate(JobCard $job, string $name): ChecklistTemplate
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > 80) {
            throw ValidationException::withMessages(['templateName' => 'Give the list a name (up to 80 characters).']);
        }
        $items = $job->checks()->pluck('label')->all();
        if ($items === []) {
            throw ValidationException::withMessages(['templateName' => 'Add some items first.']);
        }

        return ChecklistTemplate::withoutGlobalScopes()->updateOrCreate(['shop_id' => $job->shop_id, 'name' => $name], ['items' => $items]);
    }
}
