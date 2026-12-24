{{-- Staff leave: requests, those waiting for a decision first. --}}
@if ($requests->isEmpty())
    <x-ui.empty-state title="No leave asked for yet" description="Record leave for someone here; staff with a login ask under My leave." />
@else
    <x-ui.table :headers="['Staff', 'Leave', 'Days', 'Status', '']" stack data-leave-requests>
        @foreach ($requests as $r)
            <x-ui.table-row wire:key="lr-{{ $r->id }}">
                <x-ui.table-cell label="Staff" primary>
                    <span class="font-semibold">{{ $r->employee?->name }}</span>
                    @if ($r->reason)
                        <span class="block text-xs text-ink-faint">{{ $r->reason }}</span>
                    @endif
                </x-ui.table-cell>
                <x-ui.table-cell label="Leave">
                    {{ $r->type?->name }}{{ $r->type && ! $r->type->is_paid ? ' (unpaid)' : '' }}
                    <span class="block text-xs text-ink-faint">
                        {{ $r->from_date->format('d M') }}{{ $r->to_date->ne($r->from_date) ? ' to '.$r->to_date->format('d M') : '' }} {{ $r->to_date->format('Y') }}
                    </span>
                </x-ui.table-cell>
                <x-ui.table-cell label="Days">{{ App\Actions\Leaves::days((float) $r->days) }}</x-ui.table-cell>
                <x-ui.table-cell label="Status">
                    <x-ui.badge :variant="$r->status->badge()">{{ $r->status->label() }}</x-ui.badge>
                    @if ($r->decider)
                        <span class="block text-xs text-ink-faint">by {{ $r->decider->name }}{{ $r->decision_note ? ': '.$r->decision_note : '' }}</span>
                    @endif
                </x-ui.table-cell>
                <x-ui.table-cell label="" actions>
                    @if ($r->status === App\Enums\LeaveStatus::Pending)
                        <x-ui.button size="sm" wire:click="approve({{ $r->id }})" data-approve-leave>Approve</x-ui.button>
                        <x-ui.button size="sm" variant="secondary" wire:click="openReject({{ $r->id }})" data-reject-leave>Reject</x-ui.button>
                    @elseif ($r->status === App\Enums\LeaveStatus::Approved && $r->from_date->toDateString() > now(App\Support\DoseSchedule::TIMEZONE)->toDateString())
                        <x-ui.button size="sm" variant="ghost" wire:click="cancelLeave({{ $r->id }})" confirm="Call off this leave?" confirm-label="Call off">Call off</x-ui.button>
                    @endif
                </x-ui.table-cell>
            </x-ui.table-row>
        @endforeach
    </x-ui.table>
    <div class="mt-3">{{ $requests->links() }}</div>
@endif
