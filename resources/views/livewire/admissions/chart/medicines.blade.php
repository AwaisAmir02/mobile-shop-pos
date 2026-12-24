<?php

use App\Actions\InpatientCharts;
use App\Actions\MedicationOrders;
use App\Actions\MedicationRecord;
use App\Actions\WardSupply;
use App\Enums\DoseStatus;
use App\Enums\HealthTool;
use App\Enums\MedicineFrequency;
use App\Enums\MedicineRoute;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\Doctor;
use App\Models\MedicationDose;
use App\Models\MedicationOrder;
use App\Models\Product;
use App\Support\ChartAccess;
use App\Support\DoseSchedule;
use App\Support\PatientScope;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * The admission's medicine chart: the doctor's orders, and for each day the
 * times their doses fall due, marked given, held, refused or missed at the
 * bedside (the MAR). An order is never edited: stop it and write a new one.
 * A wrong dose entry is struck out with a reason and recorded again.
 */
new class extends Component
{
    use Toasts;

    #[Locked]
    public int $admissionId;

    public string $date = '';

    public ?int $productId = null;
    /** @var array<string, string> */
    public array $order = [];

    public ?int $doseOrderId = null;
    public string $doseDue = '';
    public string $doseStatus = 'given';
    public string $doseNote = '';
    public string $doseAt = '';

    public ?int $stopOrderId = null;
    public string $stopReason = '';

    public ?int $entryId = null;
    public string $strikeReason = '';

    public function mount(int $admissionId): void
    {
        $this->admissionId = $this->admission()->id;
        $this->date = now(DoseSchedule::TIMEZONE)->toDateString();
    }

    public function shiftDay(int $days): void
    {
        $this->date = Carbon::parse($this->date)->addDays($days)->toDateString();
    }

    public function openOrder(): void
    {
        $admission = $this->admission();
        $this->productId = null;
        $mine = PatientScope::employeeIdFor(Auth::user());
        $doctor = $mine && Doctor::query()->where('employee_id', $mine)->exists() ? $mine : $admission->employee_id;
        $this->order = ['medicine' => '', 'dose' => '', 'route' => MedicineRoute::Oral->value, 'frequency' => MedicineFrequency::Twice->value, 'times' => '',
            'starts_at' => now(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i'), 'days' => '', 'instructions' => '', 'employee_id' => (string) ($doctor ?? '')];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'med-order');
    }

    public function pickProduct(int $id): void
    {
        $product = Product::findOrFail($id);
        $this->productId = $product->id;
        $this->order['medicine'] = $product->name;
    }

    /** Typing over a picked medicine makes it a typed-in one. */
    public function updatedOrder(mixed $value, string $key): void
    {
        if ($key === 'medicine') {
            $this->productId = null;
        }
    }

    public function saveOrder(): void
    {
        $this->attempt(fn () => MedicationOrders::write($this->admission(), $this->order + ['product_id' => $this->productId], Auth::user()), 'Order written.', 'med-order');
    }

    public function openDose(int $orderId, string $due = ''): void
    {
        $this->doseOrderId = $this->orderOf($orderId)->id;
        $this->doseDue = $due;
        $this->doseStatus = DoseStatus::Given->value;
        $this->doseNote = '';
        $this->doseAt = now(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i');
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'med-dose');
    }

    public function saveDose(): void
    {
        $order = $this->orderOf((int) $this->doseOrderId);
        $at = Carbon::parse($this->doseAt ?: now(DoseSchedule::TIMEZONE)->format('Y-m-d H:i'), DoseSchedule::TIMEZONE);
        $due = $this->doseDue === '' ? null : Carbon::parse($this->doseDue);
        $this->attempt(fn () => MedicationRecord::record($order, $due, DoseStatus::from($this->doseStatus), $this->doseNote, Auth::user(), $at), 'Dose recorded.', 'med-dose');
    }

    public function openStop(int $orderId): void
    {
        $this->stopOrderId = $this->orderOf($orderId)->id;
        $this->stopReason = '';
        $this->dispatch('open-modal', name: 'med-stop');
    }

    public function stopOrder(): void
    {
        $this->attempt(fn () => MedicationOrders::stop($this->orderOf((int) $this->stopOrderId), $this->stopReason, Auth::user()), 'Order stopped.', 'med-stop');
    }

    public function openEntry(int $doseId): void
    {
        $this->entryId = $this->doseOf($doseId)->id;
        $this->strikeReason = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'med-entry');
    }

    public function strike(): void
    {
        $this->attempt(fn () => InpatientCharts::strikeOut($this->doseOf((int) $this->entryId), $this->strikeReason, Auth::user()), 'Struck out. Record the dose again if it was given.', 'med-entry');
    }

    protected function attempt(callable $action, string $message, string $modal): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [in_array($k, array_keys(MedicationOrders::rules()), true) ? 'order.'.$k : $k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: $modal);
        $this->toastSuccess($message);
    }

    protected function admission(): Admission
    {
        $admission = Admission::with('patient')->findOrFail($this->admissionId);
        ChartAccess::authorize(Auth::user(), $admission->patient, HealthTool::InpatientCharts);

        return $admission;
    }

    protected function orderOf(int $id): MedicationOrder
    {
        return MedicationOrder::query()->where('admission_id', $this->admission()->id)->findOrFail($id);
    }

    protected function doseOf(int $id): MedicationDose
    {
        return MedicationDose::query()->where('admission_id', $this->admission()->id)->findOrFail($id);
    }

    public function with(): array
    {
        $admission = $this->admission();
        $orders = MedicationOrder::query()->with(['doses.user:id,name', 'doses.voider:id,name', 'employee:id,name', 'user:id,name'])
            ->where('admission_id', $admission->id)->orderBy('starts_at')->orderBy('id')->get();
        $typed = trim((string) ($this->order['medicine'] ?? ''));
        $products = $this->productId === null && mb_strlen($typed) >= 2
            ? Product::query()->where('name', 'like', '%'.$typed.'%')->orderBy('name')->limit(8)->get(['id', 'name'])
            : collect();

        return [
            'admission' => $admission,
            'open' => $admission->isOpen(),
            'rows' => MedicationRecord::day($orders, $this->date),
            'supplied' => WardSupply::supplied($orders->whereNotNull('product_id')),
            'running' => $orders->reject->isStopped(),
            'stopped' => $orders->filter->isStopped(),
            'day' => Carbon::parse($this->date, DoseSchedule::TIMEZONE),
            'products' => $products,
            'doctors' => Doctor::query()->with('employee:id,name')->where('is_active', true)->get(),
            'entry' => $this->entryId ? MedicationDose::query()->with('user:id,name', 'order')->where('admission_id', $admission->id)->find($this->entryId) : null,
            'stopOrder' => $this->stopOrderId ? $orders->firstWhere('id', $this->stopOrderId) : null,
            'doseOrder' => $this->doseOrderId ? $orders->firstWhere('id', $this->doseOrderId) : null,
        ];
    }
}; ?>

<div class="space-y-4" data-chart-medicines>
    <x-ui.card class="p-5">
        <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
            <div class="flex items-center gap-2">
                <x-ui.button size="sm" variant="ghost" wire:click="shiftDay(-1)" aria-label="Day before">&larr;</x-ui.button>
                <h3 class="text-sm font-semibold text-ink" data-mar-day>{{ $day->isToday() ? 'Today' : $day->format('D d M') }}</h3>
                <x-ui.button size="sm" variant="ghost" wire:click="shiftDay(1)" aria-label="Day after">&rarr;</x-ui.button>
            </div>
            @if ($open)
                <x-ui.button size="sm" wire:click="openOrder" data-new-order>New order</x-ui.button>
            @endif
        </div>

        @forelse ($rows as $row)
            @php($o = $row['order'])
            <div class="border-b border-line py-3 last:border-0" wire:key="mar-{{ $o->id }}" data-mar-order="{{ $o->id }}">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0">
                        <p class="font-semibold text-ink">{{ $o->summary() }}</p>
                        <p class="text-xs text-ink-muted">
                            {{ $o->employee ? 'Dr '.$o->employee->name : 'Doctor not named' }}
                            @if ($o->user && $o->employee && $o->user->name !== $o->employee->name) · entered by {{ $o->user->name }} @endif
                            · from {{ $o->starts_at->timezone('Asia/Karachi')->format('d M g:i A') }}
                            @if ($o->ends_at) · until {{ $o->ends_at->timezone('Asia/Karachi')->format('d M') }} @endif
                        </p>
                        @if (filled($o->instructions))
                            <p class="text-xs text-ink-muted">{{ $o->instructions }}</p>
                        @endif
                        @if ($o->product_id)
                            <p class="text-xs text-ink-faint" data-supplied>Sent from the dispensary: {{ rtrim(rtrim(number_format($supplied->get($o->id, 0), 3, '.', ''), '0'), '.') }}</p>
                        @else
                            <p class="text-xs text-ink-faint">Not stocked: bought outside</p>
                        @endif
                        @if ($o->isStopped())
                            <p class="text-xs text-warning">Stopped {{ $o->stopped_at->timezone('Asia/Karachi')->format('d M g:i A') }}{{ $o->stop_reason ? ' · '.$o->stop_reason : '' }}</p>
                        @endif
                    </div>
                    @if ($open && ! $o->isStopped())
                        <div class="flex gap-1">
                            @if ($o->isWhenNeeded())
                                <x-ui.button size="sm" variant="secondary" wire:click="openDose({{ $o->id }})" data-give-prn>Give a dose</x-ui.button>
                            @endif
                            <x-ui.button size="sm" variant="ghost" wire:click="openStop({{ $o->id }})" data-stop-order>Stop</x-ui.button>
                        </div>
                    @endif
                </div>

                <div class="mt-2 flex flex-wrap gap-2">
                    @foreach ($row['slots'] as $slot)
                        @include('livewire.admissions.chart.partials.dose-chip', ['slot' => $slot, 'order' => $o, 'open' => $open])
                    @endforeach
                    @foreach ($row['extra'] as $dose)
                        <button type="button" wire:click="openEntry({{ $dose->id }})" title="{{ $dose->user?->name }}"
                            @class(['rounded-lg border px-2 py-1 text-xs', 'border-line text-ink-faint line-through' => $dose->isStruckOut(), 'border-line bg-success-soft' => ! $dose->isStruckOut()])>
                            {{ $dose->recorded_at->timezone('Asia/Karachi')->format('g:i A') }} · {{ $dose->status->label() }}
                        </button>
                    @endforeach
                </div>
            </div>
        @empty
            <p class="text-sm text-ink-muted">No medicines ordered for this day.</p>
        @endforelse
    </x-ui.card>

    @if ($stopped->isNotEmpty())
        <x-ui.card class="p-5">
            <h3 class="mb-2 text-sm font-semibold text-ink">Stopped orders</h3>
            @foreach ($stopped as $o)
                <p class="border-b border-line py-1.5 text-sm text-ink-muted last:border-0" wire:key="stopped-{{ $o->id }}">
                    {{ $o->summary() }} · {{ $o->starts_at->timezone('Asia/Karachi')->format('d M') }} to {{ $o->stopped_at->timezone('Asia/Karachi')->format('d M g:i A') }}
                </p>
            @endforeach
        </x-ui.card>
    @endif

    @include('livewire.admissions.chart.partials.medicine-modals')
</div>
