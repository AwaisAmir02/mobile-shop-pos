{{-- The member's current workout plan, with earlier ones on request. --}}
<x-ui.card title="Workout Plan" data-workout-plan
    :description="$current ? 'From '.$current->starts_on->format('d M Y').($current->trainer ? ', trainer '.$current->trainer->name : '') : 'What their trainer wants them to do'">
    @if ($current)
        <h3 class="font-semibold text-ink">{{ $current->title }}</h3>
        <p class="mt-2 text-sm whitespace-pre-line text-ink" data-current-workout>{{ $current->workout }}</p>
        @if ($current->diet)
            <h4 class="mt-3 text-xs font-semibold tracking-wide text-ink-faint uppercase">Diet</h4>
            <p class="mt-1 text-sm whitespace-pre-line text-ink">{{ $current->diet }}</p>
        @endif
        <div class="mt-3 flex flex-wrap gap-2">
            <x-ui.button size="sm" variant="secondary" href="{{ $shareUrl }}" target="_blank" rel="noopener" data-share-plan>Send on WhatsApp</x-ui.button>
            <x-ui.button size="sm" variant="ghost" wire:click="editPlan({{ $current->id }})">Edit</x-ui.button>
            <x-ui.button size="sm" variant="ghost" wire:click="editPlan({{ $current->id }}, true)" data-new-plan-from>New plan from this</x-ui.button>
        </div>
    @else
        <p class="text-sm text-ink-muted">No plan yet. Write their routine and diet here, then send it to them on WhatsApp.</p>
    @endif
    <x-ui.button size="sm" variant="secondary" class="mt-3" wire:click="editPlan" data-add-plan>New Plan</x-ui.button>

    @if ($olderPlans->isNotEmpty())
        <div class="mt-4 border-t border-line pt-3">
            <button type="button" wire:click="$toggle('showOlderPlans')" class="text-sm font-semibold text-link" data-older-plans>
                {{ $showOlderPlans ? 'Hide' : 'Show' }} other plans ({{ $olderPlans->count() }})
            </button>
            @if ($showOlderPlans)
                <ul class="mt-2 divide-y divide-line text-sm">
                    @foreach ($olderPlans as $old)
                        <li wire:key="wp-{{ $old->id }}" class="flex items-start justify-between gap-3 py-2">
                            <span class="min-w-0"><span class="font-semibold text-ink">{{ $old->title }}</span>
                                <span class="block text-xs text-ink-faint">{{ $old->starts_on->isFuture() ? 'Starts' : 'From' }} {{ $old->starts_on->format('d M Y') }}{{
                                    $old->trainer ? ', '.$old->trainer->name : '' }}</span></span>
                            <span class="flex shrink-0 gap-1">
                                <x-ui.button size="sm" variant="ghost" wire:click="editPlan({{ $old->id }})">Edit</x-ui.button>
                                <x-ui.button size="sm" variant="ghost" wire:click="deletePlan({{ $old->id }})" wire:confirm="Remove this plan?">Remove</x-ui.button>
                            </span>
                        </li>
                    @endforeach
                </ul>
            @endif
        </div>
    @endif
</x-ui.card>
