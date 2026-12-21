@if ($headOffice)
    <p class="mb-3 text-sm text-ink-muted">Shippers are paid from here, once a branch's cash has arrived.</p>
    @if ($byBranch->isNotEmpty())
        <x-ui.table class="mb-4" :headers="['Branch', 'COD still there']" data-branch-cash>
            @foreach ($byBranch as $branchId => $cash)
                <tr wire:key="bcash-{{ $branchId }}"><td class="px-4 py-3 text-sm font-semibold text-ink">{{ $branchNames[$branchId] ?? 'A removed branch' }}</td><td class="px-4 py-3 text-sm tabular-nums text-ink">Rs {{ number_format($cash, 2) }}</td></tr>
            @endforeach
        </x-ui.table>
    @endif
@else
    <div class="mb-4 flex flex-wrap items-center justify-between gap-3" data-branch-holds>
        <p class="text-sm text-ink-muted">COD at this branch, not sent yet: <b class="tabular-nums text-ink">Rs {{ number_format((float) $waiting->sum('counted'), 2) }}</b></p>
        <x-ui.button wire:click="openSend" data-open-send>Send to Head Office</x-ui.button>
    </div>
@endif

@if ($remittances->isEmpty())
    <x-ui.empty-state title="No cash sent yet" :description="$headOffice ? 'When a branch sends its COD here, it shows here for you to count.' : 'Riders hand their cash in under With riders. Send it to head office from here.'" />
@else
    <x-ui.table :headers="['Sent', 'Branch', 'Amount', 'Status', '']" data-remittances>
        @foreach ($remittances as $row)
            <tr wire:key="remit-{{ $row->id }}" @class(['opacity-60' => $row->status === \App\Enums\RemittanceStatus::Cancelled])>
                <td class="px-4 py-3 text-sm"><span class="font-semibold text-ink">{{ $row->number() }}</span><span class="block text-xs text-ink-faint">{{ $row->sent_on->format('d M Y') }}{{ $row->note ? ' · '.$row->note : '' }}</span></td>
                <td class="px-4 py-3 text-sm text-ink">{{ $row->branch?->name }}</td>
                <td class="px-4 py-3 text-sm tabular-nums text-ink">Rs {{ number_format($row->sentAmount(), 2) }}@if ((float) $row->other_amount > 0)<span class="block text-xs text-ink-faint">Rs {{ number_format((float) $row->other_amount, 2) }} of it isn't COD</span>@endif @if ($row->shortBy() > 0)<span class="block text-xs font-semibold text-danger">Rs {{ number_format($row->shortBy(), 2) }} short</span>@endif</td>
                <td class="px-4 py-3 text-sm"><x-ui.badge :variant="$row->status->badge()">{{ $row->status->label() }}</x-ui.badge>@if ($row->received_on)<span class="block text-xs text-ink-faint">{{ $row->received_on->format('d M') }}, {{ $row->shopAccount?->name ?? 'cash' }}</span>@endif</td>
                <td class="px-4 py-3 text-right text-sm">
                    @if ($headOffice && $row->status === \App\Enums\RemittanceStatus::Sent)<x-ui.button size="sm" wire:click="openReceive({{ $row->id }})">Count In</x-ui.button>@endif
                    @if ($row->status === \App\Enums\RemittanceStatus::Sent || ($headOffice && $row->status === \App\Enums\RemittanceStatus::Received))<x-ui.button size="sm" variant="ghost" wire:click="cancelRemittance({{ $row->id }})" confirm="Cancel {{ $row->number() }}? The cash is at {{ $row->branch?->name }} again." confirm-label="Cancel It">Cancel</x-ui.button>@endif
                </td>
            </tr>
        @endforeach
    </x-ui.table>
    <div class="mt-4">{{ $remittances->links() }}</div>
@endif

<x-ui.modal name="cash-send" max-width="lg">
    <form wire:submit="sendCash" class="space-y-4 p-6" data-cash-send>
        @php($ticked = $waiting->whereIn('id', array_map('intval', $sending)))
        <h2 class="text-lg font-bold text-ink">Send cash to head office</h2>
        <fieldset class="max-h-60 space-y-2 overflow-y-auto"><legend class="text-sm font-semibold text-ink">COD handed in at this branch</legend>
            @forelse ($waiting as $deposit)
                <label wire:key="send-{{ $deposit->id }}" class="flex items-center justify-between gap-2 text-sm text-ink"><span class="flex items-center gap-2"><input type="checkbox" wire:model.live="sending" value="{{ $deposit->id }}" class="rounded border-line-strong text-link focus:ring-link">{{ $deposit->number() }}, {{ $deposit->from() }}, {{ $deposit->deposit_date->format('d M') }}</span><span class="shrink-0 tabular-nums">Rs {{ number_format((float) $deposit->counted, 2) }}</span></label>
            @empty
                <p class="text-sm text-ink-muted">No COD is waiting here.</p>
            @endforelse
        </fieldset>
        <x-ui.error :messages="array_merge($errors->get('deposits'), $errors->get('branch'))" />
        <div class="grid gap-3 sm:grid-cols-2">
            <x-ui.field label="Other cash with it" name="other" for="sendOther" help="Walk-in payments, for example. Blank: none"><x-ui.input wire:model.live.debounce.400ms="otherCash" id="sendOther" type="number" min="0" step="0.01" /></x-ui.field>
            <x-ui.field label="Date" name="date" for="sendDate"><x-ui.input wire:model="date" id="sendDate" type="date" /></x-ui.field>
        </div>
        <x-ui.field label="Note" name="note" for="sendNote" help="Optional, like who carries it or a bank slip number"><x-ui.input wire:model="note" id="sendNote" /></x-ui.field>
        <p class="rounded-lg bg-surface-sunken px-3 py-2 text-sm text-ink">Sending <b class="tabular-nums" data-sending>Rs {{ number_format((float) $ticked->sum('counted') + (is_numeric($otherCash) ? (float) $otherCash : 0), 2) }}</b></p>
        <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cash-send' })">Back</x-ui.button><x-ui.button type="submit">Send</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="cash-receive" max-width="md">
    <form wire:submit="receiveCash" class="space-y-4 p-6" data-cash-receive>
        <h2 class="text-lg font-bold text-ink">Cash from {{ $remittance?->branch?->name }}</h2>
        <p class="rounded-lg bg-surface-sunken px-3 py-2 text-sm text-ink">They sent <b class="tabular-nums">Rs {{ number_format((float) $remittance?->sentAmount(), 2) }}</b></p>
        <div class="grid gap-3 sm:grid-cols-2">
            <x-ui.field label="Cash counted" name="counted" for="receiveCounted" help="Less than they sent goes back on their cash to explain"><x-ui.input wire:model="counted" id="receiveCounted" type="number" min="0" step="0.01" /></x-ui.field>
            <x-ui.field label="Goes into" name="paidFrom" for="receiveInto"><select wire:model="paidFrom" id="receiveInto" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link"><option value="cash">Cash in hand</option>@foreach ($officeAccounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></x-ui.field>
            <x-ui.field label="Date" name="date" for="receiveDate"><x-ui.input wire:model="date" id="receiveDate" type="date" /></x-ui.field>
        </div>
        <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cash-receive' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</x-ui.modal>
