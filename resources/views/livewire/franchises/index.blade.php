<?php

use App\Actions\Franchises;
use App\Livewire\Concerns\Toasts;
use App\Models\Branch;
use App\Models\Franchise;
use App\Models\FranchiseEntry;
use App\Support\BatchExpiry;
use App\Support\CourierNetwork;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/** Franchises (Courier Network N2): branches run by their own owners, their terms, and what each is owed. A branch sees its own only. */
new #[Layout('layouts.app')] #[Title('Franchises')] class extends Component
{
    use Toasts;

    private const BLANK = ['branch_id' => '', 'owner_name' => '', 'owner_phone' => '', 'owner_cnic' => '', 'booking_percent' => '', 'delivery_percent' => '', 'delivery_fee' => '', 'payout_details' => '', 'started_on' => ''];

    /** @var array<string, string> */
    public array $form = self::BLANK;

    public ?int $editingId = null;

    public function edit(?int $id = null): void
    {
        $franchise = $id === null ? null : Franchise::findOrFail($id);
        $this->editingId = $franchise?->id;
        $this->form = $franchise === null ? ['started_on' => BatchExpiry::today()] + self::BLANK : [
            'started_on' => $franchise->started_on->toDateString(), 'branch_id' => (string) $franchise->branch_id,
            ...collect(['booking_percent', 'delivery_percent', 'delivery_fee'])->mapWithKeys(fn ($key) => [$key => (string) (0 + (float) $franchise->$key)]),
            ...collect(['owner_name', 'owner_phone', 'owner_cnic', 'payout_details'])->mapWithKeys(fn ($key) => [$key => (string) $franchise->$key]),
        ];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'franchise-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $branchId = $this->editingId !== null ? Franchise::findOrFail($this->editingId)->branch_id : (int) $this->form['branch_id'];
        $branch = Branch::query()->find($branchId);

        if ($branch === null) {
            $this->addError('form.branch_id', 'Choose the branch.');

            return;
        }

        try {
            Franchises::save($branch, $this->form);
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError('form.'.$key, $messages[0]);
            }

            return;
        }

        $this->dispatch('close-modal', name: 'franchise-form');
        $this->toastSuccess('Saved. Parcels delivered from now on use these terms.');
    }

    public function with(): array
    {
        $franchises = Franchise::query()->with('branch')->orderByRaw('ended_on IS NOT NULL')->orderBy('id')->get();

        return [
            'franchises' => $franchises,
            'balances' => FranchiseEntry::query()->whereIn('franchise_id', $franchises->pluck('id'))->whereNull('cancelled_at')->selectRaw('franchise_id, SUM(amount) as owed')->groupBy('franchise_id')->pluck('owed', 'franchise_id'),
            'headOffice' => CourierNetwork::atHeadOffice(Auth::user()->shop_id),
            'branches' => Branch::query()->active()->where('is_main', false)->whereNotIn('id', $franchises->filter(fn ($franchise) => ! $franchise->hasEnded())->pluck('branch_id'))->ordered()->get(['id', 'name']),
        ];
    }
}; ?>

@php($inputSelect = 'block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link')
<div>
    <x-slot name="header">
        <x-ui.page-header :subtitle="$headOffice ? 'Branches run by their own owners, and what you owe each' : 'Your terms, and what you are owed'">Franchises</x-ui.page-header>
    </x-slot>

    @if ($headOffice)
        <div class="mb-4 flex flex-wrap items-center justify-between gap-3" data-page-actions>
            <p class="max-w-xl text-sm text-ink-muted">COD always goes to your accounts, never to a franchise's cash. Their share is worked out as parcels are delivered, and you pay it from here.</p>
            <x-ui.button wire:click="edit">Add Franchise</x-ui.button>
        </div>
    @endif

    @if ($franchises->isEmpty())
        <x-ui.empty-state title="No franchises" :description="$headOffice ? 'A branch is your own until you add its owner and terms here. Make the branch first, under Branches.' : 'This branch isn\'t a franchise.'" />
    @else
        <x-ui.table :headers="['Branch', 'Terms', 'Owed to them', '']" data-franchises>
            @foreach ($franchises as $franchise)
                @php($owed = round((float) ($balances[$franchise->id] ?? 0), 2))
                <tr wire:key="franchise-{{ $franchise->id }}">
                    <td class="px-4 py-3 text-sm"><a href="{{ route('franchises.show', $franchise) }}" wire:navigate class="font-semibold text-link">{{ $franchise->branch->name }}</a><span class="block text-xs text-ink-faint">{{ $franchise->owner_name }}{{ $franchise->owner_phone ? ' · '.$franchise->owner_phone : '' }}</span></td>
                    <td class="px-4 py-3 text-sm text-ink">{{ $franchise->termsLabel() }}@if ($franchise->ended_on)<span class="block text-xs text-ink-faint">{{ $franchise->hasEnded() ? 'Ended' : 'Ends' }} {{ $franchise->ended_on->format('d M Y') }}</span>@endif</td>
                    <td class="px-4 py-3 text-sm font-semibold tabular-nums text-ink">{{ $owed < 0 ? '− ' : '' }}Rs {{ number_format(abs($owed), 2) }}</td>
                    <td class="px-4 py-3 text-right text-sm">@if ($headOffice)<x-ui.button size="sm" variant="ghost" wire:click="edit({{ $franchise->id }})">{{ $franchise->hasEnded() ? 'Start Again' : 'Edit' }}</x-ui.button>@endif</td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    @if ($headOffice)
        <x-ui.modal name="franchise-form" max-width="lg">
            <form wire:submit="save" class="space-y-4 p-6" data-franchise-form>
                <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Franchise terms' : 'New franchise' }}</h2>
                <div class="grid gap-3 sm:grid-cols-2">
                    @unless ($editingId)
                        <x-ui.field label="Branch" name="form.branch_id" for="frBranch"><select wire:model="form.branch_id" id="frBranch" class="{{ $inputSelect }}"><option value="">Choose…</option>@foreach ($branches as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select></x-ui.field>
                    @endunless
                    <x-ui.field label="Owner" name="form.owner_name" for="frOwner"><x-ui.input wire:model="form.owner_name" id="frOwner" /></x-ui.field>
                    <x-ui.field label="Phone" name="form.owner_phone" for="frPhone" help="Optional"><x-ui.input wire:model="form.owner_phone" id="frPhone" /></x-ui.field>
                    <x-ui.field label="CNIC" name="form.owner_cnic" for="frCnic" help="Optional"><x-ui.input wire:model="form.owner_cnic" id="frCnic" /></x-ui.field>
                    <x-ui.field label="Booking share %" name="form.booking_percent" for="frBooking" help="Of delivery + fuel, not the COD fee, for a parcel they book"><x-ui.input wire:model="form.booking_percent" id="frBooking" type="number" min="0" max="100" step="0.01" /></x-ui.field>
                    <x-ui.field label="Delivery share %" name="form.delivery_percent" for="frDelivery" help="Of delivery + fuel, not the COD fee, for a parcel they deliver"><x-ui.input wire:model="form.delivery_percent" id="frDelivery" type="number" min="0" max="100" step="0.01" /></x-ui.field>
                    <x-ui.field label="Plus Rs per delivery" name="form.delivery_fee" for="frFee" help="Optional, on top of the %"><x-ui.input wire:model="form.delivery_fee" id="frFee" type="number" min="0" step="0.01" /></x-ui.field>
                    <x-ui.field label="From" name="form.started_on" for="frFrom" help="Parcels booked or delivered before this earn nothing"><x-ui.input wire:model="form.started_on" id="frFrom" type="date" /></x-ui.field>
                </div>
                <x-ui.field label="Where you pay them" name="form.payout_details" for="frInto" help="Optional: their bank or wallet account"><x-ui.input wire:model="form.payout_details" id="frInto" /></x-ui.field>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'franchise-form' })">Back</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
