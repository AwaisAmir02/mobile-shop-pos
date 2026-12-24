<?php

use App\Actions\InpatientCharts;
use App\Actions\MedicationRecord;
use App\Models\Admission;
use App\Models\BedStay;
use App\Models\InpatientVital;
use App\Models\MedicationOrder;
use App\Models\Patient;
use App\Models\Ward;
use App\Support\PatientScope;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The nursing station: every patient in a bed now, by ward, with the doses
 * due and overdue on their medicine chart and when their vitals were last
 * taken (flagged past the ward's interval: hourly in an ICU). Opening a
 * patient opens their chart. A doctor limited to their own patients sees
 * theirs only. No polling: clinical screens never refresh themselves, or the
 * idle sign-out would never come; the Refresh button reloads.
 */
new #[Layout('layouts.app')] #[Title('Nursing station')] class extends Component
{
    #[Url]
    public string $ward = '';

    public function with(): array
    {
        $user = Auth::user();
        $admissions = Admission::query()->open()->with('patient:id,name,mr_no,allergies', 'employee:id,name')
            ->when(PatientScope::isLimited($user), fn ($q) => $q->whereIn('patient_id', PatientScope::apply(Patient::query()->select('patients.id'), $user)))
            ->orderBy('admitted_at')->get();
        $ids = $admissions->pluck('id');
        $stays = BedStay::query()->with('bed.room.ward')->whereIn('admission_id', $ids)->whereNull('to_at')->get()->keyBy('admission_id');
        $orders = MedicationOrder::query()->active()->whereIn('admission_id', $ids)
            ->with(['doses' => fn ($q) => $q->whereNull('voided_at')->where('due_at', '>=', now()->subDays(2))])->get();
        $lastVitals = InpatientVital::query()->standing()->whereIn('admission_id', $ids)->groupBy('admission_id')
            ->selectRaw('admission_id, max(taken_at) as last_at')->pluck('last_at', 'admission_id');
        $pending = MedicationRecord::pending($orders);

        $rows = $admissions->map(function (Admission $a) use ($stays, $lastVitals, $pending) {
            $ward = $stays->get($a->id)?->bed?->room?->ward;
            $icu = (bool) $ward?->is_icu;
            $last = $lastVitals->get($a->id);
            $last = $last ? Carbon::parse($last) : null;
            $hours = $icu ? InpatientCharts::ICU_VITALS_HOURS : InpatientCharts::WARD_VITALS_HOURS;

            return [
                'admission' => $a,
                'bed' => $stays->get($a->id)?->bed,
                'ward' => $ward,
                'icu' => $icu,
                'due' => $pending[$a->id]['due'] ?? 0,
                'overdue' => $pending[$a->id]['overdue'] ?? 0,
                'lastVitals' => $last,
                'vitalsLate' => ($last ?? $a->admitted_at)->lessThan(now()->subHours($hours)),
            ];
        })->filter(fn ($r) => $this->ward === '' || (string) $r['ward']?->id === $this->ward);

        return [
            'groups' => $rows->groupBy(fn ($r) => $r['ward']?->name ?? 'No bed'),
            'wards' => Ward::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']),
            'totals' => ['patients' => $rows->count(), 'overdue' => $rows->sum('overdue'), 'vitals' => $rows->where('vitalsLate', true)->count()],
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Patients in a bed now: medicines due and vitals to take.">
            Nursing station
        </x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="health" />

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <p class="text-sm text-ink-muted" data-nursing-totals>
            {{ $totals['patients'] }} {{ str('patient')->plural($totals['patients']) }} ·
            <span @class(['font-semibold text-danger' => $totals['overdue'] > 0])>{{ $totals['overdue'] }} overdue {{ str('dose')->plural($totals['overdue']) }}</span> ·
            <span @class(['font-semibold text-warning' => $totals['vitals'] > 0])>{{ $totals['vitals'] }} due for vitals</span>
        </p>
        <div class="flex flex-wrap items-center gap-2">
            @if ($wards->count() > 1)
                <x-ui.select wire:model.live="ward" aria-label="Ward" class="w-48">
                    <option value="">All wards</option>
                    @foreach ($wards as $w)
                        <option value="{{ $w->id }}">{{ $w->name }}</option>
                    @endforeach
                </x-ui.select>
            @endif
            <x-ui.button variant="secondary" wire:click="$refresh" data-refresh>Refresh</x-ui.button>
        </div>
    </div>

    @forelse ($groups as $wardName => $rows)
        <h3 class="mb-2 mt-5 text-sm font-semibold text-ink first:mt-0">{{ $wardName }}</h3>
        <div class="grid gap-3 sm:grid-cols-2 xl:grid-cols-3">
            @foreach ($rows as $r)
                @php($a = $r['admission'])
                <a href="{{ route('admissions.chart', $a) }}" wire:navigate wire:key="ns-{{ $a->id }}" data-nursing-patient="{{ $a->id }}"
                    class="block rounded-2xl border border-line bg-surface p-4 shadow-soft hover:border-line-strong">
                    <div class="flex items-start justify-between gap-2">
                        <div class="min-w-0">
                            <p class="truncate font-semibold text-ink">{{ $a->patient?->name }}</p>
                            <p class="text-xs text-ink-faint">{{ $r['bed']?->fullLabel() ?? 'No bed' }} · {{ $a->patient?->mr_no }}{{ $a->employee ? ' · Dr '.$a->employee->name : '' }}</p>
                        </div>
                        @if ($r['icu'])
                            <x-ui.badge variant="danger">ICU</x-ui.badge>
                        @endif
                    </div>
                    <div class="mt-3 flex flex-wrap gap-2 text-xs">
                        @if ($r['overdue'])
                            <x-ui.badge variant="danger">{{ $r['overdue'] }} overdue</x-ui.badge>
                        @endif
                        @if ($r['due'])
                            <x-ui.badge variant="brand">{{ $r['due'] }} due now</x-ui.badge>
                        @endif
                        @if (! $r['overdue'] && ! $r['due'])
                            <x-ui.badge variant="neutral">No doses due</x-ui.badge>
                        @endif
                        <x-ui.badge :variant="$r['vitalsLate'] ? 'warning' : 'success'">
                            {{ $r['lastVitals'] ? 'Vitals '.$r['lastVitals']->diffForHumans() : 'No vitals yet' }}
                        </x-ui.badge>
                        @if (filled($a->patient?->allergies))
                            <x-ui.badge variant="warning">Allergies</x-ui.badge>
                        @endif
                    </div>
                </a>
            @endforeach
        </div>
    @empty
        <x-ui.empty-state title="No one is admitted" description="Patients admitted from the bed board show here." />
    @endforelse
</div>
