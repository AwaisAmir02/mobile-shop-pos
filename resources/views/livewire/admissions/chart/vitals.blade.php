<?php

use App\Actions\InpatientCharts;
use App\Enums\HealthTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\InpatientVital;
use App\Support\ChartAccess;
use App\Support\DoseSchedule;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * The vitals taken through a stay, a day at a time, newest last so it reads
 * as a chart. In an ICU ward the form and the table add the ICU readings
 * (GCS, breathing support, FiO2, PEEP, CVP, fluids in and out) and the
 * day's fluid balance; elsewhere they can be shown when needed. Entries are
 * never edited: a wrong one is struck out and entered again.
 */
new class extends Component
{
    use Toasts;

    public const LABELS = ['bp' => 'BP', 'pulse' => 'Pulse', 'temperature' => 'Temp °F', 'resp_rate' => 'Resp', 'spo2' => 'SpO2 %', 'sugar' => 'Sugar',
        'pain' => 'Pain /10', 'gcs' => 'GCS', 'respiratory_support' => 'Support', 'fio2' => 'FiO2 %', 'peep' => 'PEEP', 'cvp' => 'CVP', 'intake_ml' => 'In ml',
        'output_ml' => 'Out ml'];

    #[Locked]
    public int $admissionId;

    #[Locked]
    public bool $icu = false;

    public bool $showIcu = false;

    public string $date = '';

    /** @var array<string, string> */
    public array $form = [];

    public ?int $strikeId = null;
    public string $strikeReason = '';

    public function mount(int $admissionId, bool $icu = false): void
    {
        $this->admissionId = $this->admission()->id;
        $this->icu = $icu;
        $this->showIcu = $icu;
        $this->date = now(DoseSchedule::TIMEZONE)->toDateString();
    }

    public function shiftDay(int $days): void
    {
        $this->date = Carbon::parse($this->date)->addDays($days)->toDateString();
    }

    public function openForm(): void
    {
        $this->form = ['taken_at' => now(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i')];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'vitals-form');
    }

    public function save(): void
    {
        try {
            InpatientCharts::addVitals($this->admission(), $this->form, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$k === 'vitals' ? $k : 'form.'.$k => $m])->all());

            return;
        }

        $this->date = now(DoseSchedule::TIMEZONE)->toDateString();
        $this->dispatch('close-modal', name: 'vitals-form');
        $this->toastSuccess('Vitals saved.');
    }

    public function openStrike(int $id): void
    {
        $this->strikeId = InpatientVital::query()->where('admission_id', $this->admission()->id)->findOrFail($id)->id;
        $this->strikeReason = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'vitals-strike');
    }

    public function strike(): void
    {
        $vital = InpatientVital::query()->where('admission_id', $this->admission()->id)->findOrFail($this->strikeId);

        try {
            InpatientCharts::strikeOut($vital, $this->strikeReason, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'vitals-strike');
        $this->toastSuccess('Struck out.');
    }

    protected function admission(): Admission
    {
        $admission = Admission::with('patient')->findOrFail($this->admissionId);
        ChartAccess::authorize(Auth::user(), $admission->patient, HealthTool::InpatientCharts);

        return $admission;
    }

    public function with(): array
    {
        $admission = $this->admission();
        $from = Carbon::parse($this->date, DoseSchedule::TIMEZONE)->startOfDay()->utc();
        $entries = InpatientVital::query()->with('user:id,name', 'voider:id,name')->where('admission_id', $admission->id)
            ->whereBetween('taken_at', [$from, $from->copy()->addDay()->subSecond()])->orderBy('taken_at')->orderBy('id')->get();
        $standing = $entries->reject->isStruckOut();
        $icuView = $this->showIcu || $standing->contains(fn (InpatientVital $v) => collect(InpatientVital::ICU_READINGS)->contains(fn ($f) => $v->{$f} !== null));
        $columns = collect(self::LABELS)->except($icuView ? [] : ['gcs', 'respiratory_support', 'fio2', 'peep', 'cvp', 'intake_ml', 'output_ml'])->all();

        return [
            'open' => $admission->isOpen(),
            'entries' => $entries,
            'columns' => $columns,
            'day' => Carbon::parse($this->date, DoseSchedule::TIMEZONE),
            'intake' => (int) $standing->sum('intake_ml'),
            'output' => (int) $standing->sum('output_ml'),
            'icuView' => $icuView,
            'last' => InpatientVital::query()->standing()->where('admission_id', $admission->id)->latest('taken_at')->first(['id', 'taken_at']),
        ];
    }
}; ?>

<div class="space-y-4" data-chart-vitals>
    <x-ui.card class="p-5">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <x-ui.button size="sm" variant="ghost" wire:click="shiftDay(-1)" aria-label="Day before">&larr;</x-ui.button>
                <h3 class="text-sm font-semibold text-ink">{{ $day->isToday() ? 'Today' : $day->format('D d M') }}</h3>
                <x-ui.button size="sm" variant="ghost" wire:click="shiftDay(1)" aria-label="Day after">&rarr;</x-ui.button>
            </div>
            <div class="flex flex-wrap items-center gap-3">
                @if (! $icu)
                    <x-ui.checkbox wire:model.live="showIcu" label="ICU readings" />
                @endif
                @if ($open)
                    <x-ui.button size="sm" wire:click="openForm" data-add-vitals>Add vitals</x-ui.button>
                @endif
            </div>
        </div>
        @if ($last)
            <p class="mb-3 text-xs text-ink-muted">Last taken {{ $last->taken_at->timezone('Asia/Karachi')->format('d M g:i A') }} ({{ $last->taken_at->diffForHumans() }}).</p>
        @endif

        @if ($entries->isEmpty())
            <p class="text-sm text-ink-muted">No vitals on this day.</p>
        @else
            <div class="overflow-x-auto" data-vitals-table>
                <table class="min-w-full text-sm">
                    <thead>
                        <tr class="border-b border-line text-left text-xs text-ink-faint">
                            <th class="py-2 pr-3">Time</th>
                            @foreach ($columns as $label)
                                <th class="whitespace-nowrap py-2 pr-3">{{ $label }}</th>
                            @endforeach
                            <th class="py-2 pr-3">By</th>
                            <th></th>
                        </tr>
                    </thead>
                    <tbody>
                        @foreach ($entries as $v)
                            <tr @class(['border-b border-line align-top', 'text-ink-faint line-through' => $v->isStruckOut()]) wire:key="v-{{ $v->id }}">
                                <td class="whitespace-nowrap py-2 pr-3 font-semibold">{{ $v->taken_at->timezone('Asia/Karachi')->format('g:i A') }}</td>
                                @foreach (array_keys($columns) as $key)
                                    <td class="whitespace-nowrap py-2 pr-3">
                                        @if ($key === 'bp')
                                            {{ $v->bloodPressure() ?? '' }}
                                        @elseif ($key === 'respiratory_support')
                                            {{ $v->respiratory_support?->label() }}
                                        @else
                                            {{ $v->reading($key) }}
                                        @endif
                                    </td>
                                @endforeach
                                <td class="whitespace-nowrap py-2 pr-3 text-xs">{{ $v->user?->name }}</td>
                                <td class="whitespace-nowrap py-2 text-right">
                                    @if (! $v->isStruckOut() && $open)
                                        <x-ui.button size="sm" variant="ghost" wire:click="openStrike({{ $v->id }})" aria-label="Strike out">Strike out</x-ui.button>
                                    @endif
                                </td>
                            </tr>
                            @if (filled($v->note) || $v->isStruckOut())
                                <tr class="border-b border-line" wire:key="vn-{{ $v->id }}">
                                    <td colspan="{{ count($columns) + 3 }}" class="pb-2 text-xs text-ink-muted">
                                        {{ $v->note }}
                                        @if ($v->isStruckOut())
                                            <span class="no-underline">Struck out by {{ $v->voider?->name }}: {{ $v->void_reason }}</span>
                                        @endif
                                    </td>
                                </tr>
                            @endif
                        @endforeach
                    </tbody>
                </table>
            </div>
            @if ($icuView && ($intake || $output))
                <p class="mt-3 text-sm" data-fluid-balance>Fluids this day: in {{ number_format($intake) }} ml, out {{ number_format($output) }} ml,
                    balance <strong>{{ ($intake - $output) >= 0 ? '+' : '' }}{{ number_format($intake - $output) }} ml</strong>.</p>
            @endif
        @endif
    </x-ui.card>

    @include('livewire.admissions.chart.partials.vitals-modals')
</div>
