<?php

use App\Actions\Bins;
use App\Actions\ProductionRuns;
use App\Actions\Recipes;
use App\Actions\WorkOrders;
use App\Actions\WorkOrderSchedule;
use App\Enums\CompanyTool;
use App\Enums\RecipeOwner;
use App\Enums\RejectReason;
use App\Enums\WorkOrderStatus;
use App\Livewire\Concerns\RecordsByproducts;
use App\Livewire\Concerns\RecordsFinalInspection;
use App\Livewire\Concerns\SchedulesWorkOrders;
use App\Livewire\Concerns\ShowsOrderCapacity;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\ProductionRun;
use App\Models\RecipeLine;
use App\Models\WorkOrder;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * One work order: issue its materials (all at once or in
 * parts, plus extra), return what wasn't used, complete it as the goods are
 * made (with rejects and why), or cancel it.
 */
new #[Layout('layouts.app')] #[Title('Work Order')] class extends Component
{
    use RecordsByproducts, RecordsFinalInspection, SchedulesWorkOrders, ShowsOrderCapacity, Toasts;

    public string $dueOn = '';

    public function editSchedule(): void
    {
        $this->fillSchedule($this->workOrder);
        $this->dueOn = (string) $this->workOrder->due_on?->toDateString();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'work-order-schedule');
    }

    public function saveSchedule(): void
    {
        abort_unless($this->plansProduction(), 404);
        $this->resetErrorBag();
        WorkOrderSchedule::save($this->workOrder, $this->scheduleInput() + ['due_on' => $this->dueOn]);
        $this->dispatch('close-modal', name: 'work-order-schedule');
        $this->toastSuccess('Schedule saved.');
    }

    public function useCurrentRecipe(): void
    {
        $this->act(fn () => WorkOrders::useCurrentRecipe($this->workOrder), 'This order now uses the bill of materials as it is today.');
    }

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
            fn () => $this->withFinalInspection(fn () => WorkOrders::complete(
                $this->workOrder, $this->made, $this->rejected, $this->rejects, $this->madeOn, $this->expiryDate ?: null, $this->final,
                $this->outsideCharge === '' ? 0 : $this->outsideCharge, $this->completeNote, Auth::id(), $this->byproducts,
            )),
            'Into stock.',
            ['made', 'rejected', 'outsideCharge', 'completeNote', 'expiryDate', 'byproducts'],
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
        $planning = $this->plansProduction();
        $toIssue = $this->workOrder->isOpen() && Quantity::compare($this->workOrder->quantity, $this->workOrder->issued_quantity) > 0;

        return [
            'planning' => $planning,
            'capacity' => $this->orderCapacity($this->workOrder),
            'today' => BatchExpiry::today(),
            'parts' => $this->workOrder->parts()->with('product')->get(),
            'pickList' => $toIssue && Auth::user()->shop->usesTool(CompanyTool::Warehouse) ? Bins::pickList(
                (int) $this->workOrder->shop_id,
                (int) ($this->workOrder->branch_id ?? BranchContext::current()->mainBranchIdFor((int) $this->workOrder->shop_id)),
                Recipes::times(WorkOrders::perUnit($this->workOrder), Quantity::subtract($this->workOrder->quantity, $this->workOrder->issued_quantity)),
            ) : [],
            'shortages' => $planning && $toIssue ? (WorkOrderSchedule::shortages($this->workOrder->shop_id)[$this->workOrder->id] ?? []) : null,
            'hasParts' => $planning && $toIssue && RecipeLine::query()->where('recipeable_type', RecipeOwner::Product->value)->whereIn('recipeable_id', array_keys(WorkOrders::perUnit($this->workOrder)))->exists(),
            'recipeChanged' => $this->workOrder->isOpen() && WorkOrders::recipeChanged($this->workOrder),
            'salesOrders' => $this->salesOrderOptions(),
            'seesSalesOrders' => $this->seesSalesOrders(),
            'figures' => WorkOrders::figures($this->workOrder),
            'runs' => $this->workOrder->runs()->with(['rejects', 'batch', 'byproducts'])->get(),
            'byproductChoices' => $this->byproducts !== [] ? $this->byproductChoices($this->workOrder->product_id) : collect(),
            'materials' => Product::query()->where('id', '!=', $this->workOrder->product_id)->orderBy('name')->limit(500)->get(['id', 'name', 'unit', 'stock_quantity']),
            'reasons' => RejectReason::cases(),
            'finalChecks' => $this->workOrder->isOpen() ? $this->finalChecks((int) $this->workOrder->product_id) : collect(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('work-orders.index') }}" back-label="Work Orders" subtitle="{{ $workOrder->reference() }} · {{ $workOrder->status->label() }} · {{ $workOrder->jobWorker ? 'Job work by '.$workOrder->jobWorker->name : 'In-house' }}{{ $workOrder->due_on ? ' · due '.$workOrder->due_on->format('d M Y') : '' }}">{{ $workOrder->product?->unit->amount($workOrder->quantity) }} {{ $workOrder->product?->name }}</x-ui.page-header>
    </x-slot>

    @if ($workOrder->isOpen())
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            @if ($hasParts)
                <x-ui.button variant="secondary" href="{{ route('work-orders.plan', ['order' => $workOrder->id]) }}" wire:navigate data-plan-parts>Plan its parts</x-ui.button>
            @endif
            @if ($planning)
                <x-ui.button variant="secondary" wire:click="editSchedule" data-edit-schedule>Schedule</x-ui.button>
            @endif
            <x-ui.button variant="ghost" wire:click="cancelOrder" confirm="Cancel {{ $workOrder->reference() }}? Every material it holds goes back to stock.{{ $parts->contains(fn ($part) => $part->isOpen()) ? ' The orders for its parts stay open.' : '' }}">Cancel order</x-ui.button>
        </div>
    @endif

    @if ($planning || $workOrder->parent || $parts->isNotEmpty())
        <div class="mb-4 space-y-1 text-sm text-ink-muted" data-schedule>
            @if ($planning)
                @php($late = $workOrder->lateNote($today))
                <p><span class="font-semibold text-ink">Planned:</span> {{ $workOrder->plannedDates('d M Y') ?? 'No dates yet' }} · {{ $workOrder->priority->label() }} priority @if ($late)<x-ui.badge variant="danger">{{ $late }}</x-ui.badge>@endif</p>
                @if ($shortages !== null)
                    <p data-materials><span class="font-semibold text-ink">Materials:</span> @if ($shortages === [])<x-ui.badge variant="success">Ready</x-ui.badge>@else<x-ui.badge variant="warning">Short</x-ui.badge> {{ collect($shortages)->map(fn ($row) => $row['product']->unit->amount($row['short']).' '.$row['product']->name)->implode(', ') }}@endif</p>
                @endif
                @if ($workOrder->salesOrder)
                    <p><span class="font-semibold text-ink">For order:</span> @if ($seesSalesOrders)<a href="{{ route('sales-orders.show', $workOrder->salesOrder) }}" wire:navigate class="font-semibold text-link">{{ $workOrder->salesOrder->number() }}</a> {{ $workOrder->salesOrder->customer?->displayName() }}@else{{ $workOrder->salesOrder->number() }}@endif{{ $workOrder->salesOrder->delivery_date ? ', to deliver '.$workOrder->salesOrder->delivery_date->format('d M Y') : '' }}</p>
                @endif
            @endif
            @if ($workOrder->parent)
                <p><span class="font-semibold text-ink">A part for:</span> <a href="{{ route('work-orders.show', $workOrder->parent) }}" wire:navigate class="font-semibold text-link">{{ $workOrder->parent->reference() }}</a></p>
            @endif
            @if ($parts->isNotEmpty())
                <p data-parts><span class="font-semibold text-ink">Its parts:</span> @foreach ($parts as $part)<a href="{{ route('work-orders.show', $part) }}" wire:navigate class="font-semibold text-link">{{ $part->reference() }}</a> {{ $part->product?->unit->amount($part->quantity) }} {{ $part->product?->name }} ({{ strtolower($part->status->label()) }}){{ $loop->last ? '' : ', ' }}@endforeach</p>
            @endif
        </div>
    @endif

    @if ($capacity !== null)
        @include('livewire.capacity.partials.order-card')
    @endif

    @if ($pickList !== [])
        @include('livewire.warehouse.partials.pick-list')
    @endif

    @if ($recipeChanged)
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-surface px-4 py-3 text-sm text-ink-muted" data-recipe-changed>
            <span>The bill of materials has changed since this was planned. This order keeps the one it was planned with.</span>
            @if ($workOrder->status === WorkOrderStatus::Planned)
                <x-ui.button size="sm" variant="secondary" wire:click="useCurrentRecipe">Use the new one</x-ui.button>
            @endif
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
                    @include('livewire.production.partials.byproducts')
                    @include('livewire.quality.partials.final-checks')
                    <label class="flex items-center gap-2 text-sm text-ink"><input type="checkbox" wire:model="final" class="rounded border-line-strong text-link focus:ring-link" /> This finishes the order (it takes every material it still holds)</label>
                    <x-ui.field label="Note" name="completeNote" for="completeNote" help="Optional"><x-ui.input wire:model="completeNote" id="completeNote" maxlength="255" /></x-ui.field>
                    <x-ui.button type="submit" size="sm">Into stock</x-ui.button>
                </form>
            </x-ui.card>
        </div>
    @endif

    @if ($planning && $workOrder->isOpen())
        <x-ui.modal name="work-order-schedule" max-width="lg">
            <form wire:submit="saveSchedule" class="space-y-4 p-6" data-schedule-form>
                <h2 class="text-lg font-bold text-ink">Schedule</h2>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Due" name="dueOn" for="woDueOn" help="Optional"><x-ui.input wire:model="dueOn" id="woDueOn" type="date" /></x-ui.field>
                    @include('livewire.work-orders.partials.schedule-fields')
                </div>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'work-order-schedule' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif

    @if ($runs->isNotEmpty())
        <h2 class="mt-8 mb-2 text-sm font-semibold text-ink">Completions</h2>
        <x-ui.table :headers="['Made on', 'Good', 'Rejected', 'Unit cost', '']" data-completions>
            @foreach ($runs as $run)
                <tr wire:key="run-{{ $run->id }}" @class(['opacity-60' => $run->isCancelled()])>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $run->made_on->format('d M Y') }}<span class="block text-xs text-ink-faint">Production #{{ $run->id }}{{ $run->isCancelled() ? ' · cancelled' : '' }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ \App\Support\Quantity::plain(\App\Support\Quantity::subtract($run->quantity, $run->rejected_quantity)) }}
                        @include('livewire.production.partials.byproduct-list')</td>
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
