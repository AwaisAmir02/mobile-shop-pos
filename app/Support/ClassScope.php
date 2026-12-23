<?php

namespace App\Support;

use App\Models\Batch;
use App\Models\ClassSection;
use App\Models\Employee;
use App\Models\SectionSubject;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * Which classes a signed-in user may see on the education screens: the one
 * question each of them asks. Not memoized: assignments can change between
 * requests in the same process (tests, queue workers), and it is one query.
 *
 * Screen access stays with roles (ShopScreen). On top of it, a role marked
 * "Only their own classes" (roles.own_classes_only, for teachers) limits its
 * users to the sections their staff record teaches, through employees.user_id:
 * as the class teacher (class_section_teacher) or by teaching any subject in
 * it (section_subjects). Marks are narrower still: only their own subjects
 * (subjectIdsFor), and in an academy only their own batches (batchIdsFor).
 * The owner, and every other role, sees all. A teacher with nothing assigned
 * sees none, never everything.
 */
class ClassScope
{
    /** @return list<int>|null section ids this user may see, or null for all of them */
    public static function sectionIdsFor(?User $user): ?array
    {
        if (! self::isLimited($user)) {
            return null;
        }

        $employees = self::employeeIds($user);

        return ClassSection::withoutGlobalScopes()
            ->where(fn ($q) => $q
                ->whereIn('id', fn ($s) => $s->select('class_section_id')->from('class_section_teacher')->whereIn('employee_id', $employees))
                ->orWhereIn('id', fn ($s) => $s->select('class_section_id')->from('section_subjects')->whereIn('employee_id', $employees)))
            ->orderBy('id')
            ->pluck('id')
            ->all();
    }

    /**
     * The subjects this user may enter marks for in a section, or null for all.
     *
     * @return list<int>|null
     */
    public static function subjectIdsFor(?User $user, int $sectionId): ?array
    {
        if (! self::isLimited($user)) {
            return null;
        }

        return SectionSubject::withoutGlobalScopes()
            ->where('class_section_id', $sectionId)
            ->whereIn('employee_id', self::employeeIds($user))
            ->orderBy('subject_id')
            ->pluck('subject_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /** @return list<int>|null batch ids this user teaches, or null for all */
    public static function batchIdsFor(?User $user): ?array
    {
        if (! self::isLimited($user)) {
            return null;
        }

        return Batch::withoutGlobalScopes()->whereIn('employee_id', self::employeeIds($user))->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    public static function limited(?User $user): bool
    {
        return self::isLimited($user);
    }

    public static function allows(?User $user, ?int $sectionId): bool
    {
        $ids = self::sectionIdsFor($user);

        return $ids === null || ($sectionId !== null && in_array($sectionId, $ids, true));
    }

    /** Whether this user may enter marks for this subject in this section. */
    public static function allowsSubject(?User $user, int $sectionId, int $subjectId): bool
    {
        $ids = self::subjectIdsFor($user, $sectionId);

        return $ids === null || in_array($subjectId, $ids, true);
    }

    /** Whether this user's staff record is a class teacher of the section (class_section_teacher), not just a subject teacher in it. */
    public static function isClassTeacher(?User $user, int $sectionId): bool
    {
        return $user !== null && DB::table('class_section_teacher')->where('class_section_id', $sectionId)
            ->whereIn('employee_id', self::employeeIds($user))->exists();
    }

    public static function allowsBatch(?User $user, int $batchId): bool
    {
        $ids = self::batchIdsFor($user);

        return $ids === null || in_array($batchId, $ids, true);
    }

    /** Limits a query on a table with a class_section_id column. */
    public static function apply(Builder $query, ?User $user, string $column = 'class_section_id'): Builder
    {
        $ids = self::sectionIdsFor($user);

        return $ids === null ? $query : $query->whereIn($column, $ids);
    }

    protected static function isLimited(?User $user): bool
    {
        return $user !== null && ! $user->is_owner && ($user->role?->own_classes_only ?? false);
    }

    protected static function employeeIds(User $user): \Illuminate\Database\Query\Builder|Builder
    {
        return Employee::withoutGlobalScopes()->where('shop_id', $user->shop_id)->where('user_id', $user->id)->select('id');
    }
}
