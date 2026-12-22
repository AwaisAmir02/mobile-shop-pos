<?php

use App\Actions\CashShifts;
use App\Enums\CashShiftStatus;
use App\Enums\ShopTerm;
use App\Livewire\Concerns\Toasts;
use App\Models\CashShift;
use App\Services\Billing\Entitlements;
use App\Support\BranchContext;
use App\Support\MoneyFlow;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * A cashier's own shift: open it with the float in the drawer, see what
 * should be there as the day goes on, and close it with a count. The owner
 * and anyone with Cash & Balances see everyone's on its Shifts tab.
 */
new #[Layout('layouts.app')] #[Title('My Shift')] class extends Component
{
    use Toasts;

    public string $bucket = '';
    public string $openingFloat = '';
    public string $openNote = '';
    public string $countedAmount = '';
    public string $closeNote = '';

    public function mount(): void
    {
        $this->bucket = (string) array_key_first($this->buckets());
    }

    /** @return array<string, string> */
    protected function buckets(): array
    {
        $shopId = (int) Auth::user()->shop_id;

        return CashShifts::buckets($shopId, BranchContext::current()->recordingBranchIdFor($shopId));
    }

    public function open(): void
    {
        $this->validate([
            'openingFloat' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'openNote' => ['nullable', 'string', 'max:255'],
        ], [], ['openingFloat' => 'float']);

        $shift = CashShifts::open(Auth::user(), $this->bucket, (float) $this->openingFloat, $this->openNote);
        $this->reset('openingFloat', 'openNote');
        $this->toastSuccess('Shift '.$shift->number().' open.');
    }

    public function close(): void
    {
        $this->validate([
            'countedAmount' => ['required', 'numeric', 'min:0', 'max:99999999'],
            'closeNote' => ['nullable', 'string', 'max:255'],
        ], [], ['countedAmount' => 'counted cash']);

        $shift = CashShifts::openFor(Auth::user()) ?? abort(404);
        $shift = CashShifts::close($shift, (float) $this->countedAmount, $this->closeNote, Auth::id());
        $this->reset('countedAmount', 'closeNote');
        $difference = (float) $shift->difference;
        $this->toastSuccess(abs($difference) < 0.005
            ? 'Shift closed. The count matches.'
            : 'Shift closed. Rs '.number_format(abs($difference), 2).($difference < 0 ? ' short' : ' over').'; Cash & Balances now matches your count.');
    }

    public function with(): array
    {
        $open = CashShifts::openFor(Auth::user());

        return [
            'open' => $open,
            'summary' => $open ? CashShifts::summary($open) : null,
            'buckets' => $this->buckets(),
            'bucketLabels' => collect((new MoneyFlow((int) Auth::user()->shop_id))->buckets())->map(fn (array $bucket) => $bucket['label']),
            'required' => CashShifts::required(Auth::user()->shop),
            'recent' => CashShift::query()
                ->where('user_id', Auth::id())
                ->where('status', CashShiftStatus::Closed->value)
                ->latest('opened_at')
                ->limit(10)
                ->get(),
        ];
    }
}; ?>

@php($money = fn ($value) => 'Rs '.number_format((float) $value, 2))

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Open your shift with the cash in the drawer, and count it when you hand over">My Shift</x-ui.page-header>
    </x-slot>

    @if ($open)
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3" data-shift-open="{{ $open->id }}">
            <div class="space-y-6 lg:col-span-2">
                <div class="grid grid-cols-2 gap-4 lg:grid-cols-4">
                    <x-ui.stat label="Float" :value="$money($open->opening_float)" :sub="'Since '.$open->opened_at->timezone(Entitlements::TIMEZONE)->format('d M, h:i A')" />
                    <x-ui.stat label="Came in" :value="$money($summary['in'])" />
                    <x-ui.stat label="Went out" :value="$money($summary['out'])" />
                    <x-ui.stat label="Should be there" :value="$money($summary['expected'])" tone="brand" data-shift-expected />
                </div>

                <x-ui.card title="This shift so far" :description="($bucketLabels[$open->bucket] ?? 'Cash').' · '.$open->number()">
                    @if ($summary['by_source']->isEmpty())
                        <p class="text-sm text-ink-faint">Nothing recorded into this cash yet.</p>
                    @else
                        <dl class="divide-y divide-line text-sm">
                            @foreach ($summary['by_source'] as $source => $amounts)
                                <div class="flex justify-between gap-3 py-2">
                                    <dt class="text-ink-muted">{{ ShopTerm::say(MoneyFlow::SOURCES[$source] ?? $source) }}</dt>
                                    <dd class="text-right tabular-nums">
                                        @if ($amounts['in'] > 0)<span class="text-success">+ {{ $money($amounts['in']) }}</span>@endif
                                        @if ($amounts['out'] > 0)<span class="ml-2 text-danger">− {{ $money($amounts['out']) }}</span>@endif
                                    </dd>
                                </div>
                            @endforeach
                        </dl>
                    @endif
                    <p class="mt-3 text-xs text-ink-faint">
                        Only what you record counts here: sales, refunds and other money you mark as paid into this cash.
                        Pick the right cash or account when you take a payment.
                    </p>
                </x-ui.card>
            </div>

            <x-ui.card title="Close shift">
                <form wire:submit="close" class="space-y-4">
                    <x-ui.field label="Cash counted" name="countedAmount" for="countedAmount" required help="Count everything in the drawer, float included">
                        <x-ui.input wire:model="countedAmount" id="countedAmount" type="number" min="0" step="0.01" inputmode="decimal" />
                    </x-ui.field>
                    <x-ui.field label="Note" name="closeNote" for="closeNote" help="Optional, e.g. why it's short">
                        <x-ui.input wire:model="closeNote" id="closeNote" maxlength="255" />
                    </x-ui.field>
                    <x-ui.button type="submit" class="w-full justify-center" wire:loading.attr="disabled" wire:target="close" data-close-shift>Close shift</x-ui.button>
                    <p class="text-xs text-ink-faint">Any difference is booked into Cash &amp; Balances, so the cash there matches your count.</p>
                </form>
            </x-ui.card>
        </div>
    @else
        <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
            <x-ui.card title="Open a shift" class="lg:col-span-1" data-shift-closed>
                @if ($required)
                    <x-ui.note class="mb-4">Your shop asks for an open shift before you sell.</x-ui.note>
                @endif
                <form wire:submit="open" class="space-y-4">
                    @if (count($buckets) > 1)
                        <x-ui.field label="Counting" name="bucket" for="shiftBucket">
                            <x-ui.select wire:model="bucket" id="shiftBucket">
                                @foreach ($buckets as $key => $label)
                                    <option value="{{ $key }}">{{ $label }}</option>
                                @endforeach
                            </x-ui.select>
                        </x-ui.field>
                    @endif
                    <x-ui.field label="Float in the drawer" name="openingFloat" for="openingFloat" required help="The change you start with">
                        <x-ui.input wire:model="openingFloat" id="openingFloat" type="number" min="0" step="0.01" inputmode="decimal" />
                    </x-ui.field>
                    <x-ui.field label="Note" name="openNote" for="openNote" help="Optional">
                        <x-ui.input wire:model="openNote" id="openNote" maxlength="255" />
                    </x-ui.field>
                    @error('bucket')<p class="text-sm text-danger">{{ $message }}</p>@enderror
                    <x-ui.button type="submit" class="w-full justify-center" wire:loading.attr="disabled" wire:target="open" data-open-shift>Open shift</x-ui.button>
                </form>
            </x-ui.card>

            <x-ui.card title="Your last shifts" class="lg:col-span-2" :padding="false">
                @if ($recent->isEmpty())
                    <p class="px-5 py-4 text-sm text-ink-faint">No closed shifts yet.</p>
                @else
                    <x-ui.table stack :headers="['Shift', 'Expected', 'Counted', 'Difference']">
                        @foreach ($recent as $shift)
                            <x-ui.table-row wire:key="my-shift-{{ $shift->id }}">
                                <x-ui.table-cell primary>
                                    {{ $shift->opened_at->timezone(Entitlements::TIMEZONE)->format('d M, h:i A') }}
                                    <span class="ui-sub">to {{ $shift->closed_at?->timezone(Entitlements::TIMEZONE)->format('h:i A') }} · {{ $shift->number() }}</span>
                                </x-ui.table-cell>
                                <x-ui.table-cell label="Expected">{{ $money($shift->expected) }}</x-ui.table-cell>
                                <x-ui.table-cell label="Counted">{{ $money($shift->counted) }}</x-ui.table-cell>
                                <x-ui.table-cell label="Difference"><x-cash-shifts.difference :amount="$shift->difference" /></x-ui.table-cell>
                            </x-ui.table-row>
                        @endforeach
                    </x-ui.table>
                @endif
            </x-ui.card>
        </div>
    @endif
</div>
