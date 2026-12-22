<?php

use App\Actions\QualityIssues;
use App\Enums\QualityIssueStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Inspection;
use App\Models\Product;
use App\Models\QualityIssue;
use App\Models\User;
use App\Models\Vendor;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** The quality problem log: open problems first, each with its cause, the action taken and who sees it through. */
new #[Layout('layouts.app')] #[Title('Quality Problems')] class extends Component
{
    use Toasts, WithPagination;

    #[Url]
    public string $show = 'open';

    public ?int $editingId = null;
    public ?int $inspectionId = null;
    public string $title = '';
    public string $foundOn = '';
    public string $productId = '';
    public string $vendorId = '';
    public string $responsibleId = '';
    public string $cause = '';
    public string $action = '';

    public function mount(): void
    {
        $inspection = is_numeric(request()->query('inspection')) ? Inspection::query()->with('product')->find((int) request()->query('inspection')) : null;

        if ($inspection !== null) {
            $this->openForm();
            $this->inspectionId = $inspection->id;
            $this->productId = (string) $inspection->product_id;
            $this->vendorId = (string) $inspection->vendor_id;
            $this->title = mb_substr(($inspection->reject_reason?->label() ?? 'Problem').': '.$inspection->product?->name.' ('.$inspection->reference().')', 0, 150);
        }
    }

    public function updatedShow(): void
    {
        $this->resetPage();
    }

    public function openForm(?int $id = null): void
    {
        $issue = $id !== null ? QualityIssue::findOrFail($id) : null;
        $this->editingId = $issue?->id;
        $this->inspectionId = $issue?->inspection_id;
        $this->title = (string) $issue?->title;
        $this->foundOn = $issue?->found_on?->toDateString() ?? BatchExpiry::today();
        $this->productId = (string) $issue?->product_id;
        $this->vendorId = (string) $issue?->vendor_id;
        $this->responsibleId = (string) $issue?->responsible_id;
        $this->cause = (string) $issue?->cause;
        $this->action = (string) $issue?->action;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'issue-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $issue = $this->editingId !== null ? QualityIssue::findOrFail($this->editingId) : null;
        QualityIssues::save(Auth::user()->shop_id, $issue, [
            'title' => $this->title, 'foundOn' => $this->foundOn, 'productId' => $this->productId, 'vendorId' => $this->vendorId,
            'responsibleId' => $this->responsibleId, 'cause' => $this->cause, 'action' => $this->action, 'inspectionId' => $this->inspectionId,
        ], Auth::id());
        $this->dispatch('close-modal', name: 'issue-form');
        $this->toastSuccess($issue ? 'Saved.' : 'Logged.');
    }

    public function closeIssue(int $id): void
    {
        $this->resetErrorBag();
        QualityIssues::close(QualityIssue::findOrFail($id));
        $this->toastSuccess('Closed.');
    }

    public function reopen(int $id): void
    {
        QualityIssues::reopen(QualityIssue::findOrFail($id));
    }

    public function with(): array
    {
        return [
            'issues' => QualityIssue::query()->with(['product', 'vendor', 'responsible', 'inspection'])
                ->when($this->show !== 'all', fn ($q) => $q->where('status', $this->show === 'closed' ? QualityIssueStatus::Closed->value : QualityIssueStatus::Open->value))
                ->orderByDesc('found_on')->orderByDesc('id')->paginate(50),
            'products' => Product::query()->whereNull('archived_at')->orderBy('name')->limit(1000)->get(['id', 'name']),
            'vendors' => Vendor::query()->orderBy('name')->limit(1000)->get(['id', 'name']),
            'people' => User::query()->where('shop_id', Auth::user()->shop_id)->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="What went wrong, why, and what was done about it">Quality Problems</x-ui.page-header>
    </x-slot>

    <x-ui.module-tabs module="quality" label="Quality sections" />

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <x-ui.segmented name="show" wire:model.live="show" :options="['open' => 'Open', 'closed' => 'Closed', 'all' => 'All']" label="Show" />
        <x-ui.button wire:click="openForm" data-new-issue>Log a Problem</x-ui.button>
    </div>
    <x-ui.error class="mb-3" :messages="$errors->get('action')" />

    @if ($issues->isEmpty())
        <x-ui.empty-state title="No problems here" description="Log a problem when goods fail, a customer complains or something goes wrong on the line." />
    @else
        <x-ui.table stack :headers="['Problem', 'Product / supplier', 'Who', 'Status', '']" data-issues>
            @foreach ($issues as $issue)
                <tr wire:key="issue-{{ $issue->id }}">
                    <td class="ui-cell-primary px-4 py-2.5 text-sm">
                        <span class="font-semibold text-ink">{{ $issue->reference() }} · {{ $issue->title }}</span>
                        <span class="block text-xs text-ink-faint">Found {{ $issue->found_on->format('d M Y') }}@if ($issue->inspection) · <a href="{{ route('quality.inspection', $issue->inspection) }}" wire:navigate class="text-link hover:underline">{{ $issue->inspection->reference() }}</a>@endif</span>
                        @if ($issue->cause)<span class="block text-xs text-ink-muted">Cause: {{ $issue->cause }}</span>@endif
                        @if ($issue->action)<span class="block text-xs text-ink-muted">Action: {{ $issue->action }}</span>@endif
                    </td>
                    <td data-label="Product / supplier" class="px-4 py-2.5 text-sm text-ink-muted">{{ collect([$issue->product?->name, $issue->vendor?->name])->filter()->implode(' · ') ?: '—' }}</td>
                    <td data-label="Who" class="px-4 py-2.5 text-sm text-ink-muted">{{ $issue->responsible?->name ?? '—' }}</td>
                    <td data-label="Status" class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$issue->status->variant()">{{ $issue->status->label() }}</x-ui.badge></td>
                    <td class="ui-cell-actions px-4 py-2.5 text-right text-sm">
                        <x-ui.button size="sm" variant="ghost" wire:click="openForm({{ $issue->id }})">Edit</x-ui.button>
                        @if ($issue->closed_at === null)
                            <x-ui.button size="sm" variant="ghost" wire:click="closeIssue({{ $issue->id }})" data-close-issue>Close</x-ui.button>
                        @else
                            <x-ui.button size="sm" variant="ghost" wire:click="reopen({{ $issue->id }})">Reopen</x-ui.button>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
        <div class="mt-4">{{ $issues->links() }}</div>
    @endif

    <x-ui.modal name="issue-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-issue-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit problem' : 'Log a problem' }}</h2>
            <x-ui.field label="What went wrong" name="title" for="issueTitle"><x-ui.input wire:model="title" id="issueTitle" maxlength="150" /></x-ui.field>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Found on" name="foundOn" for="issueFoundOn"><x-ui.input wire:model="foundOn" id="issueFoundOn" type="date" /></x-ui.field>
                <x-ui.field label="Who sees it through" name="responsibleId" for="issueResponsible">
                    <select wire:model="responsibleId" id="issueResponsible" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">No one yet</option>
                        @foreach ($people as $person)
                            <option value="{{ $person->id }}">{{ $person->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Product" name="productId" for="issueProduct" help="Optional">
                    <div wire:key="issue-product-{{ $editingId }}-{{ $inspectionId }}">
                        <x-ui.select wire:model="productId" id="issueProduct">
                            <option value="">None</option>
                            @foreach ($products as $product)
                                <option value="{{ $product->id }}">{{ $product->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="Supplier" name="vendorId" for="issueVendor" help="Optional">
                    <div wire:key="issue-vendor-{{ $editingId }}-{{ $inspectionId }}">
                        <x-ui.select wire:model="vendorId" id="issueVendor">
                            <option value="">None</option>
                            @foreach ($vendors as $vendor)
                                <option value="{{ $vendor->id }}">{{ $vendor->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
            </div>
            <x-ui.field label="Cause" name="cause" for="issueCause" help="Optional: why it happened"><textarea wire:model="cause" id="issueCause" rows="2" maxlength="2000" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            <x-ui.field label="Action taken" name="action" for="issueAction" help="Needed to close it"><textarea wire:model="action" id="issueAction" rows="2" maxlength="2000" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            <div class="flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'issue-form' })">Cancel</x-ui.button>
                <x-ui.button type="submit">Save</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
