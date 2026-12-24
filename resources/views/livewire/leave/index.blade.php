<?php

use App\Actions\Leaves;
use App\Enums\LeaveStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Employee;
use App\Models\LeaveRequest;
use App\Models\LeaveType;
use App\Support\DoseSchedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Staff leave (App\Actions\Leaves), for whoever manages staff or payroll:
 * requests waiting for a decision first, each staff member's balance for the
 * year, and the shop's own leave types. Leave can be asked for on someone's
 * behalf here; staff with a login ask for their own under My leave.
 */
new #[Layout('layouts.app')] #[Title('Staff Leave')] class extends Component
{
    use Toasts, WithPagination;

    public const TABS = ['requests' => 'Requests', 'balances' => 'Balances', 'types' => 'Leave types'];

    #[Url(except: 'requests')]
    public string $show = 'requests';

    public int $year;

    /** @var array<string, mixed> */
    public array $form = [];
    public string $employeeId = '';

    public ?int $decidingId = null;
    public string $note = '';

    public ?int $typeId = null;
    /** @var array<string, mixed> */
    public array $typeForm = [];

    public ?int $allowanceEmployeeId = null;
    public ?int $allowanceTypeId = null;
    public string $allowance = '';

    public function mount(): void
    {
        $this->show = array_key_exists($this->show, self::TABS) ? $this->show : 'requests';
        $this->year = (int) now(DoseSchedule::TIMEZONE)->year;
    }

    public function updatedShow(): void
    {
        $this->show = array_key_exists($this->show, self::TABS) ? $this->show : 'requests';
        $this->resetPage();
    }

    public function openRequest(): void
    {
        $this->employeeId = '';
        $this->form = ['leave_type_id' => (string) LeaveType::query()->where('is_active', true)->orderBy('name')->value('id'),
            'from_date' => now(DoseSchedule::TIMEZONE)->toDateString(), 'to_date' => '', 'half_day' => false, 'reason' => ''];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'leave-request');
    }

    public function saveRequest(): void
    {
        $employee = Employee::query()->find((int) $this->employeeId);

        if ($employee === null) {
            $this->addError('employeeId', 'Choose who is going on leave.');

            return;
        }

        $this->attempt(fn () => Leaves::request($employee, $this->form, Auth::user()), 'Leave asked for. Approve it under Requests.', 'leave-request', 'form.');
    }

    public function approve(int $id): void
    {
        $this->attempt(fn () => Leaves::approve(LeaveRequest::findOrFail($id), Auth::user()), 'Approved.');
    }

    public function openReject(int $id): void
    {
        $this->decidingId = LeaveRequest::findOrFail($id)->id;
        $this->note = '';
        $this->dispatch('open-modal', name: 'leave-reject');
    }

    public function reject(): void
    {
        $this->attempt(fn () => Leaves::reject(LeaveRequest::findOrFail($this->decidingId), $this->note, Auth::user()), 'Rejected.', 'leave-reject');
    }

    public function cancelLeave(int $id): void
    {
        $this->attempt(fn () => Leaves::cancel(LeaveRequest::findOrFail($id), Auth::user()), 'Called off.');
    }

    public function openType(?int $id = null): void
    {
        $type = $id !== null ? LeaveType::findOrFail($id) : null;
        $this->typeId = $type?->id;
        $this->typeForm = ['name' => (string) $type?->name, 'days_per_year' => $type?->days_per_year !== null ? (string) (float) $type->days_per_year : '',
            'is_paid' => $type?->is_paid ?? true, 'is_active' => $type?->is_active ?? true];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'leave-type');
    }

    public function saveType(): void
    {
        $this->attempt(fn () => Leaves::saveType(Auth::user()->shop_id, $this->typeForm, $this->typeId ? LeaveType::findOrFail($this->typeId) : null),
            'Leave type saved.', 'leave-type', 'typeForm.');
    }

    public function openAllowance(int $employeeId, int $typeId): void
    {
        $this->allowanceEmployeeId = Employee::findOrFail($employeeId)->id;
        $this->allowanceTypeId = LeaveType::findOrFail($typeId)->id;
        $this->allowance = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'leave-allowance');
    }

    public function saveAllowance(): void
    {
        $this->attempt(fn () => Leaves::setAllowance(Employee::findOrFail($this->allowanceEmployeeId), LeaveType::findOrFail($this->allowanceTypeId),
            $this->year, $this->allowance), 'Allowance saved.', 'leave-allowance');
    }

    protected function attempt(callable $action, string $message, ?string $modal = null, string $prefix = ''): void
    {
        $this->resetErrorBag();

        try {
            $action();
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [in_array($k, ['leave', 'employee', 'allowance'], true) ? $k : $prefix.$k => $m])->all());
            collect($e->errors())->only('leave')->flatten()->each(fn ($m) => $this->toastError($m));

            return;
        }

        if ($modal !== null) {
            $this->dispatch('close-modal', name: $modal);
        }

        $this->toastSuccess($message);
    }

    public function with(): array
    {
        $types = LeaveType::query()->orderByDesc('is_active')->orderBy('name')->get();
        $staff = Employee::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'shop_id']);

        return [
            'types' => $types,
            'staff' => $staff,
            'requests' => $this->show === 'requests'
                ? LeaveRequest::query()->with('employee:id,name', 'type:id,name,is_paid', 'requester:id,name', 'decider:id,name')
                    ->orderByRaw("status = 'pending' desc")->latest('from_date')->paginate(25)
                : null,
            'balances' => $this->show === 'balances' ? Leaves::balances($staff, $types->where('is_active', true), $this->year) : [],
            'deciding' => $this->decidingId ? LeaveRequest::with('employee:id,name')->find($this->decidingId) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Leave asked for, approved and left, for each of your staff.">Staff Leave</x-ui.page-header>
    </x-slot>
    @if (Auth::user()->hasAccessTo('payroll'))
        <x-ui.module-tabs module="payroll" />
    @endif

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <x-ui.segmented wire:model.live="show" name="show" label="Show" :options="$this::TABS" class="w-full sm:w-96" />
        <div class="flex gap-2">
            @if ($show === 'types')
                <x-ui.button variant="secondary" wire:click="openType" data-new-leave-type>Add a leave type</x-ui.button>
            @endif
            @if ($types->where('is_active', true)->isNotEmpty())
                <x-ui.button wire:click="openRequest" data-new-leave>Record leave</x-ui.button>
            @endif
        </div>
    </div>

    @if ($types->isEmpty() && $show !== 'types')
        <x-ui.alert variant="info" class="mb-4">Add your leave types first (Annual, Sick, Casual...), with their days a year, under Leave types.</x-ui.alert>
    @endif

    @include('livewire.leave.partials.'.$show)
    @include('livewire.leave.partials.modals')
</div>
