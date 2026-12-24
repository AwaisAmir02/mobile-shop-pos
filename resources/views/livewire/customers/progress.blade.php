<?php

use App\Actions\MemberProgress;
use App\Enums\ServiceTradeTool;
use App\Livewire\Concerns\Toasts;
use App\Models\BodyMeasurement;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\WorkoutPlan;
use App\Support\ProgressChart;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * On a gym or personal-training member's page: their body measurements over
 * time with a weight chart and the change since the first reading, and the
 * workout plans their trainer wrote (newest first, earlier ones kept).
 */
new class extends Component
{
    use Toasts;

    #[Locked]
    public int $customerId;

    #[Locked]
    public ?int $measurementId = null;
    public array $measure = [];

    #[Locked]
    public ?int $planId = null;
    public array $plan = [];

    public bool $showOlderPlans = false;

    public function boot(): void
    {
        abort_unless(Auth::user()->shop?->usesTool(ServiceTradeTool::Progress), 404);
    }

    public function mount(int $customerId): void
    {
        $this->customerId = Customer::findOrFail($customerId)->id;
    }

    protected function customer(): Customer
    {
        return Customer::findOrFail($this->customerId);
    }

    public function editMeasurement(?int $id = null): void
    {
        $row = $id === null ? null : BodyMeasurement::where('customer_id', $this->customerId)->findOrFail($id);
        $this->measurementId = $row?->id;
        $this->measure = ['measured_on' => ($row?->measured_on ?? today())->toDateString(), 'note' => (string) $row?->note];
        foreach (array_keys(BodyMeasurement::FIELDS) as $field) {
            $this->measure[$field] = $row?->{$field} === null ? '' : rtrim(rtrim(number_format($row->{$field}, 2, '.', ''), '0'), '.');
        }
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'body-measurement');
    }

    public function saveMeasurement(): void
    {
        $this->resetErrorBag();
        $row = $this->measurementId === null ? null : BodyMeasurement::where('customer_id', $this->customerId)->findOrFail($this->measurementId);
        try {
            MemberProgress::saveMeasurement($this->customer(), $this->measure, $row);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ["measure.{$k}" => $m])->all());

            return;
        }
        $this->dispatch('close-modal', name: 'body-measurement');
        $this->toastSuccess('Measurements saved.');
    }

    public function deleteMeasurement(int $id): void
    {
        BodyMeasurement::where('customer_id', $this->customerId)->findOrFail($id)->delete();
        $this->toastSuccess('Measurements removed.');
    }

    public function editPlan(?int $id = null, bool $copy = false): void
    {
        $row = $id === null ? null : WorkoutPlan::where('customer_id', $this->customerId)->findOrFail($id);
        $this->planId = $copy ? null : $row?->id;
        $this->plan = [
            'title' => (string) $row?->title, 'workout' => (string) $row?->workout, 'diet' => (string) $row?->diet,
            'starts_on' => ($copy || $row === null ? today() : $row->starts_on)->toDateString(),
            'employee_id' => $row?->employee_id ? (string) $row->employee_id : '',
        ];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'workout-plan');
    }

    public function savePlan(): void
    {
        $this->resetErrorBag();
        $row = $this->planId === null ? null : WorkoutPlan::where('customer_id', $this->customerId)->findOrFail($this->planId);
        try {
            MemberProgress::savePlan($this->customer(), ['employee_id' => $this->plan['employee_id'] ?: null] + $this->plan, $row);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ["plan.{$k}" => $m])->all());

            return;
        }
        $this->dispatch('close-modal', name: 'workout-plan');
        $this->toastSuccess('Plan saved.');
    }

    public function deletePlan(int $id): void
    {
        WorkoutPlan::where('customer_id', $this->customerId)->findOrFail($id)->delete();
        $this->toastSuccess('Plan removed.');
    }

    public function with(): array
    {
        $customer = $this->customer();
        $rows = BodyMeasurement::where('customer_id', $customer->id)->orderBy('measured_on')->orderBy('id')->get();
        $weights = $rows->filter(fn ($r) => $r->weight_kg !== null)->map(fn ($r) => ['date' => $r->measured_on, 'value' => $r->weight_kg])->values()->all();
        $current = MemberProgress::currentPlan($customer);

        return [
            'rows' => $rows->reverse()->values(),
            'changes' => MemberProgress::changes($rows),
            'chart' => count($weights) >= 2 ? ProgressChart::build($weights, 'kg') : null,
            'current' => $current?->load('trainer'),
            'shareUrl' => $current ? MemberProgress::shareUrl($current, $customer, (string) Auth::user()->shop->name) : null,
            'olderPlans' => WorkoutPlan::where('customer_id', $customer->id)->when($current, fn ($q) => $q->whereKeyNot($current->id))
                ->with('trainer:id,name')->orderByDesc('starts_on')->orderByDesc('id')->get(),
            'trainers' => Employee::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'fields' => BodyMeasurement::FIELDS,
        ];
    }
}; ?>

<div data-member-progress>
<div class="mb-6 grid grid-cols-1 gap-6 lg:grid-cols-2">
    <x-ui.card title="Progress" description="Body measurements over time">
        @if ($chart)
            <x-progress.weight-chart :chart="$chart" />
        @endif
        @if ($changes)
            <dl class="mt-3 grid grid-cols-2 gap-2 sm:grid-cols-4" data-progress-changes>
                @foreach ($changes as $field => $c)
                    <div class="rounded-lg bg-surface-sunken px-3 py-2">
                        <dt class="text-xs text-ink-faint">{{ $c['label'] }}</dt>
                        <dd class="text-sm font-semibold text-ink tabular-nums">{{ $c['change'] > 0 ? '+' : ($c['change'] < 0 ? '−' : '') }}{{
                            rtrim(rtrim(number_format(abs($c['change']), 1), '0'), '.') ?: '0' }} {{ $c['unit'] }}</dd>
                        <dd class="text-xs text-ink-faint tabular-nums">{{ rtrim(rtrim(number_format($c['first'], 1), '0'), '.') }} to {{ rtrim(rtrim(number_format($c['latest'], 1), '0'), '.') }}</dd>
                    </div>
                @endforeach
            </dl>
        @endif
        @if ($rows->isEmpty())
            <p class="text-sm text-ink-muted">No measurements yet. Record weight, body fat and sizes at each check, and the change shows here.</p>
        @else
            @include('livewire.customers.partials.progress-readings')
        @endif
        <x-ui.button size="sm" variant="secondary" class="mt-3" wire:click="editMeasurement" data-add-measurement>Add Measurements</x-ui.button>
    </x-ui.card>

    @include('livewire.customers.partials.progress-plans')
</div>

    @include('livewire.customers.partials.progress-modals')
</div>
