<?php

use App\Enums\HealthTool;
use App\ReportQueries\HealthReport;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/** Health report: OPD and IPD takings by department, and OPD by doctor, for a period (App\ReportQueries\HealthReport). */
new #[Layout('layouts.app')] #[Title('Health Report')] class extends Component
{
    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    public function mount(): void
    {
        $this->from = $this->from ?: now('Asia/Karachi')->startOfMonth()->toDateString();
        $this->to = $this->to ?: now('Asia/Karachi')->toDateString();
    }

    public function with(): array
    {
        $report = new HealthReport(Auth::user()->shop_id, $this->from, $this->to);
        $departments = $report->byDepartment();

        return [
            'departments' => $departments,
            'doctors' => $report->opdByDoctor(),
            'hospital' => Auth::user()->shop->usesTool(HealthTool::Admissions),
            'totals' => ['opd' => $departments->sum('opd'), 'ipd' => $departments->sum('ipd')],
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Takings from visits and admissions, from the bills">Health Report</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-end gap-3">
        <x-ui.field label="From" for="from"><x-ui.input type="date" wire:model.live="from" id="from" /></x-ui.field>
        <x-ui.field label="To" for="to"><x-ui.input type="date" wire:model.live="to" id="to" /></x-ui.field>
    </div>

    <div class="mb-4 grid gap-3 sm:grid-cols-2">
        <x-ui.stat label="OPD" :value="'Rs '.number_format($totals['opd'])" />
        @if ($hospital)
            <x-ui.stat label="IPD" :value="'Rs '.number_format($totals['ipd'])" />
        @endif
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        @if ($hospital)
            <x-ui.card class="p-5">
                <h3 class="mb-3 text-sm font-semibold text-ink">By department</h3>
                <x-ui.table :headers="['Department', 'OPD', 'IPD']" data-by-department>
                    @forelse ($departments as $row)
                        <tr><td class="px-3 py-2 text-sm">{{ $row->department ?? 'No department' }}</td>
                            <td class="px-3 py-2 text-sm">Rs {{ number_format($row->opd) }} <span class="text-xs text-ink-faint">· {{ $row->visits }} visits</span></td>
                            <td class="px-3 py-2 text-sm">Rs {{ number_format($row->ipd) }} <span class="text-xs text-ink-faint">· {{ $row->admissions }} admissions</span></td></tr>
                    @empty
                        <tr><td colspan="3" class="px-3 py-4 text-sm text-ink-faint">No bills in this period.</td></tr>
                    @endforelse
                </x-ui.table>
            </x-ui.card>
        @endif
        <x-ui.card class="p-5">
            <h3 class="mb-3 text-sm font-semibold text-ink">OPD by doctor</h3>
            <x-ui.table :headers="['Doctor', 'Visits', 'Billed']" data-by-doctor>
                @forelse ($doctors as $row)
                    <tr><td class="px-3 py-2 text-sm">{{ $row->doctor }}</td><td class="px-3 py-2 text-sm">{{ $row->visits }}</td><td class="px-3 py-2 text-sm">Rs {{ number_format($row->amount) }}</td></tr>
                @empty
                    <tr><td colspan="3" class="px-3 py-4 text-sm text-ink-faint">No visits billed in this period.</td></tr>
                @endforelse
            </x-ui.table>
            <p class="mt-2 text-xs text-ink-muted">Doctors' shares are on Staff Earnings.</p>
        </x-ui.card>
    </div>
</div>
