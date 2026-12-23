<?php

use App\Actions\LabOrders;
use App\Actions\Patients;
use App\Enums\LabOrderStatus;
use App\Enums\ShopScreen;
use App\Livewire\Concerns\PicksPaymentMethod;
use App\Livewire\Concerns\Toasts;
use App\Models\LabOrder;
use App\Models\LabTest;
use App\Models\Patient;
use App\Support\PatientScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The lab's worklist: tests ordered from visits and admissions, and walk-in
 * tests ordered here, from ordered to reported. Results are entered on each
 * test (lab.show). A walk-in test is billed here; the rest go on their
 * visit's or admission's bill.
 */
new #[Layout('layouts.app')] #[Title('Lab')] class extends Component
{
    use PicksPaymentMethod, Toasts;

    #[Url(except: 'open')]
    public string $status = 'open';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    public string $patientSearch = '';
    public ?int $patientId = null;
    public string $testId = '';

    public ?int $billingId = null;
    public string $paid = '';

    public function openOrder(): void
    {
        $this->reset(['patientSearch', 'patientId', 'testId']);
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'lab-order');
    }

    public function choosePatient(int $id): void
    {
        $this->patientId = Patient::findOrFail($id)->id;
        $this->patientSearch = '';
    }

    public function order(): void
    {
        $this->validate(['patientId' => ['required'], 'testId' => ['required']], ['patientId.required' => 'Choose the patient.', 'testId.required' => 'Choose the test.']);
        $order = LabOrders::order(Patient::findOrFail($this->patientId), LabTest::findOrFail((int) $this->testId), null, null, null, Auth::user());
        $this->dispatch('close-modal', name: 'lab-order');
        $this->toastSuccess($order->test_name.' ordered, '.$order->number().'.');
    }

    public function openBill(int $id): void
    {
        abort_unless(Auth::user()->hasAccessTo(ShopScreen::HealthDesk), 403);
        $order = LabOrder::findOrFail($id);
        $this->billingId = $order->id;
        $this->paid = (string) (float) $order->price;
        $this->paymentMethod = 'cash';
        $this->dispatch('open-modal', name: 'lab-bill');
    }

    public function bill(): void
    {
        abort_unless(Auth::user()->hasAccessTo(ShopScreen::HealthDesk), 403);
        $this->validate(['paid' => ['nullable', 'numeric', 'min:0']]);
        [$method, $account] = $this->chosenPaymentMethod();

        try {
            $sale = LabOrders::billAlone(LabOrder::findOrFail($this->billingId), (float) $this->paid, $method, $account, Auth::user());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->dispatch('close-modal', name: 'lab-bill');
        $this->toastSuccess('Billed, '.$sale->invoiceNumber().'.');
    }

    public function with(): array
    {
        $user = Auth::user();
        $visible = PatientScope::apply(Patient::query(), $user)->select('patients.id');

        return [
            'orders' => LabOrder::query()->with('patient:id,name,mr_no', 'results:id,lab_order_id,flag')
                ->whereIn('patient_id', $visible)
                ->when($this->status === 'open', fn ($q) => $q->whereIn('status', array_map(fn ($s) => $s->value, LabOrderStatus::open())))
                ->when($this->status === 'done', fn ($q) => $q->where('status', LabOrderStatus::Done->value))
                ->when($this->search !== '', fn ($q) => $q->whereIn('patient_id', Patients::search($user->shop_id, $this->search)->select('id')))
                ->latest('id')->limit(100)->get(),
            'tests' => LabTest::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'price']),
            'chosenPatient' => $this->patientId ? Patient::find($this->patientId) : null,
            'patientMatches' => mb_strlen($this->patientSearch) >= 2 ? Patients::search($user->shop_id, $this->patientSearch)->orderBy('name')->limit(8)->get() : collect(),
            'canBill' => $user->hasAccessTo(ShopScreen::HealthDesk),
            'paymentAccounts' => $this->paymentAccounts(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Orders, results and reports">Lab</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="health" />

    <div class="mb-4 flex flex-wrap items-end gap-3">
        <x-ui.segmented wire:model.live="status" name="status" label="Status" :options="['open' => 'To do', 'done' => 'Reported', 'all' => 'All']" class="w-72" />
        <x-ui.input wire:model.live.debounce.300ms="search" type="search" placeholder="Patient, MR no. or phone" class="w-72" aria-label="Search" />
        <x-ui.button class="ml-auto" wire:click="openOrder" data-walk-in-test>Walk-in test</x-ui.button>
    </div>

    @if ($orders->isEmpty())
        <x-ui.empty-state title="Nothing here" description="Tests ordered from visits and admissions show up here." />
    @else
        <x-ui.table :headers="['Test', 'Patient', 'Ordered', 'Status', '']" data-lab-orders>
            @foreach ($orders as $order)
                <tr wire:key="o-{{ $order->id }}">
                    <td class="px-4 py-2.5 text-sm"><a href="{{ route('lab.show', $order) }}" class="font-semibold hover:text-link" wire:navigate>{{ $order->test_name }}</a>
                        <span class="block text-xs text-ink-faint">{{ $order->number() }}{{ $order->results->contains(fn ($r) => $r->flag?->isOut()) ? ' · out of range' : '' }}</span></td>
                    <td class="px-4 py-2.5 text-sm">{{ $order->patient?->name }} <span class="block text-xs text-ink-faint">{{ $order->patient?->mr_no }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $order->created_at->timezone('Asia/Karachi')->format('d M g:i A') }}</td>
                    <td class="px-4 py-2.5 text-sm"><x-ui.badge>{{ $order->status->label() }}</x-ui.badge></td>
                    <td class="px-4 py-2.5 text-right">
                        @if ($canBill && $order->visit_id === null && $order->admission_id === null && $order->sale_id === null && $order->status !== LabOrderStatus::Cancelled)
                            <x-ui.button size="sm" variant="secondary" wire:click="openBill({{ $order->id }})">Bill</x-ui.button>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="lab-order">
        <form wire:submit="order" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Walk-in test</h2>
            @if ($chosenPatient)
                <p class="text-sm">For <strong>{{ $chosenPatient->name }}</strong> · {{ $chosenPatient->mr_no }} <button type="button" class="text-link hover:underline" wire:click="$set('patientId', null)">change</button></p>
            @else
                <x-ui.field label="Patient" name="patientId" for="labPatient"><x-ui.input wire:model.live.debounce.300ms="patientSearch" id="labPatient" /></x-ui.field>
                @foreach ($patientMatches as $m)
                    <button type="button" wire:click="choosePatient({{ $m->id }})" class="block w-full rounded px-3 py-1.5 text-left text-sm hover:bg-surface-sunken">{{ $m->name }} <span class="text-ink-faint">{{ $m->mr_no }}</span></button>
                @endforeach
            @endif
            <x-ui.field label="Test" name="testId" for="testId">
                <x-ui.select wire:model="testId" id="testId">
                    <option value="">Choose</option>
                    @foreach ($tests as $t)
                        <option value="{{ $t->id }}">{{ $t->name }} · Rs {{ number_format((float) $t->price) }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <div class="flex justify-end"><x-ui.button type="submit">Order</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="lab-bill" max-width="md">
        <form wire:submit="bill" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Bill the test</h2>
            <x-ui.field label="Paid now" name="paid" for="labPaid"><x-ui.input type="number" step="0.01" min="0" wire:model="paid" id="labPaid" /></x-ui.field>
            <x-sales.payment-method-picker :accounts="$paymentAccounts" :value="$paymentMethod" amount="paid" />
            <div class="flex justify-end"><x-ui.button type="submit">Bill</x-ui.button></div>
        </form>
    </x-ui.modal>
    <livewire:shop-accounts.quick-create />
</div>
