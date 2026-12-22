<?php

use App\Actions\Retainers;
use App\Enums\CompanyTool;
use App\Enums\RetainerStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\Retainer;
use App\Models\RetainerBill;
use App\Models\RetainerExtra;
use App\Support\BatchExpiry;
use App\Support\ProjectScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Monthly retainers (Company group P1, App\Actions\Retainers): each bills
 * itself on its day of the month, from its start date until it ends, as an
 * unpaid invoice with the shop's sales tax. One with included hours shows
 * this month's use, and asks what to charge for a finished month's hours over
 * them; nothing over is charged without that.
 */
new #[Layout('layouts.app')] #[Title('Retainers')] class extends Component
{
    use Toasts;

    public ?int $editingId = null;
    public string $customerId = '';
    public string $name = '';
    public string $amount = '';
    public string $billDay = '1';
    public string $startsOn = '';
    public string $endsOn = '';
    // Company group P2: billed in a foreign currency at the rate set here.
    public string $currency = '';
    public string $exchangeRate = '';
    // The hours a month includes, what an extra one bills, and how many unused ones carry over.
    public string $includedHours = '';
    public string $hourlyRate = '';
    public string $rolloverHours = '';

    // Deciding a month's hours over the allowance.
    public ?int $extraRetainerId = null;
    public string $extraPeriod = '';
    public string $extraHours = '';
    public string $extraRate = '';

    /** Hours are logged on Timesheets, which comes with Projects. */
    protected function countsHours(): bool
    {
        return Auth::user()->shop->usesTool(CompanyTool::Projects);
    }

    public function openExtra(int $id, string $period): void
    {
        $retainer = Retainer::findOrFail($id);
        $over = Retainers::months($retainer)[$period]['over'] ?? 0;
        $this->extraRetainerId = $retainer->id;
        $this->extraPeriod = $period;
        $this->extraHours = (string) $over;
        $this->extraRate = $retainer->hourly_rate !== null ? (string) (0 + $retainer->hourly_rate) : '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'retainer-extra');
    }

    public function decideExtra(bool $charge): void
    {
        try {
            $extra = Retainers::decideExtra(Retainer::findOrFail($this->extraRetainerId), $this->extraPeriod, $charge ? $this->extraHours : 0, $this->extraRate, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'retainer-extra');
        $this->toastSuccess((float) $extra->hours > 0 ? (Retainers::hasNextBill($extra->retainer) ? 'Approved. They go on the next invoice.' : 'Approved. No more invoices are coming, so bill them here.') : 'Not charged.');
    }

    public function undoExtra(int $extraId): void
    {
        $this->attempt(function () use ($extraId) {
            Retainers::undoExtra(RetainerExtra::findOrFail($extraId));

            return 'Undone. Decide again when you are ready.';
        });
    }

    public function billExtras(int $id): void
    {
        $this->attempt(fn () => 'Billed as '.Retainers::billExtras(Retainer::findOrFail($id), Auth::id())->invoiceNumber().'.');
    }

    protected function attempt(\Closure $action): void
    {
        try {
            $this->toastSuccess($action());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function openForm(?int $id = null): void
    {
        $this->resetErrorBag();
        $this->editingId = $id;
        $retainer = $id ? Retainer::findOrFail($id) : null;
        $this->customerId = (string) ($retainer?->customer_id ?? '');
        $this->name = (string) ($retainer?->name ?? '');
        $this->amount = $retainer ? (string) (0 + $retainer->amount) : '';
        $this->billDay = (string) ($retainer?->bill_day ?? 1);
        $this->startsOn = $retainer?->starts_on->toDateString() ?? BatchExpiry::today();
        $this->endsOn = (string) $retainer?->ends_on?->toDateString();
        $this->currency = (string) $retainer?->currency?->value;
        $this->exchangeRate = $retainer?->exchange_rate !== null ? rtrim(rtrim((string) $retainer->exchange_rate, '0'), '.') : '';
        $this->includedHours = $retainer?->included_hours !== null ? (string) (0 + $retainer->included_hours) : '';
        $this->hourlyRate = $retainer?->hourly_rate !== null ? (string) (0 + $retainer->hourly_rate) : '';
        $this->rolloverHours = $retainer?->rollover_hours !== null ? (string) (0 + $retainer->rollover_hours) : '';
        $this->dispatch('open-modal', name: 'retainer-form');
    }

    public function save(): void
    {
        try {
            Retainers::save(
                $this->editingId ? Retainer::findOrFail($this->editingId) : null,
                Auth::user()->shop_id, (int) $this->customerId, $this->name, $this->amount, $this->billDay,
                $this->startsOn, $this->endsOn ?: null, Auth::id(), $this->currency, $this->exchangeRate,
                ...($this->countsHours() ? [$this->includedHours, $this->hourlyRate, $this->rolloverHours] : []),
            );
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'retainer-form');
        $this->toastSuccess('Retainer saved. It bills itself on its day each month.');
    }

    public function billNow(int $id): void
    {
        try {
            $sale = Retainers::billNow(Retainer::findOrFail($id), Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $sale ? $this->toastSuccess('Billed as '.$sale->invoiceNumber().'.') : $this->toastError('Nothing is due on this retainer yet.');
    }

    public function billAgain(int $billId): void
    {
        try {
            $sale = Retainers::billAgain(RetainerBill::findOrFail($billId), Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Billed again as '.$sale->invoiceNumber().'.');
    }

    public function setStatus(int $id, string $status): void
    {
        try {
            Retainers::setStatus(Retainer::findOrFail($id), RetainerStatus::from($status));
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Retainer '.mb_strtolower(RetainerStatus::from($status)->label()).'.');
    }

    public function with(): array
    {
        $retainers = Retainer::query()->with(['customer', 'bills.sale', 'extras.sale'])->orderByRaw("FIELD(status, 'active', 'paused', 'ended')")->orderBy('name')->get();
        $countsHours = $this->countsHours();

        return [
            'retainers' => $retainers,
            'countsHours' => $countsHours,
            'months' => $countsHours ? $retainers->mapWithKeys(fn (Retainer $retainer) => [$retainer->id => Retainers::months($retainer)]) : collect(),
            'profits' => ProjectScope::seesCosts(Auth::user()) ? $retainers->mapWithKeys(fn (Retainer $retainer) => [$retainer->id => Retainers::profit($retainer)]) : collect(),
            'customers' => Customer::query()->orderBy('name')->limit(500)->get(['id', 'name', 'business_name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="A fixed amount billed to a client every month, by itself">Retainers</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex justify-end" data-page-actions>
        <x-ui.button wire:click="openForm" data-new-retainer>New Retainer</x-ui.button>
    </div>

    @if ($retainers->isEmpty())
        <x-ui.empty-state title="No retainers yet" description="Add a client's monthly retainer and it bills itself on its day each month." />
    @else
        <div class="space-y-4" data-retainers>
            @foreach ($retainers as $retainer)
                <x-ui.card wire:key="retainer-{{ $retainer->id }}">
                    <div class="flex flex-wrap items-start justify-between gap-3">
                        <div>
                            <h2 class="text-base font-bold text-ink">{{ $retainer->name }}</h2>
                            <p class="text-sm text-ink-muted">{{ $retainer->customer?->business_name ?: $retainer->customer?->name }} · {{ $retainer->currency ? $retainer->currency->format($retainer->amount).' at Rs '.rtrim(rtrim(number_format((float) $retainer->exchange_rate, 4), '0'), '.') : 'Rs '.number_format((float) $retainer->amount, 2) }} a month, billed on day {{ $retainer->bill_day }} · from {{ $retainer->starts_on->format('d M Y') }}{{ $retainer->ends_on ? ' to '.$retainer->ends_on->format('d M Y') : '' }} · {{ $retainer->status->label() }}</p>
                        </div>
                        <div class="flex flex-wrap gap-2">
                            @if ($retainer->status !== \App\Enums\RetainerStatus::Ended)
                                <x-ui.button size="sm" variant="ghost" wire:click="openForm({{ $retainer->id }})">Edit</x-ui.button>
                            @endif
                            @if ($retainer->isActive())
                                <x-ui.button size="sm" variant="secondary" wire:click="billNow({{ $retainer->id }})" data-bill-now="{{ $retainer->id }}">Bill now</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="setStatus({{ $retainer->id }}, 'paused')">Pause</x-ui.button>
                            @elseif ($retainer->status === \App\Enums\RetainerStatus::Paused)
                                <x-ui.button size="sm" variant="secondary" wire:click="setStatus({{ $retainer->id }}, 'active')">Resume</x-ui.button>
                            @endif
                            @if ($retainer->status !== \App\Enums\RetainerStatus::Ended)
                                <x-ui.button size="sm" variant="ghost" wire:click="setStatus({{ $retainer->id }}, 'ended')" confirm="End {{ $retainer->name }}? It stops billing for good.">End</x-ui.button>
                            @endif
                        </div>
                    </div>
                    @include('livewire.retainers.partials.hours', ['months' => $months[$retainer->id] ?? [], 'profit' => $profits[$retainer->id] ?? null])
                    @if ($retainer->bills->isNotEmpty())
                        <ul class="mt-3 divide-y divide-line text-sm">
                            @foreach ($retainer->bills->take(6) as $bill)
                                <li class="flex items-center justify-between py-1.5" wire:key="rbill-{{ $bill->id }}">
                                    <span class="text-ink-muted">{{ \Carbon\Carbon::createFromFormat('Y-m-d', $bill->period.'-01')->format('M Y') }}</span>
                                    @if ($bill->sale && ! $bill->sale->isCancelled())
                                        <a href="{{ route('sales.show', $bill->sale) }}" class="font-semibold text-link">{{ $bill->sale->invoiceNumber() }}<span class="ml-2 font-normal text-ink-faint">{{ $bill->sale->amountDue() > 0 ? 'Rs '.number_format($bill->sale->amountDue(), 2).' due' : 'Paid' }}</span></a>
                                    @else
                                        <span class="text-ink-faint">Invoice cancelled <x-ui.button size="sm" variant="ghost" wire:click="billAgain({{ $bill->id }})" data-bill-again="{{ $bill->id }}">Bill again</x-ui.button></span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                    @endif
                </x-ui.card>
            @endforeach
        </div>
    @endif

    <x-ui.modal name="retainer-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-retainer-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit retainer' : 'New retainer' }}</h2>
            <x-ui.field label="Client" name="customerId" for="retainerCustomer">
                <select wire:model="customerId" id="retainerCustomer" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Choose…</option>
                    @foreach ($customers as $customer)
                        <option value="{{ $customer->id }}">{{ $customer->business_name ?: $customer->name }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <x-ui.field label="For" name="name" for="retainerName"><x-ui.input wire:model="name" id="retainerName" placeholder="Social media management" /></x-ui.field>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Billed in" name="currency" for="retainerCurrency" help="A foreign client: no sales tax">
                    <select wire:model.live="currency" id="retainerCurrency" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link" data-retainer-currency>
                        <option value="">Pakistani rupee (PKR)</option>
                        @foreach (\App\Enums\Currency::options() as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                @if ($currency !== '')
                    <x-ui.field label="Exchange rate" name="exchangeRate" for="retainerRate" :help="'Rupees for 1 '.$currency.': each month is billed at this. Keep it current.'"><x-ui.input wire:model="exchangeRate" id="retainerRate" type="number" min="0" step="0.0001" /></x-ui.field>
                @endif
                <x-ui.field :label="'Monthly amount ('.($currency !== '' ? $currency : 'Rs').')'" name="amount" for="retainerAmount"><x-ui.input wire:model="amount" id="retainerAmount" type="number" min="0" step="0.01" /></x-ui.field>
                <x-ui.field label="Bill on day" name="billDay" for="retainerBillDay" help="1 to 28"><x-ui.input wire:model="billDay" id="retainerBillDay" type="number" min="1" max="28" step="1" /></x-ui.field>
                <x-ui.field label="Starts" name="startsOn" for="retainerStarts"><x-ui.input wire:model="startsOn" id="retainerStarts" type="date" /></x-ui.field>
                <x-ui.field label="Ends" name="endsOn" for="retainerEnds" help="Optional"><x-ui.input wire:model="endsOn" id="retainerEnds" type="date" /></x-ui.field>
            </div>
            @if ($countsHours)
                <fieldset class="grid gap-3 border-t border-line pt-4 sm:grid-cols-3">
                    <legend class="sr-only">Hours</legend>
                    <x-ui.field label="Hours included" name="includedHours" for="retainerHours" help="A month. Blank: not counted"><x-ui.input wire:model="includedHours" id="retainerHours" type="number" min="0" step="0.25" /></x-ui.field>
                    <x-ui.field :label="'Extra hour ('.($currency !== '' ? $currency : 'Rs').')'" name="hourlyRate" for="retainerHourly" help="Charged only once you approve"><x-ui.input wire:model="hourlyRate" id="retainerHourly" type="number" min="0" step="0.01" /></x-ui.field>
                    <x-ui.field label="Carry over up to" name="rolloverHours" for="retainerRollover" help="Unused hours, into the next month only. Blank: none"><x-ui.input wire:model="rolloverHours" id="retainerRollover" type="number" min="0" step="0.25" /></x-ui.field>
                </fieldset>
            @endif
            <p class="text-xs text-ink-faint">Each month's invoice is made on its day, unpaid, with your sales tax. Changes apply to months not billed yet.</p>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'retainer-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    @if ($countsHours)
    <x-ui.modal name="retainer-extra" max-width="md">
        <form wire:submit="decideExtra(true)" class="space-y-4 p-6" data-extra-form>
            <h2 class="text-lg font-bold text-ink">Extra hours{{ $extraPeriod !== '' ? ' in '.\Carbon\CarbonImmutable::parse($extraPeriod.'-01')->format('F Y') : '' }}</h2>
            <p class="text-sm text-ink-muted">Hours worked over the ones included. Charge all of them, some, or none.</p>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Hours to charge" name="extraHours" for="extraHours"><x-ui.input wire:model="extraHours" id="extraHours" type="number" min="0" step="0.25" /></x-ui.field>
                <x-ui.field label="Each hour bills" name="extraRate" for="extraRate"><x-ui.input wire:model="extraRate" id="extraRate" type="number" min="0" step="0.01" /></x-ui.field>
            </div>
            <div class="flex flex-wrap justify-end gap-3"><x-ui.button type="button" variant="secondary" wire:click="decideExtra(false)">Don't charge</x-ui.button><x-ui.button type="submit">Approve</x-ui.button></div>
        </form>
    </x-ui.modal>
    @endif
</div>
