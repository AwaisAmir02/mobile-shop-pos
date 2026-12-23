@props(['editing', 'usesRoutes', 'routes', 'staff', 'admitting', 'classes'])
@use('App\Enums\EnquirySource')

{{-- The new / edit enquiry dialog on Enquiries (enquiries.index): its fields are that screen's properties. --}}
<x-ui.modal name="enquiry-form" max-width="2xl">
    <form wire:submit="save" class="space-y-4 p-6" data-enquiry-form>
        <h2 class="text-lg font-bold text-ink">{{ $editing ? 'Edit enquiry' : 'New enquiry' }}</h2>
        <div class="grid gap-3 sm:grid-cols-2">
            <x-ui.field :label="$admitting ? 'Parent\'s name' : 'Name'" name="name" for="enqName"><x-ui.input wire:model="name" id="enqName" /></x-ui.field>
            <x-ui.field label="Phone" name="phone" for="enqPhone"><x-ui.input wire:model="phone" id="enqPhone" type="tel" /></x-ui.field>
            @unless ($admitting)
                <x-ui.field label="Business" name="businessName" for="enqBusiness" help="Optional: their shop or company"><x-ui.input wire:model="businessName" id="enqBusiness" /></x-ui.field>
            @endunless
            <x-ui.field label="How they reached you" name="source" for="enqSource">
                <select wire:model="source" id="enqSource" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    @foreach (EnquirySource::cases() as $case)
                        <option value="{{ $case->value }}">{{ $case->label() }}</option>
                    @endforeach
                </select>
            </x-ui.field>
        </div>
        <x-ui.field label="What about" name="interest" for="enqInterest" help="Optional: what they asked for"><x-ui.input wire:model="interest" id="enqInterest" /></x-ui.field>
        @if ($admitting)
            <x-education.admission-fields :classes="$classes" />
        @endif
        <div class="grid gap-3 sm:grid-cols-3">
            @if ($usesRoutes)
                <x-ui.field label="Route" name="routeId" for="enqRoute" help="Optional: the beat they're on">
                    <select wire:model="routeId" id="enqRoute" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">None</option>
                        @foreach ($routes as $route)
                            <option value="{{ $route->id }}">{{ $route->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            @endif
            <x-ui.field label="Follow-up by" name="assignedTo" for="enqAssigned">
                <select wire:model="assignedTo" id="enqAssigned" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Anyone</option>
                    @foreach ($staff as $member)
                        <option value="{{ $member->id }}">{{ $member->name }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <x-ui.field label="Follow up on" name="nextFollowUpOn" for="enqNext" help="Optional"><x-ui.input wire:model="nextFollowUpOn" id="enqNext" type="date" /></x-ui.field>
        </div>
        <x-ui.field label="Note" name="note" for="enqNote" help="Optional"><textarea wire:model="note" id="enqNote" rows="2"
            class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
        <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary"
            x-on:click="$dispatch('close-modal', { name: 'enquiry-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</x-ui.modal>
