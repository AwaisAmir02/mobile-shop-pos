{{-- A work order's schedule (App\Livewire\Concerns\SchedulesWorkOrders). $salesOrders are the customers' orders it can be for. --}}
<x-ui.field label="Start" name="plannedStart" for="woStart" help="Optional"><x-ui.input wire:model="plannedStart" id="woStart" type="date" /></x-ui.field>
<x-ui.field label="Finish" name="plannedFinish" for="woFinish" help="Optional"><x-ui.input wire:model="plannedFinish" id="woFinish" type="date" /></x-ui.field>
<x-ui.field label="Priority" name="priority" for="woPriority">
    <select wire:model="priority" id="woPriority" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
        @foreach (\App\Enums\WorkOrderPriority::cases() as $case)
            <option value="{{ $case->value }}">{{ $case->label() }}</option>
        @endforeach
    </select>
</x-ui.field>
@if ($salesOrders->isNotEmpty())
    <x-ui.field label="For order" name="salesOrderId" for="woSalesOrder" help="Optional: a customer's booked order">
        <select wire:model="salesOrderId" id="woSalesOrder" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
            <option value="">None</option>
            @foreach ($salesOrders as $salesOrder)
                <option value="{{ $salesOrder->id }}">{{ $salesOrder->number() }} · {{ $salesOrder->customer?->displayName() }}{{ $salesOrder->delivery_date ? ' · '.$salesOrder->delivery_date->format('d M') : '' }}</option>
            @endforeach
        </select>
    </x-ui.field>
@endif
