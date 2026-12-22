<?php

namespace App\Support;

use App\Enums\CompanyTool;
use App\Enums\ShopScreen;
use App\Models\Employee;
use App\Models\Project;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

/**
 * What a signed-in user may see of an agency's projects: the questions every
 * project screen asks. The ClassScope pattern: not memoized, since a team can
 * change between requests in the same process.
 *
 * - Which projects: all of them, unless their role is marked "Only their own
 *   projects" (roles.own_projects_only). Then only those whose team
 *   (project_members) has their staff record in it, through
 *   employees.user_id. Someone on no team sees none, never everything.
 * - Money (what is billed, received and owed, and billing itself): Sales
 *   access. The Projects permission alone shows the work, not the amounts.
 * - Staff cost (an hour's cost, a project's staff cost and so its profit):
 *   Payroll access, as anywhere else pay is shown.
 */
class ProjectScope
{
    public static function limited(?User $user): bool
    {
        return $user !== null && ! $user->is_owner && ($user->role?->own_projects_only ?? false);
    }

    /** @return list<int>|null project ids this user may see, or null for all of them */
    public static function idsFor(?User $user): ?array
    {
        if (! self::limited($user)) {
            return null;
        }

        return DB::table('project_members')
            ->whereIn('employee_id', Employee::withoutGlobalScopes()->where('shop_id', $user->shop_id)->where('user_id', $user->id)->select('id'))
            ->orderBy('project_id')
            ->pluck('project_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    public static function allows(?User $user, Project|int|null $project): bool
    {
        $ids = self::idsFor($user);
        $id = $project instanceof Project ? $project->id : $project;

        return $ids === null || ($id !== null && in_array($id, $ids, true));
    }

    /** Limits a query on projects (or, with $column, on a table that names one). */
    public static function apply(Builder $query, ?User $user, string $column = 'id'): Builder
    {
        $ids = self::idsFor($user);

        return $ids === null ? $query : $query->whereIn($column, $ids);
    }

    /** Retainers have no team, so a role limited to its own projects sees none of them. */
    public static function seesRetainers(?User $user): bool
    {
        return $user !== null && ! self::limited($user) && (bool) $user->shop?->usesTool(CompanyTool::Retainers);
    }

    public static function seesMoney(?User $user): bool
    {
        return (bool) $user?->hasAccessTo(ShopScreen::Sales);
    }

    public static function seesCosts(?User $user): bool
    {
        return $user !== null && ($user->is_owner || $user->hasAccessTo(ShopScreen::Payroll));
    }
}
