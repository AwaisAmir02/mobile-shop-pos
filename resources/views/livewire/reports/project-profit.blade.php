<?php

use App\ReportQueries\ProjectProfitReport;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** An agency's project profitability (Company group P2, ProjectProfitReport), and its retainers'. */
new #[Layout('layouts.app')] #[Title('Project Profit')] class extends Component
{
    #[Url(as: 'show', except: 'active')]
    public string $show = 'active';

    public function with(): array
    {
        $report = new ProjectProfitReport($this->show);
        $rows = $report->rows();

        $retainers = $report->retainers();

        return ['rows' => $rows, 'retainers' => $retainers, 'totals' => $report->totals(array_merge($rows, $retainers))];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('reports.index') }}" back-label="Reports" subtitle="What each project billed, against the staff time and expenses it took">Project Profit</x-ui.page-header>
    </x-slot>

    <div class="mb-4">
        <x-ui.segmented name="show" wire:model.live="show" :options="['active' => 'Active', 'closed' => 'Completed & cancelled', 'all' => 'All']" label="Show" class="max-w-lg" />
    </div>

    <x-ui.stat-row>
        <x-ui.stat label="Billed" :value="'Rs '.number_format($totals['billed'], 2)" sub="Before sales tax, with exchange gains and losses" tone="brand" />
        <x-ui.stat label="Staff time" :value="'Rs '.number_format($totals['labour'], 2)" :sub="rtrim(rtrim(number_format($totals['hours'], 2), '0'), '.').' hours'" />
        <x-ui.stat label="Expenses" :value="'Rs '.number_format($totals['expenses'], 2)" />
        <x-ui.stat label="Profit" :value="'Rs '.number_format($totals['profit'], 2)" />
    </x-ui.stat-row>

    @if ($retainers !== [])
        <x-ui.table :headers="['Retainer', 'Billed', 'Hours', 'Staff time', 'Expenses', 'Profit', 'Margin']" class="mt-6" data-retainer-profit-report>
            @foreach ($retainers as $row)
                <tr wire:key="retainer-profit-{{ $row['retainer']->id }}">
                    <td class="px-4 py-2.5 text-sm text-ink"><a href="{{ route('retainers.index') }}" wire:navigate class="font-semibold text-link">{{ $row['retainer']->name }}</a><span class="block text-xs text-ink-faint">{{ $row['retainer']->customer?->business_name ?: $row['retainer']->customer?->name }} · {{ $row['retainer']->status->label() }}</span></td>
                    @include('livewire.reports.partials.profit-cells')
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    @if ($rows === [])
        <x-ui.empty-state title="No projects here" description="Projects, the hours logged on them and expenses tagged to them show here." />
    @else
        <x-ui.table :headers="['Project', 'Billed', 'Hours', 'Staff time', 'Expenses', 'Profit', 'Margin']" class="mt-6" data-project-profit-report>
            @foreach ($rows as $row)
                <tr wire:key="profit-{{ $row['project']->id }}">
                    <td class="px-4 py-2.5 text-sm text-ink"><a href="{{ route('projects.show', $row['project']) }}" wire:navigate class="font-semibold text-link">{{ $row['project']->name }}</a><span class="block text-xs text-ink-faint">{{ $row['project']->reference() }} · {{ $row['project']->customer?->business_name ?: $row['project']->customer?->name }}</span></td>
                    @include('livewire.reports.partials.profit-cells')
                </tr>
            @endforeach
        </x-ui.table>
    @endif
</div>
