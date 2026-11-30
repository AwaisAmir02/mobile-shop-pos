<?php

use App\Actions\FeeVouchers;
use App\Livewire\Concerns\Toasts;
use App\Models\ClassSection;
use App\Models\SchoolClass;
use App\ReportQueries\FeeDefaulters;
use App\ReportQueries\FeeVoucherRegister;
use App\Services\FeeVoucherPdfService;
use App\Support\ClassScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Fee Vouchers (Education group), kept apart from Sales: the month's vouchers
 * family by family, issuing a month's vouchers for a class or the whole
 * school in one go, the families behind on fees, and the month class by
 * class. Printing gives one page per family (parent and school copy).
 */
new #[Layout('layouts.app')] #[Title('Fee Vouchers')] class extends Component
{
    use Toasts;

    #[Url(except: 'vouchers')]
    public string $tab = 'vouchers';

    #[Url(except: '')]
    public string $month = '';

    #[Url(except: '')]
    public string $status = '';

    #[Url(as: 'class', except: '')]
    public string $classId = '';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    /** @var list<string> section ids to issue for; empty = whole school */
    public array $issueSections = [];
    public string $issueMonth = '';
    public string $issuedOn = '';
    public string $dueOn = '';

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    public function mount(): void
    {
        $this->month = $this->month !== '' ? $this->month : now('Asia/Karachi')->format('Y-m');
    }

    public function openIssue(): void
    {
        abort_unless($this->canSetup(), 403);
        $this->issueMonth = $this->month;
        $this->issuedOn = now('Asia/Karachi')->toDateString();
        $this->dueOn = FeeVouchers::defaultDueOn(Auth::user()->shop, $this->issueMonth, $this->issuedOn);
        $this->issueSections = [];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'issue-form');
    }

    public function updatedIssueMonth(): void
    {
        if ($this->issueMonth !== '' && $this->issuedOn !== '') {
            $this->dueOn = FeeVouchers::defaultDueOn(Auth::user()->shop, $this->issueMonth, $this->issuedOn);
        }
    }

    public function issue(): void
    {
        abort_unless($this->canSetup(), 403);
        $this->validate(['issueMonth' => ['required', 'date_format:Y-m'], 'issuedOn' => ['required', 'date'], 'dueOn' => ['required', 'date']], [], ['issueMonth' => 'month', 'issuedOn' => 'issue date', 'dueOn' => 'due date']);

        try {
            $result = FeeVouchers::generate(Auth::user()->shop_id, $this->issueMonth, $this->sectionIds(), $this->issuedOn, $this->dueOn, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'issue-form');
        $this->month = $this->issueMonth;
        $this->tab = 'vouchers';
        $result['issued'] > 0
            ? $this->toastSuccess($result['issued'].' '.str('voucher')->plural($result['issued']).' issued, Rs '.number_format($result['total'], 0).' in all.')
            : $this->toastError('Nothing was due: every child here already has this month\'s voucher, or no fees are set for their class.');
    }

    public function print(FeeVoucherPdfService $pdf): ?StreamedResponse
    {
        $vouchers = $this->register()->vouchers($this->status === 'cancelled' ? '' : $this->status, $this->classId !== '' ? (int) $this->classId : null, $this->search);

        if ($vouchers->isEmpty()) {
            $this->toastError('No vouchers to print.');

            return null;
        }

        return $pdf->downloadMany($vouchers, 'fee-vouchers-'.$this->month);
    }

    protected function canSetup(): bool
    {
        return Auth::user()->hasAccessTo('fee-setup') && ! ClassScope::limited(Auth::user());
    }

    /** @return list<int>|null */
    protected function sectionIds(): ?array
    {
        return $this->issueSections === [] ? null : array_map('intval', $this->issueSections);
    }

    protected function register(): FeeVoucherRegister
    {
        return new FeeVoucherRegister(Auth::user()->shop_id, $this->month, ClassScope::sectionIdsFor(Auth::user()));
    }

    public function with(): array
    {
        $register = $this->register();
        $shopId = Auth::user()->shop_id;
        $preview = null;

        if ($this->issueMonth !== '' && $this->issuedOn !== '' && preg_match('/^\d{4}-\d{2}$/', $this->issueMonth)) {
            $plans = FeeVouchers::preview($shopId, $this->issueMonth, $this->sectionIds(), $this->issuedOn);
            $preview = ['families' => $plans->count(), 'total' => round($plans->sum('total'), 2)];
        }

        return [
            'summary' => $register->summary(),
            'vouchers' => $this->tab === 'vouchers' ? $register->vouchers($this->status, $this->classId !== '' ? (int) $this->classId : null, $this->search) : collect(),
            'defaulters' => $this->tab === 'defaulters' ? (new FeeDefaulters($shopId, ClassScope::sectionIdsFor(Auth::user())))->rows() : collect(),
            'byClass' => $this->tab === 'classes' ? $register->byClass() : collect(),
            'classes' => SchoolClass::query()->orderBy('sort_order')->orderBy('name')->get(),
            'sections' => ClassSection::query()->with('schoolClass')->get()->sortBy(fn (ClassSection $s) => sprintf('%05d-%s', $s->schoolClass?->sort_order ?? 0, $s->name))->values(),
            'canSetup' => $this->canSetup(),
            'preview' => $preview,
            'shopName' => Auth::user()->shop->invoiceDisplayName(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Monthly fee vouchers, kept apart from Sales">
            Fee Vouchers
            <x-slot name="actions">
                @if (auth()->user()->hasAccessTo('fee-setup'))
                    <x-ui.button variant="secondary" href="{{ route('fee-setup.index') }}" wire:navigate>Fee Setup</x-ui.button>
                @endif
            </x-slot>
        </x-ui.page-header>
    </x-slot>

    @if ($canSetup)
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            <x-ui.button wire:click="openIssue" data-issue>Issue Vouchers</x-ui.button>
        </div>
    @endif

    <div class="mb-4 flex flex-wrap items-end gap-3">
        <x-ui.field label="Month" for="month" class="w-48"><x-ui.input wire:model.live="month" id="month" type="month" /></x-ui.field>
        <div class="inline-flex gap-1 rounded-full border border-line bg-surface-sunken/60 p-1" role="group" aria-label="View">
            @foreach (['vouchers' => 'Vouchers', 'defaulters' => 'Defaulters', 'classes' => 'Class-wise'] as $value => $label)
                <button type="button" wire:click="$set('tab', '{{ $value }}')" @class(['rounded-full px-4 py-1.5 text-sm font-semibold', 'bg-surface text-ink shadow-soft ring-1 ring-line' => $tab === $value, 'text-ink-faint hover:text-ink' => $tab !== $value]) data-tab="{{ $value }}">{{ $label }}</button>
            @endforeach
        </div>
    </div>

    <div class="mb-5 grid grid-cols-2 gap-3 lg:grid-cols-4" data-fee-summary>
        <x-ui.stat label="Vouchers" :value="number_format($summary['count'])" />
        <x-ui.stat label="Billed" :value="'Rs '.number_format($summary['billed'], 0)" />
        <x-ui.stat label="Collected" :value="'Rs '.number_format($summary['collected'], 0)" />
        <x-ui.stat label="Still owed" :value="'Rs '.number_format($summary['outstanding'], 0)" />
    </div>

    @if ($tab === 'vouchers')
        <div class="mb-3 flex flex-wrap items-end gap-3">
            <x-ui.field label="Class" for="classFilter" class="w-48">
                <x-ui.select wire:model.live="classId" id="classFilter"><option value="">All classes</option>@foreach ($classes as $class)<option value="{{ $class->id }}">{{ $class->name }}</option>@endforeach</x-ui.select>
            </x-ui.field>
            <x-ui.field label="Status" for="statusFilter" class="w-40">
                <x-ui.select wire:model.live="status" id="statusFilter">
                    @foreach (['' => 'All', 'unpaid' => 'Not paid in full', 'overdue' => 'Overdue', 'paid' => 'Paid', 'cancelled' => 'Cancelled'] as $value => $label)
                        <option value="{{ $value }}">{{ $label }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.input wire:model.live.debounce.300ms="search" type="search" placeholder="Family, child, phone or voucher no." class="w-72" aria-label="Search vouchers" />
            <x-ui.button variant="secondary" class="ml-auto" wire:click="print" data-print>Print</x-ui.button>
        </div>

        @if ($vouchers->isEmpty())
            <x-ui.empty-state title="No vouchers for {{ \Carbon\Carbon::parse($month.'-01')->format('F Y') }}" description="{{ $canSetup ? 'Issue Vouchers bills every family for the month, a class or the whole school at once.' : 'They appear here once the month\'s vouchers are issued.' }}" />
        @else
            <x-ui.table :headers="['Voucher', 'Family', 'Children', 'Total', 'Owed', 'Status']" data-vouchers>
                @foreach ($vouchers as $voucher)
                    <tr wire:key="voucher-{{ $voucher->id }}">
                        <td class="px-4 py-2.5 text-sm"><a href="{{ route('fee-vouchers.show', $voucher) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $voucher->number() }}</a><span class="block text-xs text-ink-faint">due {{ $voucher->due_on->format('d M') }}</span></td>
                        <td class="px-4 py-2.5 text-sm"><a href="{{ route('families.show', $voucher->customer_id) }}" class="text-ink hover:underline" wire:navigate>{{ $voucher->family?->name }}</a><span class="block text-xs text-ink-faint">{{ $voucher->family?->phone }}</span></td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $voucher->student_names }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums">Rs {{ number_format($voucher->total(), 0) }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums">{{ $voucher->amountDue() > 0 ? 'Rs '.number_format($voucher->amountDue(), 0) : '—' }}</td>
                        <td class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$voucher->statusVariant()">{{ $voucher->statusLabel() }}</x-ui.badge></td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    @elseif ($tab === 'defaulters')
        @if ($defaulters->isEmpty())
            <x-ui.empty-state title="No one is behind" description="Families with a voucher past its due date and still unpaid show here." />
        @else
            <x-ui.table :headers="['Family', 'Children', 'Overdue', 'Since', 'Owes in all', '']" data-defaulters>
                @foreach ($defaulters as $row)
                    <tr wire:key="defaulter-{{ $row['family']->id }}">
                        <td class="px-4 py-2.5 text-sm"><a href="{{ route('families.show', $row['family']) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $row['family']->name }}</a><span class="block text-xs text-ink-faint">{{ $row['family']->phone }}</span></td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['students']->map(fn ($s) => $s->name.' ('.$s->classLabel().')')->implode(', ') }}</td>
                        <td class="px-4 py-2.5 text-sm font-semibold tabular-nums text-danger">Rs {{ number_format($row['overdue'], 0) }}<span class="block text-xs font-normal text-ink-faint">{{ $row['vouchers'] }} {{ str('voucher')->plural($row['vouchers']) }}</span></td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['oldest']->period->format('M Y') }}<span class="block text-xs text-ink-faint">due {{ $row['oldest']->due_on->format('d M') }}</span></td>
                        <td class="px-4 py-2.5 text-sm tabular-nums">Rs {{ number_format($row['owes'], 0) }}</td>
                        <td class="px-4 py-2.5 text-right">
                            @if ($row['family']->phone && ($wa = \App\Actions\JobCards::whatsappLink($row['family']->phone, 'Assalam o Alaikum '.$row['family']->name.', a reminder from '.$shopName.': fees of Rs '.number_format($row['owes'], 0).' are due. See and pay here: '.$row['family']->ledgerUrl())))
                                <x-ui.button size="sm" variant="secondary" href="{{ $wa }}" target="_blank" data-remind="{{ $row['family']->id }}">Remind</x-ui.button>
                            @endif
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    @else
        @if ($byClass->isEmpty())
            <x-ui.empty-state title="Nothing billed this month" description="Once the month's vouchers are issued, each class's figures show here." />
        @else
            <x-ui.table :headers="['Class', 'Students', 'Billed', 'Collected', 'Still owed']" data-by-class>
                @foreach ($byClass as $row)
                    <tr>
                        <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $row['class'] }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums">{{ $row['students'] }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums">Rs {{ number_format($row['billed'], 0) }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums">Rs {{ number_format($row['collected'], 0) }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums">Rs {{ number_format($row['outstanding'], 0) }}</td>
                    </tr>
                @endforeach
            </x-ui.table>
            <p class="mt-2 text-xs text-ink-faint">A family voucher with children in several classes is paid as one bill; what was paid is shared between its children in proportion to their fees.</p>
        @endif
    @endif

    <x-ui.modal name="issue-form" max-width="lg">
        <form wire:submit="issue" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Issue fee vouchers</h2>
            <p class="text-sm text-ink-muted">One voucher per family for the month, brothers and sisters together. A child already billed for the month isn't billed again. Unpaid earlier vouchers show on the new one as previous dues.</p>
            <div class="grid grid-cols-3 gap-3">
                <x-ui.field label="Month" name="issueMonth" for="issueMonth"><x-ui.input wire:model.live="issueMonth" id="issueMonth" type="month" /></x-ui.field>
                <x-ui.field label="Issue date" name="issuedOn" for="issuedOn"><x-ui.input wire:model.live="issuedOn" id="issuedOn" type="date" /></x-ui.field>
                <x-ui.field label="Due date" name="dueOn" for="dueOn"><x-ui.input wire:model="dueOn" id="dueOn" type="date" /></x-ui.field>
            </div>
            <div>
                <p class="text-sm font-medium text-ink-muted">Classes <span class="text-ink-faint">(none ticked = the whole school)</span></p>
                <div class="mt-1 grid max-h-48 grid-cols-2 gap-2 overflow-y-auto sm:grid-cols-3">
                    @foreach ($sections as $section)
                        <x-ui.checkbox wire:model.live="issueSections" value="{{ $section->id }}" :label="$section->label()" />
                    @endforeach
                </div>
            </div>
            @if ($preview)
                <p class="rounded-lg bg-surface-sunken p-3 text-sm text-ink" data-issue-preview><strong>{{ $preview['families'] }}</strong> {{ str('family')->plural($preview['families']) }} will get a voucher, <strong>Rs {{ number_format($preview['total'], 0) }}</strong> in all.</p>
            @endif
            <x-ui.error :messages="$errors->get('period')" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'issue-form' })">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="issue">Issue</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
