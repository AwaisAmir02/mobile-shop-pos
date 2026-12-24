<?php

use App\Actions\Dispensing;
use App\Actions\HealthSetup;
use App\Enums\AdmissionStatus;
use App\Enums\ClinicalStatus;
use App\Enums\HealthTool;
use App\Enums\TypeModule;
use App\Livewire\Concerns\PicksPaymentMethod;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\Patient;
use App\Models\PatientPrescription;
use App\Models\Product;
use App\Support\PatientScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The dispensary: signed prescriptions waiting to be given out, with the
 * medicines that are in stock. Giving one out is a sale from the shop's
 * stock (earliest expiry first) on the payer's account; for an inpatient
 * it goes on the admission's bill. Ward orders are inpatients' running
 * medicine orders, sent to the ward on the admission's bill (WardSupply).
 * Medicines are kept on Stock as usual.
 */
new #[Layout('layouts.app')] #[Title('Dispensary')] class extends Component
{
    use PicksPaymentMethod, Toasts;

    #[Url(except: 'waiting')]
    public string $show = 'waiting';

    public ?int $dispensingId = null;

    /** @var array<int, string> prescription item id => quantity */
    public array $quantities = [];

    public string $paid = '';

    public function startStock(): void
    {
        abort_unless(Auth::user()->hasAccessTo('settings'), 403);
        HealthSetup::startDispensary(Auth::user()->shop);
        $this->toastSuccess('Stock is on, with expiry dates. Add your medicines on Stock.');
    }

    public function open(int $id): void
    {
        $rx = $this->prescription($id);
        $this->dispensingId = $rx->id;
        $this->quantities = $rx->items->whereNotNull('product_id')->mapWithKeys(fn ($i) => [$i->id => $i->quantity !== null ? rtrim(rtrim((string) $i->quantity, '0'), '.') : '1'])->all();
        $this->paymentMethod = 'cash';
        $this->paid = (string) $this->total($rx);
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'dispense');
    }

    public function updatedQuantities(): void
    {
        $this->paid = (string) $this->total($this->prescription($this->dispensingId));
    }

    public function dispense(): void
    {
        $this->validate(['quantities.*' => ['nullable', 'numeric', 'min:0'], 'paid' => ['nullable', 'numeric', 'min:0']]);
        [$method, $account] = $this->chosenPaymentMethod();

        try {
            $sale = Dispensing::dispense($this->prescription($this->dispensingId), $this->quantities, (float) $this->paid, $method, $account, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'dispense');
        $this->toastSuccess('Given out, '.$sale->invoiceNumber().'.');
    }

    protected function prescription(?int $id): PatientPrescription
    {
        $rx = PatientPrescription::with('items', 'patient')->findOrFail($id);
        abort_unless(PatientScope::allows(Auth::user(), $rx->patient), 404);

        return $rx;
    }

    /** What the stocked medicines come to at today's selling price. */
    protected function total(PatientPrescription $rx): float
    {
        $items = $rx->items->whereNotNull('product_id');
        $prices = Product::sellingPricesFor(Product::query()->whereIn('id', $items->pluck('product_id'))->get());

        return round($items->sum(fn ($i) => (float) ($this->quantities[$i->id] ?? 0) * ($prices[$i->product_id] ?? 0)), 2);
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $visible = PatientScope::apply(Patient::query(), Auth::user())->select('patients.id');
        $list = $this->show === 'ward' ? collect() : PatientPrescription::query()->with('items.product', 'patient:id,name,mr_no', 'employee:id,name')
            ->where('status', ClinicalStatus::Signed->value)->whereIn('patient_id', $visible)
            ->whereHas('items', fn ($q) => $q->whereNotNull('product_id'))
            ->when($this->show === 'waiting', fn ($q) => $q->whereNull('dispense_sale_id'))
            ->when($this->show === 'given', fn ($q) => $q->whereNotNull('dispense_sale_id'))
            ->latest('signed_at')->limit(100)->get();
        $current = $this->dispensingId ? $list->firstWhere('id', $this->dispensingId) ?? $this->prescription($this->dispensingId) : null;

        return [
            'stockOn' => $shop->showsModule(TypeModule::Stock),
            'wardOn' => $shop->usesTool(HealthTool::InpatientCharts),
            'prescriptions' => $list,
            'current' => $current,
            'admitted' => $current ? Admission::query()->where('patient_id', $current->patient_id)->where('status', AdmissionStatus::Admitted->value)->value('admission_no') : null,
            'paymentAccounts' => $this->paymentAccounts(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Give out signed prescriptions from stock">Dispensary</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="health" />

    @unless ($stockOn)
        <x-ui.alert variant="info" class="mb-4">
            The dispensary sells from Stock, which is off. Switching it on turns on expiry dates too, so the earliest-expiring batch goes first.
            @if (auth()->user()->hasAccessTo('settings'))
                <x-ui.button size="sm" class="ml-2" wire:click="startStock" data-start-stock>Switch Stock on</x-ui.button>
            @endif
        </x-ui.alert>
    @endunless

    <x-ui.segmented wire:model.live="show" name="show" label="Show"
        :options="array_filter(['waiting' => 'Waiting', 'given' => 'Given out', 'ward' => $wardOn ? 'Ward orders' : null])" @class(['mb-4', 'w-96 max-w-full' => $wardOn, 'w-64' => ! $wardOn]) />

    @if ($show === 'ward' && $wardOn)
        @if ($stockOn)
            <livewire:dispensary.ward-orders />
        @endif
    @elseif ($prescriptions->isEmpty())
        <x-ui.empty-state title="{{ $show === 'waiting' ? 'Nothing waiting' : 'Nothing given out yet' }}" description="Signed prescriptions with medicines from your stock show up here." />
    @else
        <div class="space-y-3" data-dispensary>
            @foreach ($prescriptions as $rx)
                <x-ui.card class="p-4" wire:key="rx-{{ $rx->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-2">
                        <div class="text-sm">
                            <p class="font-semibold">{{ $rx->patient?->name }} <span class="font-normal text-ink-faint">{{ $rx->patient?->mr_no }} · {{ $rx->employee?->name }} · {{ $rx->signed_at->timezone('Asia/Karachi')->format('d M g:i A') }}</span></p>
                            @foreach ($rx->items as $item)
                                <p @class(['text-ink-faint' => $item->product_id === null])>{{ $item->medicine }} <span class="text-ink-muted">{{ $item->summary() }}</span>
                                    @if ($item->product)
                                        <span class="text-xs text-ink-faint">· {{ $item->product->stockLabel() }} in stock</span>
                                    @else
                                        <span class="text-xs">· not stocked</span>
                                    @endif
                                </p>
                            @endforeach
                        </div>
                        @if ($rx->dispense_sale_id)
                            <x-ui.button size="sm" variant="ghost" href="{{ route('sales.show', $rx->dispense_sale_id) }}" wire:navigate>Receipt</x-ui.button>
                        @elseif ($stockOn)
                            <x-ui.button size="sm" wire:click="open({{ $rx->id }})" data-dispense="{{ $rx->id }}">Give out</x-ui.button>
                        @endif
                    </div>
                </x-ui.card>
            @endforeach
        </div>
    @endif

    <x-ui.modal name="dispense" max-width="lg">
        @if ($current)
            <form wire:submit="dispense" class="space-y-4 p-6">
                <h2 class="text-lg font-bold text-ink">Give out to {{ $current->patient->name }}</h2>
                @foreach ($current->items->whereNotNull('product_id') as $item)
                    <div class="flex items-center justify-between gap-3 text-sm" wire:key="q-{{ $item->id }}">
                        <span>{{ $item->medicine }}</span>
                        <x-ui.input type="number" step="0.001" min="0" wire:model.live.debounce.400ms="quantities.{{ $item->id }}" class="w-24" aria-label="Quantity of {{ $item->medicine }}" />
                    </div>
                @endforeach
                <x-ui.error :messages="collect($errors->getMessages())->flatten()->all()" />
                @if ($admitted)
                    <p class="text-sm text-ink-muted">Admitted ({{ $admitted }}): this goes on the admission's bill, settled at discharge.</p>
                @else
                    <x-ui.field label="Paid now" name="paid" for="dispensePaid"><x-ui.input type="number" step="0.01" min="0" wire:model="paid" id="dispensePaid" /></x-ui.field>
                    <x-sales.payment-method-picker :accounts="$paymentAccounts" :value="$paymentMethod" amount="paid" />
                @endif
                <div class="flex justify-end"><x-ui.button type="submit">Give out</x-ui.button></div>
            </form>
        @endif
    </x-ui.modal>
    <livewire:shop-accounts.quick-create />
</div>
