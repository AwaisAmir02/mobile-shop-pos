<?php

namespace App\Livewire\Concerns;

use App\Actions\CapacityLoad;
use App\Models\WorkOrder;
use Illuminate\Support\Facades\Auth;

/**
 * A work order's routing card (Capacity): the hours each step still needs,
 * and on request the earliest dates it fits, put into the schedule form for
 * someone to save. Nothing is scheduled by itself. For work-orders/show,
 * which has $workOrder and $dueOn.
 */
trait ShowsOrderCapacity
{
    public ?string $capacityNote = null;

    /** @return array{steps: list<array{name: string, centre: string, hours: float}>, hours: float}|null */
    protected function orderCapacity(WorkOrder $order): ?array
    {
        if (! $order->isOpen() || $order->job_worker_id !== null || ! CapacityLoad::enabled(Auth::user()->shop)) {
            return null;
        }

        $order->loadMissing(['runs', 'product.routingSteps.workCentre']);
        $needs = CapacityLoad::needs($order, $order->product->routingSteps);

        if ($needs === []) {
            return null;
        }

        $steps = array_map(fn (array $need) => [
            'name' => $need['step']->name, 'centre' => (string) $need['step']->workCentre?->code, 'hours' => round($need['minutes'] / 60, 1),
        ], $needs);

        return ['steps' => $steps, 'hours' => round(array_sum(array_column($needs, 'minutes')) / 60, 1)];
    }

    public function suggestDates(): void
    {
        abort_unless($this->orderCapacity($this->workOrder) !== null, 404);
        $dates = CapacityLoad::earliest(Auth::user()->shop, $this->workOrder);

        if ($dates === null) {
            $this->capacityNote = 'It does not fit in the next year with the hours your work centres have.';

            return;
        }

        $this->capacityNote = null;
        $this->fillSchedule($this->workOrder);
        $this->dueOn = (string) $this->workOrder->due_on?->toDateString();
        [$this->plannedStart, $this->plannedFinish] = [$dates['start'], $dates['finish']];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'work-order-schedule');
    }
}
