<?php

use App\Actions\Timesheets;
use App\ReportQueries\StaffUtilisation;
use App\Support\ProjectScope;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * An agency's staff utilisation (StaffUtilisation): hours each person could
 * have worked against the hours logged, chargeable and not, and their load.
 * Not for a role that sees only its own projects: it shows everyone's hours.
 */
new #[Layout('layouts.app')] #[Title('Staff Utilisation')] class extends Component
{
    public string $from = '';
    public string $to = '';
    public string $hoursPerDay = '8';
    /** "6": Monday to Saturday; "5": Monday to Friday. */
    public string $week = '6';

    public function mount(): void
    {
        abort_if(ProjectScope::limited(Auth::user()), 403);
        $this->from = now()->startOfMonth()->toDateString();
        $this->to = now()->toDateString();
    }

    public function with(): array
    {
        $valid = fn (string $d) => (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) && strtotime($d) !== false;
        $to = $valid($this->to) ? $this->to : now()->toDateString();
        $from = $valid($this->from) && $this->from <= $to ? $this->from : CarbonImmutable::parse($to)->startOfMonth()->toDateString();
        // A year at most, counted back from the end.
        $from = max($from, CarbonImmutable::parse($to)->subDays(StaffUtilisation::MAX_DAYS - 1)->toDateString());
        $hours = is_numeric($this->hoursPerDay) && (float) $this->hoursPerDay > 0 && (float) $this->hoursPerDay <= 24 ? (float) $this->hoursPerDay : 8.0;
        $report = new StaffUtilisation($from, $to, $hours, $this->week === '5' ? [1, 2, 3, 4, 5] : [1, 2, 3, 4, 5, 6]);
        $rows = $report->rows();

        return ['rows' => $rows, 'totals' => $report->totals($rows), 'hours' => $hours];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="Hours each person could work, against what they logged">Staff Utilisation</x-ui.page-header>
    </x-slot>

    <x-ui.filter-bar :active="(int) filled($from) + (int) filled($to)">
        <x-ui.date-range />
        <x-ui.field label="Hours a day" name="hoursPerDay" for="utilHours">
            <x-ui.input wire:model.live.debounce.500ms="hoursPerDay" id="utilHours" type="number" min="1" max="24" step="0.5" class="w-24" />
        </x-ui.field>
        <x-ui.field label="Working week" name="week" for="utilWeek">
            <select wire:model.live="week" id="utilWeek" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                <option value="6">Mon to Sat</option>
                <option value="5">Mon to Fri</option>
            </select>
        </x-ui.field>
    </x-ui.filter-bar>

    <x-ui.stat-row>
        <x-ui.stat label="Utilised" :value="$totals['utilisation'] !== null ? $totals['utilisation'].'%' : '—'"
            :sub="Timesheets::format($totals['logged']).' of '.Timesheets::format($totals['available']).' hours'" tone="brand" />
        <x-ui.stat label="Chargeable" :value="$totals['billable'] !== null ? $totals['billable'].'%' : '—'" :sub="Timesheets::format($totals['chargeable']).' hours'" />
        <x-ui.stat label="Idle" :value="Timesheets::format($totals['idle']).' h'" sub="Available, not logged" />
    </x-ui.stat-row>

    @if ($rows === [])
        <x-ui.empty-state title="No active staff" description="Add your team under Payroll; the hours they log on Timesheets show here." />
    @else
        <x-ui.table :headers="['Staff', 'Logged', 'Chargeable', 'Idle', 'Load']" class="mt-6" data-utilisation>
            @foreach ($rows as $row)
                <tr wire:key="util-{{ $row['employee']->id }}" data-util-row="{{ $row['employee']->id }}">
                    <td class="px-4 py-2.5 text-sm">
                        <span class="font-semibold text-ink">{{ $row['employee']->name }}</span>
                        <span
                            class="block text-xs text-ink-faint">{{ $row['employee']->designation }}{{ $row['employee']->designation ? ' · ' : '' }}{{
                            Timesheets::format($row['available']) }} h available</span>
                    </td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ Timesheets::format($row['logged']) }} h
                        <span class="block text-xs text-ink-faint">{{ $row['utilisation'] !== null ? $row['utilisation'].'%' : '—' }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ Timesheets::format($row['chargeable']) }} h
                        <span
                            class="block text-xs text-ink-faint">{{ $row['billable'] !== null ? $row['billable'].'%' : '—' }}{{ $row['other'] > 0
                            ? ' · '.Timesheets::format($row['other']).' h not' : '' }}</span></td>
                    <td class="px-4 py-2.5 text-sm {{ $row['idle'] > 0 ? 'text-ink' : 'text-ink-faint' }}">{{ Timesheets::format($row['idle']) }} h</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['projects'] }} {{ \Illuminate\Support\Str::plural('project', $row['projects']) }}
                        <span class="block text-xs text-ink-faint">{{ $row['openTasks'] }} open {{ \Illuminate\Support\Str::plural('task', $row['openTasks']) }}</span></td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif
    <p
        class="mt-3 text-xs text-ink-faint">Available is working days times {{ rtrim(rtrim(number_format($hours, 1), '0'), '.') }} hours, from the day each person joined.
        Leave and public holidays aren't taken off.</p>
</div>
