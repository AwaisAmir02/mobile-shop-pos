<?php

use App\Actions\ClassAttendance;
use App\Actions\CustomerPayments;
use App\Actions\FeeVouchers;
use App\Enums\FeeChargeKind;
use App\Enums\FeeChargeStatus;
use App\Livewire\Concerns\ChoosesPaymentSource;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\CustomerReceipt;
use App\Models\FeeCharge;
use App\Models\FeeHead;
use App\Models\FeeVoucher;
use App\Models\Student;
use App\Services\CustomerReceiptPdfService;
use App\Support\ClassScope;
use App\Support\CustomerDuesStatement;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One family (Education group): the children, every fee voucher, what the
 * family owes in all (the one dues figure, CustomerDuesStatement), collecting
 * fees (one receipt that pays the oldest voucher first, anything extra kept
 * as an advance), charges waiting for the next voucher, and the parent link.
 *
 * Fees need a fee permission; the children and this month's attendance need
 * Students. A teacher limited to their own classes opens only families with
 * a child in them.
 */
new #[Layout('layouts.app')] #[Title('Family')] class extends Component
{
    use ChoosesPaymentSource, Toasts;

    public Customer $customer;

    public string $receiptAmount = '';
    public string $receiptNote = '';
    public bool $receiving = false;

    public string $chargeKind = 'charge';
    public string $chargeAmount = '';
    public string $chargeDescription = '';
    public string $chargeStudent = '';
    public string $chargeHead = '';

    public string $editName = '';
    public string $editPhone = '';

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    public function mount(Customer $customer): void
    {
        $this->customer = $customer;
        $sections = ClassScope::sectionIdsFor(Auth::user());
        $children = Student::query()->where('customer_id', $customer->id);
        abort_unless($children->exists(), 404);
        abort_unless($sections === null || (clone $children)->whereIn('class_section_id', $sections)->exists(), 404);
    }

    protected function canFees(): bool
    {
        // Fee vouchers are their own plan row: off its plan, the family page shows the children only.
        return (Auth::user()->hasAccessTo('fee-vouchers') || Auth::user()->hasAccessTo('fee-setup'))
            && Auth::user()->shop->usesTool(\App\Enums\EducationTool::Fees);
    }

    public function openReceive(): void
    {
        abort_unless($this->canFees(), 403);
        $this->receiptAmount = '';
        $this->receiptNote = '';
        $this->paidFrom = 'cash';
        $this->receiving = true;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'collect-form');
    }

    public function closeReceive(): void
    {
        $this->receiving = false;
        $this->dispatch('close-modal', name: 'collect-form');
    }

    public function receive(): void
    {
        abort_unless($this->canFees(), 403);
        $this->validate([
            'receiptAmount' => ['required', 'numeric', 'min:1', 'max:9999999999'],
            'receiptNote' => ['nullable', 'string', 'max:200'],
        ], [], ['receiptAmount' => 'amount', 'receiptNote' => 'note']);

        [$method, $accountId] = $this->paidFromParts();
        $receipt = CustomerPayments::receiveAtCounter($this->customer, (float) $this->receiptAmount, $method, $accountId, Auth::id(), $this->receiptNote);

        $this->receiving = false;
        $this->dispatch('close-modal', name: 'collect-form');
        $this->toastSuccess('Rs '.number_format((float) $receipt->amount, 2).' received. Receipt '.$receipt->number().'.');
    }

    public function downloadReceipt(int $id, CustomerReceiptPdfService $pdf): StreamedResponse
    {
        abort_unless($this->canFees(), 403);

        return $pdf->download(CustomerReceipt::query()->where('customer_id', $this->customer->id)->findOrFail($id));
    }

    public function openCharge(string $kind = 'charge'): void
    {
        abort_unless(Auth::user()->hasAccessTo('fee-setup'), 403);
        $this->chargeKind = FeeChargeKind::from($kind)->value;
        $this->reset(['chargeAmount', 'chargeDescription', 'chargeStudent', 'chargeHead']);
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'charge-form');
    }

    public function addCharge(): void
    {
        abort_unless(Auth::user()->hasAccessTo('fee-setup') && $this->canFees(), 403);

        try {
            FeeVouchers::addCharge($this->customer, FeeChargeKind::from($this->chargeKind), (float) $this->chargeAmount, $this->chargeDescription, $this->chargeStudent !== '' ? (int) $this->chargeStudent : null, $this->chargeHead !== '' ? (int) $this->chargeHead : null, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'charge-form');
        $this->toastSuccess('Added. It goes on the family\'s next voucher.');
    }

    public function cancelCharge(int $id): void
    {
        abort_unless(Auth::user()->hasAccessTo('fee-setup') && $this->canFees(), 403);

        try {
            FeeVouchers::cancelCharge(FeeCharge::query()->where('customer_id', $this->customer->id)->findOrFail($id));
            $this->toastSuccess('Removed.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function openEditFamily(): void
    {
        $this->editName = $this->customer->name;
        $this->editPhone = (string) $this->customer->phone;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'family-form');
    }

    public function saveFamily(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);
        $this->validate(['editName' => ['required', 'string', 'max:100'], 'editPhone' => ['nullable', 'string', 'max:30']], [], ['editName' => 'name', 'editPhone' => 'mobile']);
        $this->customer->update(['name' => trim($this->editName), 'phone' => trim($this->editPhone) ?: null]);
        $this->dispatch('close-modal', name: 'family-form');
        $this->toastSuccess('Saved.');
    }

    public function rotateLink(): void
    {
        abort_unless($this->canFees(), 403);
        $this->customer->rotateLedgerToken();
        $this->toastSuccess('A new link was made. The old one no longer opens.');
    }

    public function with(): array
    {
        $canFees = $this->canFees();
        $monthStart = now('Asia/Karachi')->startOfMonth()->toDateString();
        $today = now('Asia/Karachi')->toDateString();
        $children = Student::query()->with('section.schoolClass')->where('customer_id', $this->customer->id)->orderBy('status')->orderBy('admitted_on')->get();

        return [
            'children' => $children,
            'attendance' => $children->filter(fn (Student $s) => $s->isActive())->mapWithKeys(fn (Student $s) => [$s->id => ClassAttendance::summary($s, $monthStart, $today)]),
            'canFees' => $canFees,
            'canSetup' => Auth::user()->hasAccessTo('fee-setup'),
            'vouchers' => $canFees ? FeeVoucher::query()->with([
                'semester',
                'sale' => fn ($q) => $q->withoutGlobalScopes()->withSum('payments', 'amount')->withSum('returns', 'due_reduction'),
            ])->where('customer_id', $this->customer->id)->orderByDesc('period')->orderByDesc('id')->limit(36)->get() : collect(),
            'owes' => $canFees ? round(CustomerDuesStatement::for($this->customer)->total(), 2) : 0.0,
            'pending' => $canFees ? FeeCharge::query()->with('student')->where('customer_id', $this->customer->id)->where('status', FeeChargeStatus::Pending->value)->orderBy('id')->get() : collect(),
            'receipts' => $canFees ? CustomerReceipt::query()->where('customer_id', $this->customer->id)->latest('id')->limit(10)->get() : collect(),
            'heads' => FeeHead::query()->where('is_active', true)->orderBy('sort_order')->orderBy('id')->get(),
            'plan' => $this->receiving && is_numeric($this->receiptAmount) && (float) $this->receiptAmount > 0 ? CustomerPayments::allocate($this->customer, (float) $this->receiptAmount) : [],
            'link' => $canFees ? $this->customer->ledgerUrl() : null,
            'limited' => ClassScope::limited(Auth::user()),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('students.index') }}" back-label="Students" subtitle="{{ $customer->phone }}">
            {{ $customer->name }}
            @unless ($limited)
                <x-slot name="actions">
                    <x-ui.button variant="secondary" href="{{ route('students.index', ['family' => $customer->id]) }}" wire:navigate>Add a child</x-ui.button>
                </x-slot>
            @endunless
        </x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
        @unless ($limited)
            <x-ui.button variant="secondary" wire:click="openEditFamily">Edit family</x-ui.button>
        @endunless
        @if ($canFees)
            <x-ui.button wire:click="openReceive" data-collect>Collect Fee</x-ui.button>
        @endif
    </div>

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <x-ui.card :padding="false">
                <h2 class="border-b border-line px-5 py-3 text-base font-bold text-ink">Children</h2>
                <ul class="divide-y divide-line text-sm" data-children>
                    @foreach ($children as $child)
                        <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-3">
                            <span>
                                <span class="font-semibold text-ink">{{ $child->name }}</span>
                                <span class="block text-xs text-ink-faint">{{ $child->admission_no }} · {{ $child->classLabel() }}{{ $child->isActive() ? '' : ' · left' }}</span>
                            </span>
                            @isset($attendance[$child->id])
                                <span class="text-xs text-ink-muted">This month: {{ $attendance[$child->id]['present'] + $attendance[$child->id]['late'] }} present · {{ $attendance[$child->id]['absent'] }} absent{{ $attendance[$child->id]['leave'] ? ' · '.$attendance[$child->id]['leave'].' leave' : '' }}</span>
                            @endisset
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>

            @if ($canFees)
                <x-ui.card :padding="false">
                    <h2 class="border-b border-line px-5 py-3 text-base font-bold text-ink">Fee vouchers</h2>
                    @if ($vouchers->isEmpty())
                        <p class="px-5 py-6 text-sm text-ink-faint">No vouchers yet. They are issued under Fee Vouchers.</p>
                    @else
                        <x-ui.table :headers="['Voucher', 'Month', 'Total', 'Owed', 'Status']" data-family-vouchers>
                            @foreach ($vouchers as $voucher)
                                <tr wire:key="fv-{{ $voucher->id }}">
                                    <td class="px-4 py-2 text-sm"><a href="{{ route('fee-vouchers.show', $voucher) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $voucher->number() }}</a></td>
                                    <td class="px-4 py-2 text-sm text-ink-muted">{{ $voucher->semester_id ? $voucher->periodLabel() : $voucher->period->format('M Y') }}</td>
                                    <td class="px-4 py-2 text-sm tabular-nums">Rs {{ number_format($voucher->total(), 0) }}</td>
                                    <td class="px-4 py-2 text-sm tabular-nums">{{ $voucher->amountDue() > 0 ? 'Rs '.number_format($voucher->amountDue(), 0) : '—' }}</td>
                                    <td class="px-4 py-2 text-sm"><x-ui.badge :variant="$voucher->statusVariant()">{{ $voucher->statusLabel() }}</x-ui.badge></td>
                                </tr>
                            @endforeach
                        </x-ui.table>
                    @endif
                </x-ui.card>
            @endif
        </div>

        @if ($canFees)
            <div class="space-y-4">
                <x-ui.card>
                    <p class="text-sm text-ink-faint">Owes in all</p>
                    <p class="mt-1 text-display-sm font-extrabold tabular-nums {{ $owes > 0 ? 'text-danger' : 'text-success' }}" data-family-owes>Rs {{ number_format(max(0, $owes), 2) }}</p>
                    @if ($owes < 0)
                        <p class="text-sm text-success">Advance with the school: Rs {{ number_format(abs($owes), 2) }}. It counts against the next voucher.</p>
                    @endif
                    <div class="mt-3 flex flex-wrap gap-2">
                        <x-ui.button size="sm" wire:click="openReceive">Collect Fee</x-ui.button>
                        @if ($customer->phone && ($wa = \App\Actions\JobCards::whatsappLink($customer->phone, 'Assalam o Alaikum '.$customer->name.', your fee account with '.auth()->user()->shop->invoiceDisplayName().': '.$link)))
                            <x-ui.button size="sm" variant="secondary" href="{{ $wa }}" target="_blank" data-send-link>Send link</x-ui.button>
                        @endif
                    </div>
                </x-ui.card>

                <x-ui.card>
                    <div class="flex items-center justify-between gap-2">
                        <h2 class="text-sm font-bold text-ink">Waiting for the next voucher</h2>
                        @if ($canSetup)
                            <span class="flex gap-1">
                                <x-ui.button size="sm" variant="ghost" wire:click="openCharge('charge')">Charge</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="openCharge('fine')">Fine</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="openCharge('concession')">Concession</x-ui.button>
                            </span>
                        @endif
                    </div>
                    @forelse ($pending as $charge)
                        <p class="mt-2 flex items-center justify-between gap-2 text-sm" wire:key="charge-{{ $charge->id }}">
                            <span>{{ $charge->description }}<span class="block text-xs text-ink-faint">{{ $charge->kind->label() }}{{ $charge->student ? ' · '.$charge->student->name : '' }}</span></span>
                            <span class="shrink-0 tabular-nums {{ $charge->kind->reduces() ? 'text-success' : 'text-ink' }}">{{ $charge->kind->reduces() ? '− ' : '' }}Rs {{ number_format((float) $charge->amount, 0) }}
                                @if ($canSetup)<button type="button" wire:click="cancelCharge({{ $charge->id }})" class="ml-1 text-xs font-semibold text-link hover:underline">Remove</button>@endif
                            </span>
                        </p>
                    @empty
                        <p class="mt-2 text-sm text-ink-faint">Nothing waiting.</p>
                    @endforelse
                </x-ui.card>

                <x-ui.card>
                    <h2 class="text-sm font-bold text-ink">Parent link</h2>
                    <p class="mt-1 text-xs text-ink-faint">Fees and payments, open to whoever has the link. Attendance opens only with a code sent to {{ $customer->phone ?: 'the family\'s mobile' }}.</p>
                    <p class="mt-2 break-all text-xs text-link" data-parent-link>{{ $link }}</p>
                    <x-ui.button size="sm" variant="ghost" class="mt-2" wire:click="rotateLink" wire:confirm="Make a new link? The old one will stop opening.">New link</x-ui.button>
                </x-ui.card>

                @if ($receipts->isNotEmpty())
                    <x-ui.card>
                        <h2 class="text-sm font-bold text-ink">Receipts</h2>
                        @foreach ($receipts as $receipt)
                            <p class="mt-2 flex justify-between text-sm"><button type="button" wire:click="downloadReceipt({{ $receipt->id }})" class="font-semibold text-link hover:underline">{{ $receipt->number() }}</button><span class="tabular-nums text-ink-muted">{{ $receipt->receipt_date->format('d M') }} · Rs {{ number_format((float) $receipt->amount, 0) }}</span></p>
                        @endforeach
                    </x-ui.card>
                @endif
            </div>
        @endif
    </div>

    <x-ui.modal name="collect-form" max-width="md">
        <form wire:submit="receive" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Collect fee from {{ $customer->name }}</h2>
            <p class="text-sm text-ink-muted">Owes Rs {{ number_format(max(0, $owes), 2) }}. The oldest voucher is paid first; anything more is kept as an advance.</p>
            <x-ui.field label="Amount received" name="receiptAmount" for="receiptAmount"><x-ui.input wire:model.live.debounce.400ms="receiptAmount" id="receiptAmount" type="number" step="1" min="1" /></x-ui.field>
            <x-ledger.paid-from :value="$paidFrom" label="Paid into" />
            <x-ui.field label="Note" name="receiptNote" for="receiptNote" help="Optional"><x-ui.input wire:model="receiptNote" id="receiptNote" /></x-ui.field>
            @if ($plan !== [])
                <ul class="space-y-1 rounded-lg bg-surface-sunken p-3 text-sm" data-allocation>
                    @foreach ($plan as $part)
                        <li class="flex justify-between gap-2"><span>{{ $part['label'] }} <span class="text-ink-faint">{{ $part['reference'] }}</span></span><span class="tabular-nums">Rs {{ number_format($part['amount'], 2) }}</span></li>
                    @endforeach
                </ul>
            @endif
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" wire:click="closeReceive">Cancel</x-ui.button><x-ui.button type="submit">Receive</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="charge-form" max-width="md">
        <form wire:submit="addCharge" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ \App\Enums\FeeChargeKind::from($chargeKind)->label() }} for the next voucher</h2>
            <p class="text-sm text-ink-muted">{{ $chargeKind === 'concession' ? 'Comes off the family\'s next voucher.' : 'Goes on the family\'s next voucher.' }} To change an unpaid voucher now, open it and use Fine or Concession there.</p>
            <div class="grid grid-cols-2 gap-3">
                <x-ui.field label="Amount (Rs)" name="chargeAmount" for="chargeAmount"><x-ui.input wire:model="chargeAmount" id="chargeAmount" type="number" step="1" min="1" /></x-ui.field>
                <x-ui.field label="For" name="chargeStudent" for="chargeStudent">
                    <x-ui.select wire:model="chargeStudent" id="chargeStudent"><option value="">The family</option>@foreach ($children->filter->isActive() as $child)<option value="{{ $child->id }}">{{ $child->name }}</option>@endforeach</x-ui.select>
                </x-ui.field>
            </div>
            <x-ui.field label="What for" name="chargeDescription" for="chargeDescription"><x-ui.input wire:model="chargeDescription" id="chargeDescription" placeholder="{{ $chargeKind === 'concession' ? 'Sibling concession, hardship…' : ($chargeKind === 'fine' ? 'Late fine for October' : 'Admission fee, books, trip…') }}" /></x-ui.field>
            @if ($chargeKind === 'charge')
                <x-ui.field label="Fee head" name="chargeHead" for="chargeHead" help="Optional, for the reports">
                    <x-ui.select wire:model="chargeHead" id="chargeHead"><option value="">—</option>@foreach ($heads as $head)<option value="{{ $head->id }}">{{ $head->name }}</option>@endforeach</x-ui.select>
                </x-ui.field>
            @endif
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'charge-form' })">Cancel</x-ui.button><x-ui.button type="submit">Add</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="family-form" max-width="sm">
        <form wire:submit="saveFamily" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Family</h2>
            <x-ui.field label="Parent's name" name="editName" for="editName"><x-ui.input wire:model="editName" id="editName" /></x-ui.field>
            <x-ui.field label="Mobile" name="editPhone" for="editPhone" help="Fee notices, absence alerts and the parent link's code go here."><x-ui.input wire:model="editPhone" id="editPhone" inputmode="tel" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'family-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
