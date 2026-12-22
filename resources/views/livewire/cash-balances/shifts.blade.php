<?php

use App\Actions\CashShifts;
use App\Enums\CashShiftStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\CashShift;
use App\Models\User;
use App\Services\Billing\Entitlements;
use App\Support\MoneyFlow;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Cash & Balances › Shifts: every cashier's shifts, per shift: the float,
 * what should have been there, what was counted, and the difference. Whoever
 * has Cash & Balances can close a shift a cashier left open, or reopen one
 * closed by mistake (its correction comes out of the balances again).
 */
new class extends Component
{
    use Toasts;

    #[Url(as: 'shift_from')]
    public string $from = '';

    #[Url(as: 'shift_to')]
    public string $to = '';

    #[Url(as: 'cashier')]
    public string $cashier = '';

    public ?int $actingOn = null;
    public string $countedAmount = '';
    public string $reopenReason = '';

    public function mount(): void
    {
        if ($this->from === '' && $this->to === '') {
            $this->to = MoneyFlow::today();
            $this->from = CarbonImmutable::parse($this->to)->subDays(6)->toDateString();
        }
    }

    protected function shift(int $id): CashShift
    {
        return CashShift::query()->findOrFail($id);
    }

    public function openClose(int $id): void
    {
        $this->resetErrorBag();
        $this->actingOn = $this->shift($id)->id;
        $this->countedAmount = '';
        $this->dispatch('open-modal', name: 'close-shift');
    }

    public function closeShift(): void
    {
        $this->validate(['countedAmount' => ['required', 'numeric', 'min:0', 'max:99999999']], [], ['countedAmount' => 'counted cash']);
        $shift = CashShifts::close($this->shift((int) $this->actingOn), (float) $this->countedAmount, 'Closed by '.Auth::user()->name, Auth::id());
        $this->dispatch('close-modal', name: 'close-shift');
        $this->toastSuccess('Shift '.$shift->number().' closed.');
    }

    public function openReopen(int $id): void
    {
        $this->resetErrorBag();
        $this->actingOn = $this->shift($id)->id;
        $this->reopenReason = '';
        $this->dispatch('open-modal', name: 'reopen-shift');
    }

    public function reopen(): void
    {
        $this->validate(['reopenReason' => ['required', 'string', 'max:200']], [], ['reopenReason' => 'reason']);
        $shift = CashShifts::reopen($this->shift((int) $this->actingOn), Auth::id(), $this->reopenReason);
        $this->dispatch('close-modal', name: 'reopen-shift');
        $this->toastSuccess('Shift '.$shift->number().' is open again.');
    }

    public function with(): array
    {
        [$from, $to] = $this->from > $this->to && $this->to !== '' ? [$this->to, $this->from] : [$this->from, $this->to];
        $offset = CarbonImmutable::now(Entitlements::TIMEZONE)->utcOffset();
        $shifts = CashShift::query()
            ->with('user')
            ->when($from !== '', fn ($q) => $q->where('opened_at', '>=', CarbonImmutable::parse($from, Entitlements::TIMEZONE)->utc()))
            ->when($to !== '', fn ($q) => $q->where('opened_at', '<', CarbonImmutable::parse($to, Entitlements::TIMEZONE)->addDay()->utc()))
            ->when(ctype_digit($this->cashier), fn ($q) => $q->where('user_id', (int) $this->cashier))
            ->latest('opened_at')
            ->limit(200)
            ->get();

        return [
            'shifts' => $shifts,
            // What an open shift should hold now; a closed one keeps what it was closed with.
            'expectedNow' => $shifts->filter->isOpen()->mapWithKeys(fn (CashShift $shift) => [$shift->id => CashShifts::summary($shift)['expected']]),
            'cashiers' => User::query()->whereIn('id', CashShift::query()->select('user_id')->distinct())->orderBy('name')->get(['id', 'name']),
            'bucketLabels' => collect((new MoneyFlow((int) Auth::user()->shop_id))->buckets())->map(fn (array $bucket) => $bucket['label']),
            'totals' => [
                'short' => round(-$shifts->where('difference', '<', 0)->sum('difference'), 2),
                'over' => round($shifts->where('difference', '>', 0)->sum('difference'), 2),
            ],
        ];
    }
}; ?>

@php
    $money = fn ($value) => 'Rs '.number_format((float) $value, 2);
    $at = fn ($time) => $time?->timezone(Entitlements::TIMEZONE)->format('d M, h:i A');
@endphp

<div data-shifts-tab>
    <div class="mb-5 flex flex-wrap items-end gap-3">
        <x-ui.field label="From" for="shiftFrom">
            <x-ui.input wire:model.live="from" id="shiftFrom" type="date" />
        </x-ui.field>
        <x-ui.field label="To" for="shiftTo">
            <x-ui.input wire:model.live="to" id="shiftTo" type="date" />
        </x-ui.field>
        <x-ui.field label="Cashier" for="shiftCashier">
            <x-ui.select wire:model.live="cashier" id="shiftCashier">
                <option value="">Everyone</option>
                @foreach ($cashiers as $person)
                    <option value="{{ $person->id }}">{{ $person->name }}</option>
                @endforeach
            </x-ui.select>
        </x-ui.field>
    </div>

    <div class="mb-5 grid grid-cols-2 gap-4 lg:grid-cols-4">
        <x-ui.stat label="Shifts" :value="$shifts->count()" :sub="$shifts->filter->isOpen()->count().' still open'" />
        <x-ui.stat label="Short" :value="$money($totals['short'])" />
        <x-ui.stat label="Over" :value="$money($totals['over'])" />
    </div>

    @if ($shifts->isEmpty())
        <x-ui.empty-state title="No shifts in these dates" description="Cashiers open and close their shifts on My Shift, under Sales." />
    @else
        <x-ui.table stack :headers="['Cashier', 'Shift', 'Float', 'Expected', 'Counted', 'Difference', '']">
            @foreach ($shifts as $shift)
                <x-ui.table-row wire:key="shift-{{ $shift->id }}" data-shift-row="{{ $shift->id }}">
                    <x-ui.table-cell primary>
                        {{ $shift->user?->name ?? 'Removed user' }}
                        <span class="ui-sub">{{ $bucketLabels[$shift->bucket] ?? 'Removed account' }} · {{ $shift->number() }}</span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Shift">
                        {{ $at($shift->opened_at) }}
                        <span class="ui-sub">
                            @if ($shift->isOpen())
                                <x-ui.badge variant="warning">Open</x-ui.badge>
                            @else
                                to {{ $at($shift->closed_at) }}
                            @endif
                        </span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Float">{{ $money($shift->opening_float) }}</x-ui.table-cell>
                    <x-ui.table-cell label="Expected">
                        {{ $money($shift->isOpen() ? $expectedNow[$shift->id] : $shift->expected) }}
                        @if ($shift->isOpen())<span class="ui-sub">so far</span>@endif
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Counted">{{ $shift->counted !== null ? $money($shift->counted) : '—' }}</x-ui.table-cell>
                    <x-ui.table-cell label="Difference">
                        <x-cash-shifts.difference :amount="$shift->difference" />
                        @if ($shift->note)<span class="ui-sub">{{ $shift->note }}</span>@endif
                    </x-ui.table-cell>
                    <x-ui.table-cell actions align="right">
                        @if ($shift->isOpen())
                            <x-ui.button size="sm" variant="secondary" wire:click="openClose({{ $shift->id }})" data-close-shift-for="{{ $shift->id }}">Close</x-ui.button>
                        @else
                            <x-ui.button size="sm" variant="ghost" wire:click="openReopen({{ $shift->id }})" data-reopen-shift="{{ $shift->id }}">Reopen</x-ui.button>
                        @endif
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="close-shift" max-width="sm">
        <form wire:submit="closeShift" class="p-6">
            <h2 class="text-lg font-bold text-ink">Close this shift</h2>
            <p class="mt-1 text-sm text-ink-muted">For a cashier who left without closing it: count the drawer and enter it.</p>
            <x-ui.field label="Cash counted" name="countedAmount" for="staffCounted" class="mt-5" required>
                <x-ui.input wire:model="countedAmount" id="staffCounted" type="number" min="0" step="0.01" />
            </x-ui.field>
            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'close-shift' })">Cancel</x-ui.button>
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="closeShift">Close shift</x-ui.button>
            </div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="reopen-shift" max-width="sm">
        <form wire:submit="reopen" class="p-6">
            <h2 class="text-lg font-bold text-ink">Reopen this shift</h2>
            <p class="mt-1 text-sm text-ink-muted">Its count comes out of Cash &amp; Balances, and it can be closed again with a new count.</p>
            <x-ui.field label="Why" name="reopenReason" for="reopenReason" class="mt-5" required>
                <x-ui.input wire:model="reopenReason" id="reopenReason" maxlength="200" />
            </x-ui.field>
            <div class="mt-6 flex justify-end gap-3">
                <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'reopen-shift' })">Cancel</x-ui.button>
                <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="reopen">Reopen</x-ui.button>
            </div>
        </form>
    </x-ui.modal>
</div>
