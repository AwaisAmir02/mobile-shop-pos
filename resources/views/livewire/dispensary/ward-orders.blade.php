<?php

use App\Actions\WardSupply;
use App\Enums\AdmissionStatus;
use App\Enums\HealthTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\MedicationOrder;
use App\Models\Patient;
use App\Models\Product;
use App\Support\ChartAccess;
use App\Support\PatientScope;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/**
 * The dispensary's ward orders: inpatients' running medicine orders for
 * stocked medicines, with what has been sent so far. Sending a supply is one
 * sale from stock on the admission's running bill (WardSupply).
 */
new class extends Component
{
    use Toasts;

    public ?int $admissionId = null;

    /** @var array<int, string> medication order id => quantity */
    public array $quantities = [];

    public function open(int $id): void
    {
        $admission = $this->admission($id);
        $this->admissionId = $admission->id;
        $this->quantities = $this->orders($admission)->mapWithKeys(fn (MedicationOrder $o) => [$o->id => (string) WardSupply::suggested($o)])->all();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'ward-supply');
    }

    public function send(): void
    {
        $this->validate(['quantities.*' => ['nullable', 'numeric', 'min:0']]);

        try {
            $sale = WardSupply::supply($this->admission((int) $this->admissionId), $this->quantities, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'ward-supply');
        $this->toastSuccess('Sent to the ward, on '.$sale->invoiceNumber().'.');
    }

    protected function admission(int $id): Admission
    {
        $admission = Admission::with('patient')->findOrFail($id);
        ChartAccess::authorize(Auth::user(), $admission->patient, HealthTool::InpatientCharts);

        return $admission;
    }

    /** @return Collection<int, MedicationOrder> */
    protected function orders(Admission $admission): Collection
    {
        return MedicationOrder::query()->where('admission_id', $admission->id)->active()->whereNotNull('product_id')->orderBy('id')->get();
    }

    public function with(): array
    {
        $visible = PatientScope::apply(Patient::query(), Auth::user())->select('patients.id');
        $orders = MedicationOrder::query()->active()->whereNotNull('product_id')->whereIn('patient_id', $visible)
            ->whereHas('admission', fn ($q) => $q->where('status', AdmissionStatus::Admitted->value))
            ->with('product', 'admission:id,admission_no,patient_id', 'patient:id,name,mr_no')->orderBy('admission_id')->orderBy('id')->limit(300)->get();
        $current = $this->admissionId ? $orders->where('admission_id', $this->admissionId)->values() : collect();
        $prices = $current->isNotEmpty() ? Product::sellingPricesFor($current->pluck('product')->filter()) : [];

        return [
            'groups' => $orders->groupBy('admission_id'),
            'supplied' => WardSupply::supplied($orders),
            'current' => $current,
            'currentTotal' => round($current->sum(fn ($o) => (float) ($this->quantities[$o->id] ?? 0) * ($prices[$o->product_id] ?? 0)), 2),
        ];
    }
}; ?>

<div>
    @if ($groups->isEmpty())
        <x-ui.empty-state title="No ward orders" description="Doctors' running orders for medicines you stock show up here, to send to the ward." />
    @else
        <div class="space-y-3" data-ward-orders>
            @foreach ($groups as $admissionOrders)
                @php($first = $admissionOrders->first())
                <x-ui.card class="p-4" wire:key="wo-{{ $first->admission_id }}">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="min-w-0 text-sm">
                            <p class="font-semibold">{{ $first->patient?->name }}
                                <span class="font-normal text-ink-faint">{{ $first->patient?->mr_no }} · {{ $first->admission?->admission_no }}</span></p>
                            @foreach ($admissionOrders as $order)
                                <p>{{ $order->summary() }}
                                    <span class="text-xs text-ink-faint">· {{ $order->product?->stockLabel() }} in stock
                                        · sent {{ rtrim(rtrim(number_format($supplied->get($order->id, 0), 3, '.', ''), '0'), '.') }}</span>
                                </p>
                            @endforeach
                        </div>
                        <x-ui.button size="sm" wire:click="open({{ $first->admission_id }})" data-ward-supply="{{ $first->admission_id }}">Send to ward</x-ui.button>
                    </div>
                </x-ui.card>
            @endforeach
        </div>
    @endif

    <x-ui.modal name="ward-supply" max-width="lg">
        @if ($current->isNotEmpty())
            <form wire:submit="send" class="space-y-4 p-6" data-ward-supply-form>
                <h2 class="text-lg font-bold text-ink">Send to the ward · {{ $current->first()->patient?->name }}</h2>
                <p class="text-sm text-ink-muted">Suggested: the doses due in the next 24 hours. It goes on the admission's bill, settled at discharge.</p>
                @foreach ($current as $order)
                    <div class="flex items-center justify-between gap-3 text-sm" wire:key="wq-{{ $order->id }}">
                        <span class="min-w-0">{{ $order->summary() }}</span>
                        <x-ui.input type="number" step="0.001" min="0" wire:model.live.debounce.400ms="quantities.{{ $order->id }}" class="w-24"
                            aria-label="Quantity of {{ $order->medicine }}" />
                    </div>
                @endforeach
                <x-ui.error :messages="collect($errors->getMessages())->flatten()->all()" />
                <p class="text-sm">Comes to <strong>Rs {{ number_format($currentTotal, 2) }}</strong> at today's price.</p>
                <div class="flex justify-end"><x-ui.button type="submit">Send</x-ui.button></div>
            </form>
        @endif
    </x-ui.modal>
</div>
