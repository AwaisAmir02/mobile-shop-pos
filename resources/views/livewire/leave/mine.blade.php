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
use Livewire\Volt\Component;

/**
 * My leave: a staff member whose login is linked to their staff record asks
 * for leave, sees what they have left and withdraws a request. A login with
 * no staff record behind it has nothing here.
 */
new #[Layout('layouts.app')] #[Title('My Leave')] class extends Component
{
    use Toasts;

    /** @var array<string, mixed> */
    public array $form = [];

    public function mount(): void
    {
        abort_if($this->me() === null, 404);
        $this->resetForm();
    }

    protected function me(): ?Employee
    {
        return Employee::query()->where('user_id', Auth::id())->where('is_active', true)->first();
    }

    protected function resetForm(): void
    {
        $this->form = ['leave_type_id' => (string) LeaveType::query()->where('is_active', true)->orderBy('name')->value('id'),
            'from_date' => now(DoseSchedule::TIMEZONE)->addDay()->toDateString(), 'to_date' => '', 'half_day' => false, 'reason' => ''];
    }

    public function ask(): void
    {
        $this->resetErrorBag();

        try {
            Leaves::request($this->me() ?? abort(404), $this->form, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['form.'.$k => $m])->all());

            return;
        }

        $this->resetForm();
        $this->toastSuccess('Asked. You\'ll see here when it is decided.');
    }

    public function withdraw(int $id): void
    {
        $request = LeaveRequest::query()->where('employee_id', $this->me()?->id)->findOrFail($id);

        try {
            Leaves::cancel($request, Auth::user());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Withdrawn.');
    }

    public function with(): array
    {
        $me = $this->me();
        $types = LeaveType::query()->where('is_active', true)->orderBy('name')->get();
        $year = (int) now(DoseSchedule::TIMEZONE)->year;

        return [
            'me' => $me,
            'leaveTypes' => $types,
            'balances' => Leaves::balances(collect([$me]), $types, $year)[$me->id] ?? [],
            'year' => $year,
            'requests' => LeaveRequest::query()->where('employee_id', $me->id)->with('type:id,name')->latest('from_date')->limit(30)->get(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Ask for leave and see what you have left this year.">My Leave</x-ui.page-header>
    </x-slot>

    <div class="grid gap-6 lg:grid-cols-2">
        <x-ui.card title="Ask for leave">
            @if ($leaveTypes->isEmpty())
                <p class="text-sm text-ink-muted">Your shop hasn't set up its leave types yet.</p>
            @else
                <form wire:submit="ask" class="space-y-4" data-my-leave-form>
                    @include('livewire.leave.partials.request-fields')
                    <x-ui.error :messages="$errors->get('form.employee')" />
                    <div class="flex justify-end"><x-ui.button type="submit">Ask</x-ui.button></div>
                </form>
            @endif
        </x-ui.card>

        <x-ui.card title="Left in {{ $year }}">
            <dl class="divide-y divide-line text-sm" data-my-balances>
                @foreach ($leaveTypes as $t)
                    <div class="flex justify-between py-2"><dt>{{ $t->name }}</dt>
                        <dd class="tabular-nums font-semibold">{{ ($balances[$t->id] ?? null) === null ? 'No limit' : Leaves::days($balances[$t->id]) }}</dd></div>
                @endforeach
            </dl>
        </x-ui.card>
    </div>

    <h2 class="mb-2 mt-6 font-semibold text-ink">Your requests</h2>
    @if ($requests->isEmpty())
        <x-ui.empty-state title="Nothing asked for yet" />
    @else
        <x-ui.table :headers="['Leave', 'Days', 'Status', '']" stack data-my-requests>
            @foreach ($requests as $r)
                <x-ui.table-row wire:key="my-{{ $r->id }}">
                    <x-ui.table-cell label="Leave" primary>
                        {{ $r->type?->name }}
                        <span class="block text-xs text-ink-faint">{{ $r->from_date->format('d M') }}{{ $r->to_date->ne($r->from_date) ? ' to '.$r->to_date->format('d M') : '' }}</span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Days">{{ Leaves::days((float) $r->days) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Status">
                        <x-ui.badge :variant="$r->status->badge()">{{ $r->status->label() }}</x-ui.badge>
                        @if ($r->decision_note)
                            <span class="block text-xs text-ink-faint">{{ $r->decision_note }}</span>
                        @endif
                    </x-ui.table-cell>
                    <x-ui.table-cell label="" actions>
                        @if ($r->status === LeaveStatus::Pending)
                            <x-ui.button size="sm" variant="ghost" wire:click="withdraw({{ $r->id }})">Withdraw</x-ui.button>
                        @endif
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
    @endif
</div>
