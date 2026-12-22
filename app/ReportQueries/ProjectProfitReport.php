<?php

namespace App\ReportQueries;

use App\Actions\Projects;
use App\Actions\Retainers;
use App\Enums\ProjectStatus;
use App\Enums\RetainerStatus;
use App\Models\Project;
use App\Models\Retainer;
use App\Support\ProjectScope;

/**
 * An agency's projects and what each made (Company group P2), over its whole
 * life rather than a period: billed milestones (rupees, before sales tax,
 * with any exchange gain or loss on their payments) against staff time and
 * tagged expenses. Each row is Projects::profit(), the figure on the project
 * page, so the two can't disagree.
 */
class ProjectProfitReport
{
    public function __construct(protected string $show = 'active') {}

    /** @return list<array{project: Project, billed: float, exchange: float, hours: float, labour: float, expenses: float, profit: float, margin: ?float}> */
    public function rows(): array
    {
        return ProjectScope::apply(Project::query(), auth()->user())->with('customer')
            ->when($this->show === 'active', fn ($q) => $q->where('status', ProjectStatus::Active->value), fn ($q) => $q->when($this->show === 'closed', fn ($q) => $q->where('status', '!=', ProjectStatus::Active->value)))
            ->orderByDesc('number')->limit(300)->get()
            ->map(fn (Project $project) => ['project' => $project] + Projects::profit($project))
            ->all();
    }

    /** Retainers the same way (Retainers::profit). "Active" is one that hasn't ended. */
    public function retainers(): array
    {
        if (! ProjectScope::seesRetainers(auth()->user())) {
            return [];
        }

        return Retainer::query()->with('customer')
            ->when($this->show !== 'all', fn ($q) => $q->where('status', $this->show === 'active' ? '!=' : '=', RetainerStatus::Ended->value))
            ->orderBy('name')->limit(300)->get()
            ->map(fn (Retainer $retainer) => ['retainer' => $retainer] + Retainers::profit($retainer))
            ->all();
    }

    /** @return array{billed: float, labour: float, expenses: float, profit: float, hours: float} */
    public function totals(array $rows): array
    {
        $sum = fn (string $key) => round((float) array_sum(array_column($rows, $key)), 2);

        return ['billed' => round($sum('billed') + $sum('exchange'), 2), 'labour' => $sum('labour'), 'expenses' => $sum('expenses'), 'profit' => $sum('profit'), 'hours' => $sum('hours')];
    }
}
