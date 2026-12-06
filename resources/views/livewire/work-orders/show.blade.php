<?php

use App\Actions\ProductionRuns;
use App\Actions\WorkOrders;
use App\Enums\RejectReason;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\ProductionRun;
use App\Models\WorkOrder;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * One work order (Company group P2): issue its materials (all at once or in
 * parts, plus extra), return what wasn't used, complete it as the goods are
 * made (with rejects and why), or cancel it.
 */
new #[Layout('layouts.app')] #[Title('Work Order')] class extends Component
{
    use Toasts;

    public WorkOrder $workOrder;

    public string $issueUnits = '';
    public string $issuedOn = '';
    public string $extraMaterialId = '';
    public string $extraQuantity = '';
    public string $returnMaterialId = '';
    public string $returnQuantity = '';

    public string $made = '';
    public string $rejected = '';
    /** @var list<array{reason: string, quantity: string, note: string}> */
    public array $rejects = [];
    public string $madeOn = '';
    public string $expiryDate = '';
    public bool $final = true;
    public string $outsideCharge = '';
    public string $completeNote = '';

    public function mount(WorkOrder $workOrder): void
    {
        $this->workOrder = $workOrder;
        $this->issuedOn = $this->madeOn = BatchExpiry::today();
        $this->issueUnits = \App\Support\Quantity::plain(max(0, (float) $workOrder->quantity - (float) $workOrder->issued_quantity));
        $this->rejects = [['reason' => '', 'quantity' => '', 'note' => '']];
    }

    public function issue(): void
    {
        $this->act(fn () => WorkOrders::issue($this->workOrder, $this->issueUnits, $this->issuedOn, Auth::id()), 'Materials issued.');
    }

    public function issueExtra(): void
    {
        $this->act(fn () => WorkOrders::issueExtra($this->workOrder, (int) $this->extraMaterialId, $this->extraQuantity, $this->issuedOn, Auth::id()), 'Issued.', ['extraMaterialId', 'extraQuantity']);
    }

    public function returnMaterial(): void
    {
        $this->act(fn () => WorkOrders::returnMaterial($this->workOrder, (int) $this->returnMaterialId, $this->returnQuantity, Auth::id()), 'Back in stock.', ['returnMaterialId', 'returnQuantity']);
    }

    public function addRejectRow(): void
    {
        $this->rejects[] = ['reason' => '', 'quantity' => '', 'note' => ''];
    }

    public function complete(): void
    {
        $this->act(
            fn () => WorkOrders::complete($this->workOrder, $this->made, $this->rejected, $this->rejects, $this->madeOn, $this->expiryDate ?: null, $this->final, $this->outsideCharge === '' ? 0 : $this->outsideCharge, $this->completeNote, Auth::id()),
            'Into stock.',
            ['made', 'rejected', 'outsideCharge', 'completeNote', 'expiryDate'],
        );
        $this->rejects = [['reason' => '', 'quantity' => '', 'note' => '']];
    }

    public function cancelRun(int $runId): void
    {
        $this->act(fn () => ProductionRuns::cancel(ProductionRun::where('work_order_id', $this->workOrder->id)->findOrFail($runId), 'Cancelled on the work order', Auth::id()), 'Completion undone: its materials are held by the order again.');
    }

    public function cancelOrder(): void
    {
        $this->act(fn () => WorkOrders::cancel($this->workOrder, 'Cancelled on the work order', Auth::id()), 'Cancelled: its materials are back in stock.');
    }

    protected function act(\Closure $action, string $done, array $clear = []): void
    {
        $this->resetErrorBag();

        try {
            $action();
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->workOrder->refresh();

        // reset() with no names would reset every property, the order included.
        if ($clear !== []) {
            $this->reset($clear);
        }
        $this->toastSuccess($done);
    }

    public function with(): array
    {
        return [
            'figures' => WorkOrders::figures($this->workOrder),
            'runs' => $this->workOrder->runs()->with(['rejects', 'batch'])->get(),
            'materials' => Product::query()->where('id', '!=', $this->workOrder->product_id)->orderBy('name')->limit(500)->get(['id', 'name', 'unit', 'stock_quantity']),
            'reasons' => RejectReason::cases(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('work-orders.index') }}" back-label="Work Orders" subtitle="{{ $workOrder->reference() }} · {{ $workOrder->status->label() }} · {{ $workOrder->jobWorker ? 'Job work by '.$workOrder->jobWorker->name : 'In-house' }}{{ $workOrder->due_on ? ' · due '.$workOrder->due_on->format('d M Y') : '' }}">{{ $workOrder->product?->unit->amount($workOrder->quantity) }} {{ $workOrder->product?->name }}</x-ui.page-header>
    </x-slot>

    @if ($workOrder->isOpen())
        <div class="mb-4 flex justify-end" data-page-actions>
            <x-ui.button variant="ghost" wire:click="cancelOrder" confirm="Cancel {{ $workOrder->reference() }}? Every material it holds goes back to stock.">Cancel order</x-ui.button>
        </div>
    @endif

    <x-ui.stat-row>
        <x-ui.stat label="Issued for" :value="\App\Support\Quantity::plain($workOrder->issued_quantity).' of '.\App\Support\Quantity::plain($workOrder->quantity)" tone="brand" />
        <x-ui.stat label="Work in progress" :value="'Rs '.number_format($figures['held'], 2)" :sub="$workOrder->jobWorker ? 'With '.$workOrder->jobWorker->name : 'Materials held'" data-wip />
        <x-ui.stat label="Made into stock" :value="'Rs '.number_format($figures['completed'], 2)" sub="Materials in completed goods" />
    </x-ui.stat-row>

    @if ($figures['materials'] !== [])
        <x-ui.table :headers="['Held material', 'Quantity', 'Value']" data-held-materials>
            @foreach ($figures['materials'] as $row)
                <tr wire:key="held-{{ $row['product']->id }}">
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $row['product']->name }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $row['product']->unit->amount($row['quantity']) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">Rs {{ number_format($row['value'], 2) }}</td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    @if ($workOrder->isOpen())
        <div class="mt-6 grid gap-6 lg:grid-cols-2">
            <x-ui.card title="Issue materials" :description="$workOrder->jobWorker ? 'Sent out to '.$workOrder->jobWorker->name.': they leave your stock.' : 'They leave stock and are held by this order.'">
                <form wire:submit="issue" class="space-y-3" data-issue-form>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <x-ui.field label="For how many units" name="issueUnits" for="issueUnits" help="The bill of materials times this"><x-ui.input wire:model="issueUnits" id="issueUnits" type="number" min="0" step="any" /></x-ui.field>
                        <x-ui.field label="Date" name="issuedOn" for="issuedOn"><x-ui.input wire:model="issuedOn" id="issuedOn" type="date" /></x-ui.field>
                    </div>
                    <x-ui.button type="submit" size="sm">Issue</x-ui.button>
                </form>
                <form wire:submit="issueExtra" class="mt-5 space-y-3 border-t border-line pt-4" data-extra-form>
                    <p class="text-sm font-semibold text-ink">One material on top</p>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <x-ui.field label="Material" name="extraMaterialId" for="extraMaterialId">
                            <select wire:model="extraMaterialId" id="extraMaterialId" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                <option value="">Choose…</option>
                                @foreach ($materials as $material)
                                    <option value="{{ $material->id }}">{{ $material->name }} ({{ $material->unit->amount($material->stock_quantity) }} in stock)</option>
                                @endforeach
                            </select>
                        </x-ui.field>
                        <x-ui.field label="Quantity" name="extraQuantity" for="extraQuantity"><x-ui.input wire:model="extraQuantity" id="extraQuantity" type="number" min="0" step="any" /></x-ui.field>
                    </div>
                    <x-ui.button type="submit" size="sm" variant="secondary">Issue extra</x-ui.button>
                </form>
                @if ($figures['materials'] !== [])
                    <form wire:submit="returnMaterial" class="mt-5 space-y-3 border-t border-line pt-4" data-return-form>
                        <p class="text-sm font-semibold text-ink">Return unused material</p>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <x-ui.field label="Material" name="returnMaterialId" for="returnMaterialId">
                                <select wire:model="returnMaterialId" id="returnMaterialId" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                    <option value="">Choose…</option>
                                    @foreach ($figures['materials'] as $row)
                                        <option value="{{ $row['product']->id }}">{{ $row['product']->name }}</option>
                                    @endforeach
                                </select>
                            </x-ui.field>
                            <x-ui.field label="Quantity" name="returnQuantity" for="returnQuantity"><x-ui.input wire:model="returnQuantity" id="returnQuantity" type="number" min="0" step="any" /></x-ui.field>
                        </div>
                        <x-ui.button type="submit" size="sm" variant="secondary">Back to stock</x-ui.button>
                    </form>
                @endif
            </x-ui.card>

            <x-ui.card title="Complete" :description="$workOrder->jobWorker ? 'The good units go into stock carrying the materials they used and the job worker charge.' : 'The good units go into stock carrying the materials they used and the conversion cost.'">
                <form wire:submit="complete" class="space-y-3" data-complete-form>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <x-ui.field label="Made" name="made" for="made" help="Good and rejected together"><x-ui.input wire:model="made" id="made" type="number" min="0" step="any" /></x-ui.field>
                        <x-ui.field label="Rejected" name="rejectedQuantity" for="rejected" help="Optional"><x-ui.input wire:model="rejected" id="rejected" type="number" min="0" step="any" /></x-ui.field>
                        <x-ui.field label="Made on" name="madeOn" for="madeOn"><x-ui.input wire:model="madeOn" id="madeOn" type="date" /></x-ui.field>
                        <x-ui.field label="Expiry" name="expiryDate" for="expiryDate" help="Optional"><x-ui.input wire:model="expiryDate" id="expiryDate" type="date" /></x-ui.field>
                        @if ($workOrder->jobWorker)
                            <x-ui.field label="Job worker's charge (Rs)" name="outsideCharge" for="outsideCharge" help="Owed to them, paid like a purchase"><x-ui.input wire:model="outsideCharge" id="outsideCharge" type="number" min="0" step="0.01" /></x-ui.field>
                        @endif
                    </div>
                    <div class="space-y-2" data-reject-reasons>
                        <p class="text-xs font-semibold text-ink-muted">Why rejected <span class="font-normal text-ink-faint">· optional, adding up to the rejects</span></p>
                        <x-ui.error :messages="$errors->get('rejects')" />
                        @foreach ($rejects as $i => $row)
                            <div class="grid grid-cols-12 gap-2" wire:key="reject-{{ $i }}">
                                <select wire:model="rejects.{{ $i }}.reason" aria-label="Reason" class="col-span-5 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                    <option value="">Reason…</option>
                                    @foreach ($reasons as $reason)
                                        <option value="{{ $reason->value }}">{{ $reason->label() }}</option>
                                    @endforeach
                                </select>
                                <x-ui.input wire:model="rejects.{{ $i }}.quantity" class="col-span-3" type="number" min="0" step="any" aria-label="How many" />
                                <x-ui.input wire:model="rejects.{{ $i }}.note" class="col-span-4" aria-label="Note" placeholder="Note" />
                                <x-ui.error class="col-span-12" :messages="array_merge($errors->get('rejects.'.$i.'.reason'), $errors->get('rejects.'.$i.'.quantity'))" />
                            </div>
                        @endforeach
                        <x-ui.button size="sm" variant="ghost" wire:click="addRejectRow">Another reason</x-ui.button>
                    </div>
                    <label class="flex items-center gap-2 text-sm text-ink"><input type="checkbox" wire:model="final" class="rounded border-line-strong text-link focus:ring-link" /> This finishes the order (it takes every material it still holds)</label>
                    <x-ui.field label="Note" name="completeNote" for="completeNote" help="Optional"><x-ui.input wire:model="completeNote" id="completeNote" maxlength="255" /></x-ui.field>
                    <x-ui.button type="submit" size="sm">Into stock</x-ui.button>
                </form>
            </x-ui.card>
        </div>
    @endif

    @if ($runs->isNotEmpty())
        <h2 class="mt-8 mb-2 text-sm font-semibold text-ink">Completions</h2>
        <x-ui.table :headers="['Made on', 'Good', 'Rejected', 'Unit cost', '']" data-completions>
            @foreach ($runs as $run)
                <tr wire:key="run-{{ $run->id }}" @class(['opacity-60' => $run->isCancelled()])>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $run->made_on->format('d M Y') }}<span class="block text-xs text-ink-faint">Production #{{ $run->id }}{{ $run->isCancelled() ? ' · cancelled' : '' }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ \App\Support\Quantity::plain(\App\Support\Quantity::subtract($run->quantity, $run->rejected_quantity)) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ \App\Support\Quantity::plain($run->rejected_quantity) }}@if ($run->rejects->isNotEmpty())<span class="block text-xs text-ink-faint">{{ $run->rejects->map(fn ($r) => \App\Support\Quantity::plain($r->quantity).' '.strtolower($r->reason->label()))->implode(', ') }}</span>@endif</td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $run->batch ? 'Rs '.number_format((float) $run->batch->cost_price, 2) : '—' }}</td>
                    <td class="px-4 py-2.5 text-right text-sm">
                        @unless ($run->isCancelled())
                            <x-ui.button size="sm" variant="ghost" wire:click="cancelRun({{ $run->id }})" confirm="Undo this completion? Its goods leave stock and its materials are held by the order again.">Undo</x-ui.button>
                        @endunless
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif
</div>
