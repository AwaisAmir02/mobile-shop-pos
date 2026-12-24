<?php

use App\Models\BirthRecord;
use App\Models\DeathRecord;
use App\Models\Patient;
use App\Support\DoseSchedule;
use App\Support\PatientScope;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\On;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * The birth and death registers, a month at a time, each line with its
 * printout (the birth slip, the death certificate) and its corrections. A
 * birth is recorded from the mother's admission chart; a death from the
 * admission chart or the ER. Clinical staff only; a doctor limited to their
 * own patients sees theirs.
 */
new #[Layout('layouts.app')] #[Title('Births & deaths')] class extends Component
{
    use WithPagination;

    #[Url]
    public string $tab = 'births';

    #[Url]
    public string $month = '';

    public function mount(): void
    {
        $this->tab = in_array($this->tab, ['births', 'deaths'], true) ? $this->tab : 'births';
        $this->month = preg_match('/^\d{4}-\d{2}$/', $this->month) ? $this->month : now(DoseSchedule::TIMEZONE)->format('Y-m');
    }

    public function updated(): void
    {
        $this->resetPage();
    }

    #[On('register-saved')]
    public function saved(): void {}

    public function with(): array
    {
        $user = Auth::user();
        $from = Carbon::parse($this->month.'-01', DoseSchedule::TIMEZONE)->startOfMonth()->utc();
        $to = $from->copy()->addMonth()->subSecond();
        $own = PatientScope::isLimited($user) ? PatientScope::apply(Patient::query()->select('patients.id'), $user) : null;

        return [
            'births' => $this->tab === 'births'
                ? BirthRecord::query()->with('mother:id,name,mr_no', 'employee:id,name', 'admission:id,admission_no')->whereBetween('born_at', [$from, $to])
                    ->when($own, fn ($q) => $q->whereIn('mother_patient_id', $own))->orderByDesc('born_at')->paginate(25)
                : null,
            'deaths' => $this->tab === 'deaths'
                ? DeathRecord::query()->with('patient:id,name,mr_no,gender,date_of_birth', 'employee:id,name', 'admission:id,admission_no', 'arrival:id,er_no')
                    ->whereBetween('died_at', [$from, $to])->when($own, fn ($q) => $q->whereIn('patient_id', $own))->orderByDesc('died_at')->paginate(25)
                : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="The hospital's statutory registers, with the slip and certificate the family takes to the union council or NADRA.">
            Births &amp; deaths
        </x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center gap-3">
        <x-ui.segmented name="tab" wire:model.live="tab" :options="['births' => 'Births', 'deaths' => 'Deaths']" label="Register" class="w-full max-w-xs" />
        <div class="w-44"><x-ui.input type="month" wire:model.live="month" aria-label="Month" /></div>
    </div>

    @if ($tab === 'births')
        @if ($births->isEmpty())
            <x-ui.empty-state title="No births this month" description="Record a birth from the mother's admission chart." />
        @else
            <x-ui.table :headers="['Record', 'Mother', 'Baby', 'Delivery', '']" stack data-birth-register>
                @foreach ($births as $b)
                    <x-ui.table-row wire:key="b-{{ $b->id }}">
                        <x-ui.table-cell label="Record" primary>
                            <span class="font-semibold">{{ $b->record_no }}</span>
                            <span class="block text-xs text-ink-faint">{{ $b->born_at->timezone('Asia/Karachi')->format('d M Y g:i A') }}</span>
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Mother">{{ $b->mother?->name }} <span class="block text-xs text-ink-faint">{{ $b->admission?->admission_no }}</span></x-ui.table-cell>
                        <x-ui.table-cell label="Baby">
                            {{ $b->gender?->label() ?? 'Sex not recorded' }}{{ $b->weight_grams ? ' · '.number_format($b->weight_grams).' g' : '' }}
                            @if ($b->outcome === App\Enums\BirthOutcome::Stillbirth)
                                <x-ui.badge variant="neutral">Stillbirth</x-ui.badge>
                            @endif
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Delivery">{{ $b->delivery->label() }} <span
                            class="block text-xs text-ink-faint">{{ $b->employee ? 'Dr '.$b->employee->name : '' }}</span></x-ui.table-cell>
                        <x-ui.table-cell label="" actions>
                            <div class="flex flex-wrap justify-end gap-1">
                                <x-ui.button size="sm" variant="secondary" href="{{ route('health.print', ['kind' => 'birth', 'id' => $b->id]) }}" target="_blank">Birth slip</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" x-on:click="$dispatch('open-birth-form', { recordId: {{ $b->id }} })">Open</x-ui.button>
                            </div>
                        </x-ui.table-cell>
                    </x-ui.table-row>
                @endforeach
            </x-ui.table>
            <div class="mt-3">{{ $births->links() }}</div>
        @endif
    @else
        @if ($deaths->isEmpty())
            <x-ui.empty-state title="No deaths this month" description="Record a death from the admission chart or the ER." />
        @else
            <x-ui.table :headers="['Record', 'Patient', 'Where', 'Next of kin', '']" stack data-death-register>
                @foreach ($deaths as $d)
                    <x-ui.table-row wire:key="d-{{ $d->id }}">
                        <x-ui.table-cell label="Record" primary>
                            <span class="font-semibold">{{ $d->record_no }}</span>
                            <span class="block text-xs text-ink-faint">{{ $d->died_at->timezone('Asia/Karachi')->format('d M Y g:i A') }}</span>
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Patient">
                            {{ $d->patient?->name }}
                            <span class="block text-xs text-ink-faint">{{ $d->patient?->mr_no }}{{ $d->icd_code ? ' · '.$d->icd_code : '' }}</span>
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Where">
                            {{ $d->admission?->admission_no ?? ($d->arrival ? 'ER '.$d->arrival->er_no : '—') }}
                            <span class="block text-xs text-ink-faint">{{ $d->employee ? 'Dr '.$d->employee->name : '' }}</span>
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Next of kin">{{ $d->next_of_kin ?? '—' }}{{ $d->kin_relation ? ' ('.$d->kin_relation.')' : '' }}</x-ui.table-cell>
                        <x-ui.table-cell label="" actions>
                            <div class="flex flex-wrap justify-end gap-1">
                                <x-ui.button size="sm" variant="secondary" href="{{ route('health.print', ['kind' => 'death', 'id' => $d->id]) }}" target="_blank">Certificate</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" x-on:click="$dispatch('open-death-form', { recordId: {{ $d->id }} })">Open</x-ui.button>
                            </div>
                        </x-ui.table-cell>
                    </x-ui.table-row>
                @endforeach
            </x-ui.table>
            <div class="mt-3">{{ $deaths->links() }}</div>
        @endif
    @endif

    <livewire:registers.birth-form />
    <livewire:registers.death-form />
</div>
