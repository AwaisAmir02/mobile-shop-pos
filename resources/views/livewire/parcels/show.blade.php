<?php

use App\Actions\Consignments;
use App\Actions\Franchises;
use App\Actions\ParcelDeliveries;
use App\Enums\ConsignmentStatus;
use App\Enums\CourierTool;
use App\Livewire\Concerns\ChoosesPaymentSource;
use App\Livewire\Concerns\Toasts;
use App\Models\Consignment;
use App\Models\ShopAccount;
use App\Support\CourierNetwork;
use App\Support\ReceiverRisk;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** One parcel: where it is, everything that happened to it, and what it is charged. */
new #[Layout('layouts.app')] #[Title('Parcel')] class extends Component
{
    use ChoosesPaymentSource, Toasts;

    public Consignment $parcel;
    public string $reason = '';
    public string $note = '';
    public string $returnReason = '';
    public string $receivedBy = '';
    public string $undoReason = '';

    protected function attempt(\Closure $action, string $done, ?string $modal = null): void
    {
        $this->resetErrorBag();

        try {
            $this->parcel = $action($this->parcel);
        } catch (ValidationException $e) {
            // A pop-up shows its own field's message; anything else is a toast.
            if ($modal !== null && array_intersect(array_keys($e->errors()), ['note', 'reason', 'returnReason', 'received_by', 'undoReason', 'paidFrom']) !== []) {
                foreach ($e->errors() as $key => $messages) {
                    $this->addError($key === 'received_by' ? 'receivedBy' : $key, $messages[0]);
                }
            } else {
                $this->toastError(collect($e->errors())->flatten()->first());
            }

            return;
        }

        if ($modal !== null) {
            $this->dispatch('close-modal', name: $modal);
        }

        $this->reset('reason', 'note', 'returnReason', 'receivedBy', 'undoReason');
        $this->toastSuccess($done);
    }

    public function receive(): void
    {
        $this->attempt(fn ($parcel) => Consignments::receive($parcel, Auth::id()), 'At the office.');
    }

    public function cancelParcel(): void
    {
        $this->attempt(fn ($parcel) => Consignments::cancel($parcel, Auth::id(), $this->reason), 'Parcel cancelled.', 'parcel-cancel');
    }

    public function markLost(): void
    {
        $this->attempt(fn ($parcel) => Consignments::markLost($parcel, Auth::id(), $this->note), 'Marked as lost or damaged.', 'parcel-lost');
    }

    public function sendBack(): void
    {
        $this->attempt(fn ($parcel) => ParcelDeliveries::sendBack($parcel, $this->returnReason, Auth::id()), 'Going back to the shipper.', 'parcel-send-back');
    }

    public function handBack(): void
    {
        $this->attempt(fn ($parcel) => ParcelDeliveries::handBack($parcel, $this->receivedBy, Auth::id()), 'Handed back to the shipper.', 'parcel-hand-back');
    }

    public function collected(): void
    {
        $this->attempt(fn ($parcel) => ParcelDeliveries::collect($parcel, $this->receivedBy, $this->paidFromParts(), Auth::id()), 'Collected.', 'parcel-collected');
    }

    public function undo(): void
    {
        abort_unless(Auth::user()->hasAccessTo('parcel-dispatch'), 403);
        $this->attempt(fn ($parcel) => ParcelDeliveries::undo($parcel, $this->undoReason, Auth::id()), 'At the office again.', 'parcel-undo');
    }

    public function with(): array
    {
        $network = CourierNetwork::usedBy(Auth::user()->shop);

        $parcel = $this->parcel;

        return [
            'network' => $network,
            'franchise' => $network ? Franchises::runningAt($parcel->shop_id, $parcel->branchHoldingIt()) : null,
            'onTheRoad' => $network && ($parcel->courier_bag_id !== null || $parcel->courier_manifest_id !== null || $parcel->missing_since !== null),
            'canForward' => Auth::user()->hasAccessTo('parcel-dispatch') && Auth::user()->shop->usesTool(CourierTool::Forwarding),
            'accounts' => ShopAccount::query()->orderBy('name')->get(['id', 'name']),
            'events' => $parcel->events()->with('user')->get()->reverse(),
            'shipper' => $parcel->customer,
            'status' => $parcel->status,
            'canUndo' => Auth::user()->hasAccessTo('parcel-dispatch') && ParcelDeliveries::undoProblem($parcel) === null,
            // Only while it can still be stopped or called about; a reverse parcel's receiver is the shipper.
            'risk' => $parcel->is_reverse || $parcel->status->isFinal() ? null
                : ReceiverRisk::check($parcel->shop_id, $parcel->receiver_phone, $parcel->receiver_address, $parcel->city_name, $parcel->id),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('parcels.index') }}" back-label="Parcels" :subtitle="$parcel->receiver_name.', '.$parcel->city_name">{{ $parcel->tracking_number }}</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center gap-2" data-page-actions>
        <x-ui.badge :variant="$status->badge()" data-parcel-status>{{ $status->label() }}</x-ui.badge>
        @if ($parcel->is_reverse)<x-ui.badge variant="info" data-reverse-parcel>Reverse pickup: back to the shipper</x-ui.badge>@endif
        <span class="grow"></span>
        @if ($status !== ConsignmentStatus::Cancelled)
            <a href="{{ route('parcels.label', $parcel) }}" class="px-3 text-sm font-semibold text-link">Print Label</a>
        @endif
        @if ($parcel->missing_since)<x-ui.badge variant="danger">Missing</x-ui.badge>@endif
        @if (in_array($status, [ConsignmentStatus::Booked, ConsignmentStatus::PickedUp, ConsignmentStatus::Attempted], true) || ($onTheRoad && $parcel->courier_bag_id === null))
            <x-ui.button variant="secondary" wire:click="receive">Receive at Office</x-ui.button>
        @endif
        @if ($status === ConsignmentStatus::AtOffice && ! $onTheRoad)
            <x-ui.button variant="secondary" x-on:click="$dispatch('open-modal', { name: 'parcel-collected' })">Collected Here</x-ui.button>
        @endif
        @if (in_array($status, [ConsignmentStatus::Attempted, ConsignmentStatus::AtOffice], true) && ! $onTheRoad)
            <x-ui.button variant="secondary" x-on:click="$dispatch('open-modal', { name: 'parcel-send-back' })">Send Back to Shipper</x-ui.button>
        @endif
        @if ($canForward && ! $onTheRoad && $parcel->run_sheet_id === null && ($status->canGoOut() || $status === ConsignmentStatus::Forwarded))
            <a href="{{ route('parcel-forwards.index', ['tab' => $status === ConsignmentStatus::Forwarded ? 'with' : 'send', 'search' => $parcel->tracking_number]) }}" wire:navigate class="px-3 text-sm font-semibold text-link">{{ $status === ConsignmentStatus::Forwarded ? 'With '.$parcel->forwarded_to?->label() : 'Send with a Partner' }}</a>
        @endif
        @if ($status === ConsignmentStatus::Returning && $parcel->run_sheet_id === null && ! $onTheRoad)
            <x-ui.button variant="secondary" x-on:click="$dispatch('open-modal', { name: 'parcel-hand-back' })">Handed Back</x-ui.button>
        @endif
        @if ($canUndo)
            <x-ui.button variant="ghost" x-on:click="$dispatch('open-modal', { name: 'parcel-undo' })">Recorded by Mistake</x-ui.button>
        @endif
        @if ($parcel->isStillOurs())
            <a href="{{ route('parcels.edit', $parcel) }}" wire:navigate class="px-3 text-sm font-semibold text-link">Edit</a>
            <x-ui.button variant="ghost" x-on:click="$dispatch('open-modal', { name: 'parcel-cancel' })">Cancel Parcel</x-ui.button>
        @endif
        @if (! $status->isFinal() && $status !== ConsignmentStatus::OutForDelivery && $parcel->run_sheet_id === null && (! $onTheRoad || $parcel->missing_since))
            <x-ui.button variant="ghost" x-on:click="$dispatch('open-modal', { name: 'parcel-lost' })">Lost or Damaged</x-ui.button>
        @endif
    </div>

    <x-parcels.receiver-risk :risk="$risk" full class="mb-4" />

    @if (session('label_error'))<div class="mb-4 rounded-xl border border-danger/20 bg-danger-soft px-4 py-3 text-sm text-danger" role="alert">{{ session('label_error') }}</div>@endif

    <div class="grid gap-4 lg:grid-cols-3">
        <div class="space-y-4 lg:col-span-2">
            <x-ui.card title="Parcel">
                <dl class="grid gap-3 text-sm sm:grid-cols-2">
                    <div><dt class="text-xs text-ink-faint">To</dt><dd class="text-ink"><b>{{ $parcel->receiver_name }}</b><br>{{ $parcel->receiver_phone }}<br>{{ $parcel->receiver_address }}<br>{{ $parcel->city_name }}</dd></div>
                    <div><dt class="text-xs text-ink-faint">From</dt><dd class="text-ink">
                        @if ($shipper)<a href="{{ route('customers.show', $shipper) }}" wire:navigate class="font-semibold text-link">{{ $parcel->sender_name }}</a>@else<b>{{ $parcel->sender_name }}</b> (walk-in)@endif
                        <br>{{ $parcel->sender_phone }}</dd></div>
                    <div><dt class="text-xs text-ink-faint">COD to collect</dt><dd class="text-base font-bold tabular-nums text-ink">{{ (float) $parcel->cod_amount > 0 ? 'Rs '.number_format((float) $parcel->cod_amount, 2) : 'None' }}</dd></div>
                    <div><dt class="text-xs text-ink-faint">Weight and pieces</dt><dd class="text-ink">{{ $parcel->weightLabel() }}, {{ $parcel->pieces }} {{ $parcel->pieces === 1 ? 'piece' : 'pieces' }}{{ $parcel->charged_grams > $parcel->weight_grams ? ' · charged as '.Consignment::kilos($parcel->charged_grams).' by size' : '' }}</dd></div>
                    @if ($parcel->reference)<div><dt class="text-xs text-ink-faint">Order no.</dt><dd class="text-ink">{{ $parcel->reference }}</dd></div>@endif
                    @if ($parcel->contents)<div><dt class="text-xs text-ink-faint">Contents</dt><dd class="text-ink">{{ $parcel->contents }}</dd></div>@endif
                    @if ($parcel->special_instructions)<div class="sm:col-span-2"><dt class="text-xs text-ink-faint">Note for the rider</dt><dd class="text-ink">{{ $parcel->special_instructions }}</dd></div>@endif
                </dl>
            </x-ui.card>

            @if ($network)
                <x-ui.card title="Route" data-parcel-route>
                    <dl class="grid gap-3 text-sm sm:grid-cols-3">
                        <div><dt class="text-xs text-ink-faint">Booked at</dt><dd class="text-ink">{{ $parcel->branch?->name }}</dd></div>
                        <div><dt class="text-xs text-ink-faint">Now</dt><dd class="text-ink">@if ($status->isFinal() || $parcel->forwarded_to){{ $status->label() }}@elseif ($parcel->missing_since)Missing since {{ $parcel->missing_since->timezone('Asia/Karachi')->format('d M, g:i a') }}@elseif ($parcel->courier_manifest_id)On trip {{ $parcel->manifest?->number() }}@elseif (in_array($status, [ConsignmentStatus::Booked, ConsignmentStatus::PickedUp], true))Not scanned in yet@else{{ $parcel->branchHoldingIt() === $parcel->branch_id ? $parcel->branch?->name : $parcel->currentBranch?->name }}@endif @if ($parcel->bag)<span class="block text-xs text-ink-faint">in bag {{ $parcel->bag->number }}</span>@endif</dd></div>
                        <div><dt class="text-xs text-ink-faint">Delivered by</dt><dd class="text-ink">{{ $parcel->destinationBranch?->name ?? $parcel->branch?->name }}</dd></div>
                    </dl>
                </x-ui.card>
            @endif

            @if ($parcel->rider || $parcel->forwarded_to || $parcel->received_by || $parcel->otp_required)
                <x-ui.card title="Delivery" data-parcel-delivery>
                    <dl class="grid gap-3 text-sm sm:grid-cols-2">
                        @if ($parcel->rider)<div><dt class="text-xs text-ink-faint">{{ $parcel->run_sheet_id ? 'With' : 'Last carried by' }}</dt><dd class="text-ink">{{ $parcel->rider->name() }}</dd></div>@endif
                        @if ($parcel->forwarded_to)<div><dt class="text-xs text-ink-faint">Partner courier</dt><dd class="text-ink">{{ $parcel->forwarded_to->label() }}@if ($parcel->forward)<span class="block text-xs text-ink-faint">{{ $parcel->forward->tracking_number }}{{ $parcel->forward->courier_status ? ', '.$parcel->forward->courier_status : '' }}</span>@endif</dd></div>@endif
                        @if ($parcel->attempts)<div><dt class="text-xs text-ink-faint">Tries that failed</dt><dd class="text-ink">{{ $parcel->attempts }}</dd></div>@endif
                        @if ($parcel->received_by)<div><dt class="text-xs text-ink-faint">Taken by</dt><dd class="text-ink">{{ $parcel->received_by }}</dd></div>@endif
                        @if ($parcel->otp_required)<div><dt class="text-xs text-ink-faint">Receiver's code</dt><dd
                            class="text-ink">{{ $parcel->delivery_code ?? ($status === ConsignmentStatus::Delivered ? 'Used' : 'Made when it goes out') }}@if ($parcel->delivery_code)<span
                            class="block text-xs text-ink-faint">{{ $parcel->delivery_code_sent_at ? 'Sent to their phone' : 'Not sent: read it to the receiver on the phone' }}</span>@endif
                            @if ($parcel->code_replaces_photo)<span class="block text-xs text-ink-faint">The code is the proof: no photo needed.</span>@endif</dd></div>@endif
                    </dl>
                    @if ($parcel->delivery_photo_path)
                        <a href="{{ route('parcels.photo', $parcel) }}" target="_blank" class="mt-3 block"><img src="{{ route('parcels.photo', $parcel) }}" alt="Photo of the delivery" class="max-h-56 rounded-lg border border-line" loading="lazy"></a>
                        <p class="mt-1 text-xs text-ink-faint">Kept for {{ \App\Actions\ParcelDeliveries::PHOTO_MONTHS }} months, until {{ $parcel->delivered_at?->copy()->addMonthsNoOverflow(\App\Actions\ParcelDeliveries::PHOTO_MONTHS)->format('d M Y') }}.</p>
                    @elseif ($parcel->photo_removed_at)
                        <p class="mt-3 text-xs text-ink-faint">The photo was removed after {{ \App\Actions\ParcelDeliveries::PHOTO_MONTHS }} months.</p>
                    @endif
                </x-ui.card>
            @endif

            <x-ui.card title="History">
                <ol class="space-y-3 text-sm" data-parcel-history>
                    @foreach ($events as $event)
                        <li wire:key="event-{{ $event->id }}" class="border-l-2 border-line pl-3"><span class="font-semibold text-ink">{{ $event->status->label() }}</span>
                            @if ($event->note)<span class="text-ink-muted"> · {{ $event->note }}</span>@endif
                            <span class="block text-xs text-ink-faint">{{ $event->created_at->timezone('Asia/Karachi')->format('d M Y, g:i a') }}{{ $event->user ? ' · '.$event->user->name : '' }}</span></li>
                    @endforeach
                </ol>
            </x-ui.card>
        </div>

        <x-ui.card title="Charge" class="self-start">
            <dl class="space-y-1.5 text-sm" data-parcel-charge>
                <div class="flex justify-between"><dt class="text-ink-muted">Delivery</dt><dd class="tabular-nums text-ink">Rs {{ number_format((float) $parcel->delivery_charge, 2) }}</dd></div>
                @if ((float) $parcel->fuel_charge > 0)<div class="flex justify-between"><dt class="text-ink-muted">Fuel</dt><dd class="tabular-nums text-ink">Rs {{ number_format((float) $parcel->fuel_charge, 2) }}</dd></div>@endif
                @if ((float) $parcel->cod_fee > 0)<div class="flex justify-between"><dt class="text-ink-muted">COD fee</dt><dd class="tabular-nums text-ink">Rs {{ number_format((float) $parcel->cod_fee, 2) }}</dd></div>@endif
                @unless ($parcel->isWalkIn())<div class="flex justify-between"><dt class="text-ink-muted">If returned</dt><dd class="tabular-nums text-ink">Rs {{ number_format((float) $parcel->return_charge, 2) }}</dd></div>@endunless
                <div class="flex justify-between border-t border-line pt-1.5 font-bold"><dt class="text-ink">Charged</dt><dd class="tabular-nums text-ink">{{ $parcel->charged_amount !== null ? 'Rs '.number_format((float) $parcel->charged_amount, 2) : 'Not yet' }}</dd></div>
            </dl>
            @if ($status === ConsignmentStatus::Delivered && (float) $parcel->cod_amount > 0)
                <p class="mt-3 text-sm text-ink-muted" data-parcel-cod>Its COD: @if ($parcel->shipperPayout)paid to the shipper on {{ $parcel->shipperPayout->number() }}@elseif ($parcel->codDeposit)at your office, on {{ $parcel->codDeposit->number() }}@else still with {{ $parcel->collector() }}@endif</p>
            @endif
            @if ($parcel->sale_id)<p class="mt-3 text-sm"><a href="{{ route('sales.show', $parcel->sale_id) }}" wire:navigate class="font-semibold text-link">Open its bill</a></p>@endif
        </x-ui.card>
    </div>

    <x-ui.modal name="parcel-cancel" max-width="md">
        <form wire:submit="cancelParcel" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Cancel this parcel?</h2>
            @if ($parcel->sale_id)<p class="text-sm text-ink-muted">The sender's payment is cancelled too: give them their money back.</p>@endif
            <x-ui.field label="Why" name="reason" for="cancelReason" help="Optional"><x-ui.input wire:model="reason" id="cancelReason" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'parcel-cancel' })">Keep It</x-ui.button><x-ui.button type="submit" variant="danger">Cancel Parcel</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="parcel-send-back" max-width="md">
        <form wire:submit="sendBack" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Send it back to the shipper?</h2>
            <p class="text-sm text-ink-muted">Nobody tries to deliver it again. @unless ($parcel->isWalkIn())Rs {{ number_format((float) $parcel->return_charge, 2) }} is charged once they have it back.@endunless Give it to a rider on Run Sheets, or let them collect it.</p>
            <x-ui.field label="Why" name="returnReason" for="returnReason" help="Optional"><x-ui.input wire:model="returnReason" id="returnReason" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'parcel-send-back' })">Keep Trying</x-ui.button><x-ui.button type="submit">Send Back</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="parcel-collected" max-width="md">
        <form wire:submit="collected" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Collected at your office</h2>
            @if ((float) $parcel->cod_amount > 0)<p class="rounded-lg bg-surface-sunken px-3 py-2 text-sm text-ink">Take <b class="tabular-nums">Rs {{ number_format((float) $parcel->cod_amount, 2) }}</b> before you hand it over.</p>@endif
            <x-ui.field label="Who took it" name="receivedBy" for="collectedName"><x-ui.input wire:model="receivedBy" id="collectedName" /></x-ui.field>
            @if ((float) $parcel->cod_amount > 0)<x-ui.field label="Cash goes into" name="paidFrom" for="collectedInto" :help="$franchise ? $franchise->branch->name.' is a franchise: its COD goes into head office\'s account' : null"><select wire:model="paidFrom" id="collectedInto" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">@if ($franchise)<option value="">Choose…</option>@else<option value="cash">Cash in hand</option>@endif @foreach ($franchise ? CourierNetwork::officeAccounts($parcel->shop_id) : $accounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach</select></x-ui.field>@endif
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'parcel-collected' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="parcel-hand-back" max-width="md">
        <form wire:submit="handBack" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Handed back to the shipper</h2>
            <x-ui.field label="Who took it" name="receivedBy" for="handBackName"><x-ui.input wire:model="receivedBy" id="handBackName" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'parcel-hand-back' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="parcel-undo" max-width="md">
        <form wire:submit="undo" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Recorded by mistake?</h2>
            <p class="text-sm text-ink-muted">The parcel is at your office again and nothing is charged for it. The history keeps both.</p>
            <x-ui.field label="Why" name="undoReason" for="undoReason"><x-ui.input wire:model="undoReason" id="undoReason" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'parcel-undo' })">Back</x-ui.button><x-ui.button type="submit">Undo</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="parcel-lost" max-width="md">
        <form wire:submit="markLost" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Lost or damaged</h2>
            <p class="text-sm text-ink-muted">The shipper isn't charged and nothing is collected. If you pay them for it, record that under Expenses.</p>
            <x-ui.field label="What happened" name="note" for="lostNote"><x-ui.input wire:model="note" id="lostNote" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'parcel-lost' })">Back</x-ui.button><x-ui.button type="submit" variant="danger">Mark as Lost</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
