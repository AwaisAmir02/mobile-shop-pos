<?php

use App\Actions\Admissions;
use App\Actions\CustomerDeposits;
use App\Enums\BedStatus;
use App\Enums\DischargeType;
use App\Enums\SaleLineKind;
use App\Enums\ShopScreen;
use App\Livewire\Concerns\PicksPaymentMethod;
use App\Livewire\Concerns\Toasts;
use App\Models\Admission;
use App\Models\Bed;
use App\Models\BedStay;
use App\Models\Customer;
use App\Models\Patient;
use App\Models\ServiceItem;
use App\Support\PatientScope;
use Carbon\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * One admission, for the desk: the bed (and moving beds), the running bill
 * (charges so far plus room days), more advance, charges for procedures,
 * and discharge, which bills the room days and applies the advance. The
 * clinical part (reason, tests, discharge summary) is its own component,
 * shown only to clinical staff allowed to see this patient.
 */
new #[Layout('layouts.app')] #[Title('Admission')] class extends Component
{
    use PicksPaymentMethod, Toasts;

    #[Locked]
    public int $admissionId;

    public string $bedId = '';
    public string $chargeItemId = '';
    public string $chargeName = '';
    public string $chargePrice = '';
    public string $advance = '';
    public string $dischargeType = 'recovered';
    public string $dischargeAt = '';

    public function mount(Admission $admission): void
    {
        $this->admissionId = $admission->id;
        $this->paymentMethod = 'cash';
    }

    public function transfer(): void
    {
        $this->validate(['bedId' => ['required']], ['bedId.required' => 'Choose the bed.']);
        $this->act(fn () => Admissions::transfer($this->admission(), (int) $this->bedId, Auth::user()), 'Moved.', 'admission-transfer');
    }

    public function charge(): void
    {
        $item = $this->chargeItemId !== '' ? ServiceItem::findOrFail((int) $this->chargeItemId) : null;
        $line = $item
            ? ['kind' => SaleLineKind::Service->value, 'service_item_id' => $item->id, 'unit_price' => $this->chargePrice !== '' ? $this->chargePrice : null, 'quantity' => 1]
            : ['kind' => SaleLineKind::Custom->value, 'name' => $this->chargeName, 'unit_price' => $this->chargePrice, 'quantity' => 1];
        $this->act(fn () => Admissions::charge($this->admission(), [$line], Auth::user()), 'Added to the bill.', 'admission-charge');
        $this->reset(['chargeItemId', 'chargeName', 'chargePrice']);
    }

    public function receiveAdvance(): void
    {
        $this->validate(['advance' => ['required', 'numeric', 'min:1']]);
        [$method, $account] = $this->chosenPaymentMethod();
        $admission = $this->admission();
        $this->act(fn () => CustomerDeposits::receive(Customer::findOrFail($admission->customer_id), (float) $this->advance, now('Asia/Karachi')->toDateString(),
            $method, $account, Auth::id(), note: 'Advance for '.$admission->admission_no), 'Advance received.', 'admission-advance');
        $this->advance = '';
    }

    public function openDischarge(): void
    {
        $this->dischargeAt = now('Asia/Karachi')->format('Y-m-d\TH:i');
        $this->dispatch('open-modal', name: 'admission-discharge');
    }

    public function discharge(): void
    {
        $this->validate(['dischargeAt' => ['required', 'date']]);
        $at = Carbon::parse($this->dischargeAt, 'Asia/Karachi');
        $this->act(fn () => Admissions::discharge($this->admission(), DischargeType::from($this->dischargeType), Auth::user(), $at), 'Discharged. The advance is applied to the bill.', 'admission-discharge');
    }

    public function cancel(): void
    {
        $this->act(fn () => Admissions::cancel($this->admission(), Auth::user()), 'Admission cancelled.');
    }

    protected function act(callable $action, string $message, ?string $modal = null): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        if ($modal) {
            $this->dispatch('close-modal', name: $modal);
        }

        $this->toastSuccess($message);
    }

    protected function admission(): Admission
    {
        return Admission::with('patient', 'employee:id,name')->findOrFail($this->admissionId);
    }

    public function with(): array
    {
        $admission = $this->admission();
        $user = Auth::user();
        $stay = BedStay::query()->with('bed.room.ward')->where('admission_id', $admission->id)->latest('from_at')->first();

        return [
            'admission' => $admission,
            'patient' => $admission->patient,
            'payerName' => Customer::whereKey($admission->customer_id)->value('name'),
            'stay' => $stay,
            'bill' => Admissions::runningBill($admission),
            'roomDays' => $admission->isOpen() ? Admissions::roomDays($admission) : [],
            'freeBeds' => $admission->isOpen() ? Bed::query()->with('room.ward')->where('status', BedStatus::Free->value)->whereDoesntHave('openStay')->get() : collect(),
            'services' => ServiceItem::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'price']),
            'clinical' => $user->hasAccessTo(ShopScreen::HealthClinical) && PatientScope::allows($user, $admission->patient),
            'paymentAccounts' => $this->paymentAccounts(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="$admission->admission_no.' · '.$patient->mr_no.' · admitted '.$admission->admitted_at->timezone('Asia/Karachi')->format('d M Y g:i A').($admission->employee ? ' · '.$admission->employee->name : '')">
            {{ $patient->name }} <x-ui.badge>{{ $admission->status->label() }}</x-ui.badge>
            <x-slot name="actions">
                <x-ui.button variant="secondary" href="{{ route('wards.index') }}" wire:navigate>Beds</x-ui.button>
                <x-ui.button variant="secondary" href="{{ route('health.print', ['kind' => 'bill', 'id' => $admission->id]) }}" target="_blank">{{ $admission->isOpen() ? 'Interim bill' : 'Final bill' }}</x-ui.button>
            </x-slot>
        </x-ui.page-header>
    </x-slot>

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <x-ui.card class="p-5" data-running-bill>
                <h3 class="mb-3 text-sm font-semibold text-ink">Running bill</h3>
                @foreach ($bill['sales'] as $sale)
                    @foreach ($sale->items as $item)
                        <div class="flex justify-between border-b border-line py-1.5 text-sm" wire:key="i-{{ $item->id }}">
                            <span>{{ $sale->created_at->timezone('Asia/Karachi')->format('d M') }} · {{ $item->product_name }}{{ (float) $item->quantity != 1 ? ' × '.rtrim(rtrim((string) $item->quantity, '0'), '.') : '' }}</span>
                            <span>Rs {{ number_format((float) $item->line_total, 2) }}</span>
                        </div>
                    @endforeach
                @endforeach
                @foreach ($roomDays as $room)
                    <div class="flex justify-between border-b border-line py-1.5 text-sm text-ink-muted">
                        <span>Room days so far · {{ $room['label'] }} × {{ $room['days'] }}</span><span>Rs {{ number_format($room['days'] * $room['rate'], 2) }}</span>
                    </div>
                @endforeach
                <dl class="mt-3 grid grid-cols-2 gap-1 text-sm sm:grid-cols-4">
                    <div><dt class="text-xs text-ink-faint">Total</dt><dd class="font-semibold">Rs {{ number_format($bill['charges'] + $bill['room'], 2) }}</dd></div>
                    <div><dt class="text-xs text-ink-faint">Paid</dt><dd>Rs {{ number_format($bill['paid'], 2) }}</dd></div>
                    <div><dt class="text-xs text-ink-faint">Advance held</dt><dd>Rs {{ number_format($bill['held'], 2) }}</dd></div>
                    <div><dt class="text-xs text-ink-faint">Balance</dt><dd class="font-semibold">Rs {{ number_format($bill['balance'], 2) }}</dd></div>
                </dl>
            </x-ui.card>

            @if ($clinical)
                <livewire:admissions.summary :admission-id="$admission->id" :key="'sum-'.$admission->id" />
            @endif
        </div>

        <div class="space-y-4">
            <x-ui.card class="p-5 text-sm">
                <p class="text-xs text-ink-faint">{{ $admission->isOpen() ? 'In' : 'Was in' }}</p>
                <p class="font-semibold">{{ $stay?->bed?->fullLabel() ?? '—' }}</p>
                @if ($admission->isOpen())
                    <div class="mt-3 flex flex-wrap gap-2">
                        <x-ui.button size="sm" variant="secondary" x-on:click="$dispatch('open-modal', { name: 'admission-transfer' })">Move bed</x-ui.button>
                        <x-ui.button size="sm" variant="secondary" x-on:click="$dispatch('open-modal', { name: 'admission-charge' })" data-add-charge>Add charge</x-ui.button>
                        <x-ui.button size="sm" variant="secondary" x-on:click="$dispatch('open-modal', { name: 'admission-advance' })">More advance</x-ui.button>
                        <x-ui.button size="sm" wire:click="openDischarge" data-discharge>Discharge</x-ui.button>
                        @if ($bill['sales']->isEmpty())
                            <x-ui.button size="sm" variant="ghost" wire:click="cancel" wire:confirm="Cancel this admission? Only for one made by mistake.">Cancel</x-ui.button>
                        @endif
                    </div>
                @else
                    <p class="mt-2 text-ink-muted">Discharged {{ $admission->discharged_at?->timezone('Asia/Karachi')->format('d M Y g:i A') }}{{ $admission->discharge_type ? ' · '.$admission->discharge_type->label() : '' }}</p>
                @endif
            </x-ui.card>
            <x-ui.card class="p-5 text-sm">
                <p class="text-xs text-ink-faint">Payer</p>
                {{-- The account the bills and the advance are on: the patient's own, or the family member or employer who pays. --}}
                <p class="font-semibold text-ink" data-payer>{{ $payerName }}</p>
                <a href="{{ route('patients.show', $patient) }}" class="text-xs text-link hover:underline" wire:navigate>Patient's page</a>
            </x-ui.card>
        </div>
    </div>

    <x-ui.modal name="admission-transfer" max-width="md">
        <form wire:submit="transfer" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Move to another bed</h2>
            <x-ui.select wire:model="bedId" aria-label="Bed">
                <option value="">Choose a free bed</option>
                @foreach ($freeBeds as $bed)
                    <option value="{{ $bed->id }}">{{ $bed->fullLabel() }} · Rs {{ number_format((float) $bed->room?->daily_rate) }}/day</option>
                @endforeach
            </x-ui.select>
            <x-ui.error :messages="$errors->get('bedId')" />
            <div class="flex justify-end"><x-ui.button type="submit">Move</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="admission-charge" max-width="md">
        <form wire:submit="charge" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Add a charge</h2>
            <x-ui.field label="From your service menu" name="chargeItemId" for="chargeItem">
                <x-ui.select wire:model.live="chargeItemId" id="chargeItem">
                    <option value="">Something else</option>
                    @foreach ($services as $s)
                        <option value="{{ $s->id }}">{{ $s->name }} · Rs {{ number_format((float) $s->price) }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @if ($chargeItemId === '')
                <x-ui.field label="What" name="chargeName" for="chargeName"><x-ui.input wire:model="chargeName" id="chargeName" /></x-ui.field>
            @endif
            <x-ui.field label="{{ $chargeItemId === '' ? 'Amount' : 'Amount (empty for the menu price)' }}" name="chargePrice" for="chargePrice"><x-ui.input type="number" step="0.01" min="0" wire:model="chargePrice" id="chargePrice" /></x-ui.field>
            <x-ui.error :messages="collect($errors->getMessages())->flatten()->all()" />
            <div class="flex justify-end"><x-ui.button type="submit">Add</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="admission-advance" max-width="md">
        <form wire:submit="receiveAdvance" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Receive more advance</h2>
            <x-ui.field label="Amount" name="advance" for="moreAdvance"><x-ui.input type="number" step="0.01" min="1" wire:model="advance" id="moreAdvance" /></x-ui.field>
            <x-sales.payment-method-picker :accounts="$paymentAccounts" :value="$paymentMethod" amount="advance" />
            <div class="flex justify-end"><x-ui.button type="submit">Receive</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="admission-discharge" max-width="md">
        <form wire:submit="discharge" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Discharge {{ $patient->name }}</h2>
            <x-ui.field label="Outcome" name="dischargeType" for="dischargeType">
                <x-ui.select wire:model="dischargeType" id="dischargeType">
                    @foreach (DischargeType::cases() as $t)
                        <option value="{{ $t->value }}">{{ $t->label() }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="When" name="dischargeAt" for="dischargeAt"><x-ui.input type="datetime-local" wire:model="dischargeAt" id="dischargeAt" /></x-ui.field>
            <p class="text-sm text-ink-muted">The room days are billed to then, and the advance pays the bills as far as it goes. What is left is on the payer's dues.</p>
            <div class="flex justify-end"><x-ui.button type="submit">Discharge</x-ui.button></div>
        </form>
    </x-ui.modal>
    <livewire:shop-accounts.quick-create />
</div>
