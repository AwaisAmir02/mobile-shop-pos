<?php

namespace App\Actions;

use App\Enums\EducationTool;
use App\Enums\NotificationStatus;
use App\Enums\StudentStatus;
use App\Models\ClassSection;
use App\Models\HomeworkEntry;
use App\Models\HomeworkNotice;
use App\Models\SectionSubject;
use App\Models\Shop;
use App\Models\Student;
use App\Models\Subject;
use App\Models\User;
use App\Services\WhatsApp\CustomerNotifications;
use App\Support\BatchExpiry;
use App\Support\ClassScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * The homework diary (EducationTool::Homework): a teacher writes the day's
 * homework for a section, one line per subject (what to do, by when, a note
 * for parents). Parents read it on their link behind the same code as
 * attendance and results (CustomerLedgerController), and Send to parents
 * messages each child's family once for that day (homework_diary), the Send
 * results pattern: marked before sending, never retried in a loop.
 *
 * A teacher limited to their own classes (ClassScope) writes only for their
 * sections, and only for the subjects they teach there, unless they are the
 * section's class teacher, who writes the whole diary.
 */
class Homework
{
    /** How many days of the diary a parent sees on their link. */
    public const PARENT_DAYS = 7;

    /** How far ahead a diary day may be written (a weekend's homework set on Friday for Monday is the latest usual case). */
    public const DAYS_AHEAD = 7;

    /**
     * @param  array{class_section_id: mixed, subject_id: mixed, set_on: mixed, due_on: mixed, work: mixed, note: mixed}  $fields
     */
    public static function save(?HomeworkEntry $entry, Shop $shop, User $user, array $fields): HomeworkEntry
    {
        $fields = array_map(fn ($v) => is_string($v) ? (trim($v) === '' ? null : trim($v)) : $v, $fields);
        $latest = CarbonImmutable::parse(BatchExpiry::today())->addDays(self::DAYS_AHEAD)->toDateString();

        $data = validator($fields, [
            'class_section_id' => ['required', Rule::exists('class_sections', 'id')->where('shop_id', $shop->id)],
            'subject_id' => ['nullable', Rule::exists('subjects', 'id')->where('shop_id', $shop->id)],
            'set_on' => ['required', 'date', 'before_or_equal:'.$latest],
            'due_on' => ['nullable', 'date', 'after_or_equal:set_on'],
            'work' => ['required', 'string', 'max:1000'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['work.required' => 'Write the homework.', 'due_on.after_or_equal' => 'It can\'t be due before the day it is set.'],
            ['class_section_id' => 'section', 'subject_id' => 'subject', 'set_on' => 'date', 'due_on' => 'due date'])->validate();
        $data += ['subject_id' => null, 'due_on' => null, 'note' => null];

        $sectionId = (int) $data['class_section_id'];
        $subjectId = $data['subject_id'] !== null ? (int) $data['subject_id'] : null;

        if (! ClassScope::allows($user, $sectionId) || ($entry !== null && ! ClassScope::allows($user, $entry->class_section_id))) {
            throw ValidationException::withMessages(['class_section_id' => 'You can write the diary only for your own classes.']);
        }

        if (! self::mayWrite($user, $sectionId, $subjectId)) {
            throw ValidationException::withMessages(['subject_id' => 'You can write homework only for the subjects you teach in this class.']);
        }

        $attributes = [
            'class_section_id' => $sectionId,
            'subject_id' => $subjectId,
            'set_on' => $data['set_on'],
            'due_on' => $data['due_on'],
            'work' => $data['work'],
            'note' => $data['note'],
        ];

        if ($entry !== null) {
            $entry->update($attributes);

            return $entry;
        }

        $entry = new HomeworkEntry($attributes + ['user_id' => $user->id]);
        $entry->shop_id = $shop->id;
        $entry->save();

        return $entry;
    }

    public static function delete(HomeworkEntry $entry, User $user): void
    {
        if (! ClassScope::allows($user, $entry->class_section_id) || ! self::mayWrite($user, $entry->class_section_id, $entry->subject_id)) {
            throw ValidationException::withMessages(['entry' => 'You can change only your own classes\' diary.']);
        }

        $entry->delete();
    }

    /** A limited teacher: their own subjects in the section, any subject as its class teacher; everyone else: anything. */
    public static function mayWrite(User $user, int $sectionId, ?int $subjectId): bool
    {
        if (! ClassScope::limited($user) || ClassScope::isClassTeacher($user, $sectionId)) {
            return true;
        }

        return $subjectId !== null && ClassScope::allowsSubject($user, $sectionId, $subjectId);
    }

    /** @return Collection<int, Subject> the subjects taught in a section, for the diary's subject list */
    public static function subjectsFor(int $sectionId): Collection
    {
        return SectionSubject::query()->with('subject')->where('class_section_id', $sectionId)->get()
            ->pluck('subject')->filter()->sortBy(fn ($s) => [$s->sort_order, $s->name])->values();
    }

    /** @return Collection<int, HomeworkEntry> a section's diary for one day, by subject */
    public static function day(int $sectionId, string $date): Collection
    {
        return HomeworkEntry::query()->with(['subject', 'user'])->where('class_section_id', $sectionId)->whereDate('set_on', $date)->orderBy('id')->get()
            ->sortBy(fn (HomeworkEntry $e) => [$e->subject?->sort_order ?? -1, $e->subjectLabel()])->values();
    }

    public static function canSend(Shop $shop): bool
    {
        return (bool) $shop->whatsapp_messaging_enabled && (bool) $shop->school_alerts_enabled && $shop->usesTool(EducationTool::Homework);
    }

    /**
     * Sends a section's diary for a day to each child's family that hasn't had
     * it yet: one message per child, naming the subjects, with the family's
     * link to read it. Entries added later are on the link; nobody is sent
     * the same day twice.
     *
     * @return array{sent: int, failed: int, skipped: int}
     */
    public static function send(ClassSection $section, string $date, CustomerNotifications $notifications): array
    {
        $shop = Shop::findOrFail($section->shop_id);

        if (! self::canSend($shop)) {
            throw ValidationException::withMessages(['send' => 'Turn on Customer Messages and school alerts to send the diary on WhatsApp. Parents can still read it on their link.']);
        }

        $entries = HomeworkEntry::withoutGlobalScopes()->where('class_section_id', $section->id)->whereDate('set_on', $date)->get();

        if ($entries->isEmpty()) {
            throw ValidationException::withMessages(['send' => 'Write the day\'s homework first.']);
        }

        $result = ['sent' => 0, 'failed' => 0, 'skipped' => 0];
        $already = HomeworkNotice::withoutGlobalScopes()->where('class_section_id', $section->id)->whereDate('set_on', $date)->pluck('student_id')->flip();

        DB::transaction(fn () => HomeworkEntry::withoutGlobalScopes()->whereIn('id', $entries->pluck('id'))->whereNull('notified_at')->update(['notified_at' => now()]));

        foreach (Student::withoutGlobalScopes()->where('class_section_id', $section->id)->where('status', StudentStatus::Active->value)->orderBy('id')->get() as $student) {
            if ($already->has($student->id)) {
                $result['skipped']++;

                continue;
            }

            // Marked before sending, so a failure is logged in Customer Messages and never retried in a loop.
            $notice = HomeworkNotice::withoutGlobalScopes()->firstOrCreate(
                ['student_id' => $student->id, 'class_section_id' => $section->id, 'set_on' => $date],
                ['shop_id' => $section->shop_id, 'notified_at' => now()],
            );

            try {
                $notifications->homeworkDiary($notice)->status === NotificationStatus::Sent ? $result['sent']++ : $result['failed']++;
            } catch (Throwable $e) {
                report($e);
                $result['failed']++;
            }
        }

        return $result;
    }

    /** "Maths, English and Urdu": the day's subjects, for the message. */
    public static function subjectsText(Collection $entries): string
    {
        $names = $entries->map(fn (HomeworkEntry $e) => $e->subjectLabel())->unique()->values();

        return $names->count() > 1 ? $names->slice(0, -1)->implode(', ').' and '.$names->last() : (string) $names->first();
    }

    /**
     * A child's diary for their parents: the last few days of their section's
     * homework, newest day first.
     *
     * @return Collection<string, Collection<int, HomeworkEntry>> date => entries
     */
    public static function forParent(Student $student): Collection
    {
        if ($student->class_section_id === null) {
            return collect();
        }

        $today = CarbonImmutable::parse(BatchExpiry::today());

        return HomeworkEntry::withoutGlobalScopes()->with(['subject' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('class_section_id', $student->class_section_id)
            ->whereBetween('set_on', [$today->subDays(self::PARENT_DAYS - 1)->toDateString(), $today->addDays(self::DAYS_AHEAD)->toDateString()])
            ->orderByDesc('set_on')->orderBy('id')->get()
            ->groupBy(fn (HomeworkEntry $e) => $e->set_on->toDateString());
    }
}
