<?php

use App\Actions\CourierRiders;
use App\Livewire\Concerns\Toasts;
use App\Enums\ConsignmentStatus;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Employee;
use App\Models\User;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Riders (Courier group C2): who carries parcels, and the login each opens their own on. */
new #[Layout('layouts.app')] #[Title('Riders')] class extends Component
{
    use Toasts;

    public ?int $riderId = null;
    /** @var array<string, mixed> */
    public array $form = [];

    public function mount(): void
    {
        $this->form = self::blank();
    }

    protected static function blank(): array
    {
        return ['employee_id' => '', 'name' => '', 'phone' => '', 'vehicle' => '', 'is_active' => true, 'login' => CourierRiders::LOGIN_OWN, 'login_name' => '', 'password' => '', 'user_id' => '', 'branch_id' => ''];
    }

    public function edit(?int $id = null): void
    {
        $rider = $id ? CourierRider::query()->with(['employee', 'user'])->findOrFail($id) : null;
        $user = $rider?->user;
        $this->riderId = $rider?->id;
        $this->form = $rider === null ? self::blank() : [
            'employee_id' => '', 'name' => $rider->name(), 'phone' => (string) $rider->employee?->phone, 'vehicle' => (string) $rider->vehicle, 'is_active' => $rider->is_active,
            'login' => match (true) { $user === null => CourierRiders::LOGIN_NONE, $user->is_rider => CourierRiders::LOGIN_OWN, default => CourierRiders::LOGIN_TEAM },
            'login_name' => $user?->is_rider ? ($user->email ?? '0'.substr((string) $user->phone, 2)) : '', 'password' => '', 'user_id' => $user !== null && ! $user->is_rider ? (string) $user->id : '', 'branch_id' => (string) $rider->homeBranchId(),
        ];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'rider-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();

        try {
            CourierRiders::save(Auth::user()->shop, $this->form, $this->riderId ? CourierRider::findOrFail($this->riderId) : null);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError('form.'.$key, $messages[0]);
            }

            return;
        }

        $this->form['password'] = '';
        $this->dispatch('close-modal', name: 'rider-form');
        $this->toastSuccess('Rider saved.');
    }

    public function remove(int $id): void
    {
        try {
            CourierRiders::remove(CourierRider::findOrFail($id));
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Rider removed.');
    }

    public function with(): array
    {
        $riders = CourierRider::query()->with(['employee', 'user'])->orderByDesc('is_active')->get()->sortBy(fn (CourierRider $rider) => [! $rider->is_active, mb_strtolower($rider->name())])->values();

        return [
            'riders' => $riders,
            // A network's rider works from one branch; someone who works at one branch adds riders there.
            'branches' => CourierNetwork::usedBy(Auth::user()->shop) && BranchContext::current()->restrictedBranchId() === null ? BranchContext::current()->branchesFor(Auth::user()->shop_id) : collect(),
            'out' => Consignment::query()->whereIn('status', ConsignmentStatus::openValues())->whereNotNull('run_sheet_id')->selectRaw('courier_rider_id, count(*) as total')->groupBy('courier_rider_id')->toBase()->pluck('total', 'courier_rider_id'),
            'staff' => Employee::query()->where('is_active', true)->whereNotIn('id', $riders->pluck('employee_id'))->orderBy('name')->get(['id', 'name']),
            'team' => User::query()->where('shop_id', Auth::user()->shop_id)->where('is_rider', false)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('run-sheets.index') }}" back-label="Run Sheets" subtitle="Who carries your parcels, and how they sign in">Riders</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex justify-end" data-page-actions><x-ui.button wire:click="edit" data-add-rider>Add Rider</x-ui.button></div>

    @if ($riders->isEmpty())
        <x-ui.empty-state title="No riders yet" description="Add yourself first if you deliver too, then anyone who works for you." />
    @else
        <x-ui.table :headers="['Rider', 'Signs in with', 'Out with', '']" data-riders>
            @foreach ($riders as $rider)
                <tr wire:key="rider-{{ $rider->id }}">
                    <td class="px-4 py-3 text-sm"><span class="font-semibold {{ $rider->is_active ? 'text-ink' : 'text-ink-faint' }}">{{ $rider->name() }}</span>@unless ($rider->is_active) <x-ui.badge>Off</x-ui.badge>@endunless<span class="block text-xs text-ink-faint">{{ collect([$branches->firstWhere('id', $rider->homeBranchId())?->name, $rider->employee?->phone, $rider->vehicle])->filter()->implode(' · ') }}</span></td>
                    <td class="px-4 py-3 text-sm text-ink-muted">{{ $rider->user === null ? 'No login' : $rider->user->loginLabel() }}@if ($rider->user && ! $rider->user->is_rider)<span class="block text-xs text-ink-faint">Their team login</span>@endif</td>
                    <td class="px-4 py-3 text-sm tabular-nums text-ink">{{ ($count = $out[$rider->id] ?? 0) === 0 ? 'None' : $count.' '.($count === 1 ? 'parcel' : 'parcels') }}</td>
                    <td class="px-4 py-3 text-right text-sm"><x-ui.button size="sm" variant="ghost" wire:click="edit({{ $rider->id }})">Edit</x-ui.button><x-ui.button size="sm" variant="ghost" wire:click="remove({{ $rider->id }})" confirm="Remove {{ $rider->name() }}?">Remove</x-ui.button></td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="rider-form" max-width="md">
        <form wire:submit="save" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $riderId ? 'Edit rider' : 'Add rider' }}</h2>
            @if (! $riderId && $staff->isNotEmpty())
                <x-ui.field label="Already on your staff?" name="form.employee_id" for="riderEmployee">
                    <select wire:model.live="form.employee_id" id="riderEmployee" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">No, someone new</option>
                        @foreach ($staff as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach
                    </select>
                </x-ui.field>
            @endif
            @if ($form['employee_id'] === '')
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Name" name="form.name" for="riderName"><x-ui.input wire:model="form.name" id="riderName" /></x-ui.field>
                    <x-ui.field label="Phone" name="form.phone" for="riderPhone" help="Optional"><x-ui.input wire:model="form.phone" id="riderPhone" type="tel" placeholder="03xx xxxxxxx" /></x-ui.field>
                </div>
            @endif
            <x-ui.field label="Vehicle" name="form.vehicle" for="riderVehicle" help="Optional, like CD70 LEB-1234"><x-ui.input wire:model="form.vehicle" id="riderVehicle" /></x-ui.field>

            @if ($branches->isNotEmpty())
                <x-ui.field label="Works from" name="form.branch_id" for="riderBranch" help="They take out parcels and hand in cash there">
                    <select wire:model="form.branch_id" id="riderBranch" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Where you are working now</option>
                        @foreach ($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach
                    </select>
                </x-ui.field>
            @endif

            <x-ui.field label="Signing in" name="form.login" for="riderLogin">
                <select wire:model.live="form.login" id="riderLogin" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="own">Own login, sees only their parcels</option>
                    <option value="team">Someone who already signs in here</option>
                    <option value="none">No login, the office records for them</option>
                </select>
            </x-ui.field>
            @if ($form['login'] === 'own')
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Mobile or email" name="form.login_name" for="riderLoginName"><x-ui.input wire:model="form.login_name" id="riderLoginName" autocomplete="off" /></x-ui.field>
                    <x-ui.field label="Password" name="form.password" for="riderPassword" :help="$riderId && $form['login_name'] !== '' ? 'Blank keeps the one they have' : 'Tell it to the rider yourself'"><x-ui.input wire:model="form.password" id="riderPassword" type="password" autocomplete="new-password" /></x-ui.field>
                </div>
                <p class="text-xs text-ink-faint">Rider logins don't count towards your plan's staff users.</p>
            @elseif ($form['login'] === 'team')
                <x-ui.field label="Who" name="form.user_id" for="riderUser">
                    <select wire:model="form.user_id" id="riderUser" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Choose…</option>
                        @foreach ($team as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach
                    </select>
                </x-ui.field>
            @endif
            @if ($riderId)<x-ui.checkbox wire:model="form.is_active" value="1" label="Working for you now" />@endif
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'rider-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save Rider</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
