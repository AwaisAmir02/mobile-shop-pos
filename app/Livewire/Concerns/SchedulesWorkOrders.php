<?php

namespace App\Livewire\Concerns;

use App\Enums\CompanyTool;
use App\Enums\SalesOrderStatus;
use App\Enums\ShopScreen;
use App\Enums\WholesaleTool;
use App\Models\SalesOrder;
use App\Models\WorkOrder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Auth;

/** The schedule fields of a work order form (partials/schedule-fields), for the screens that have them. */
trait SchedulesWorkOrders
{
    public string $plannedStart = '';
    public string $plannedFinish = '';
    public string $priority = 'normal';
    public string $salesOrderId = '';

    protected function plansProduction(): bool
    {
        return Auth::user()->shop->usesTool(CompanyTool::ProductionPlanning);
    }

    /** @return array<string, mixed> for WorkOrderSchedule; nothing without the tool */
    protected function scheduleInput(): array
    {
        return $this->plansProduction()
            ? ['planned_start' => $this->plannedStart, 'planned_finish' => $this->plannedFinish, 'priority' => $this->priority, 'sales_order_id' => $this->salesOrderId]
            : [];
    }

    protected function fillSchedule(?WorkOrder $order): void
    {
        $this->plannedStart = (string) $order?->planned_start?->toDateString();
        $this->plannedFinish = (string) $order?->planned_finish?->toDateString();
        $this->priority = $order?->priority->value ?? 'normal';
        $this->salesOrderId = (string) $order?->sales_order_id;
    }

    protected function seesSalesOrders(): bool
    {
        return Auth::user()->shop->usesTool(WholesaleTool::SalesOrders) && Auth::user()->hasAccessTo(ShopScreen::Sales);
    }

    /** Customers' orders waiting to be delivered, and the one already chosen. */
    protected function salesOrderOptions(): Collection
    {
        return $this->plansProduction() && $this->seesSalesOrders()
            ? SalesOrder::query()->with('customer')->where(fn ($q) => $q->where('status', SalesOrderStatus::Booked->value)->orWhere('id', (int) $this->salesOrderId))->latest('id')->limit(200)->get()
            : collect();
    }
}
