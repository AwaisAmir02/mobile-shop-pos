@props(['available', 'minimum', 'used', 'value', 'usePoints' => false])

{{-- The customer's loyalty points paying part of the bill (RedeemsLoyaltyPoints). --}}
<div class="rounded-xl border border-line p-3" data-loyalty-panel>
    @if ($available < $minimum)
        <p class="text-sm text-ink-muted">
            <span class="font-semibold text-ink">{{ number_format($available) }} loyalty points</span>
            · {{ number_format($minimum - $available) }} more before they can be used
        </p>
    @else
        <x-ui.checkbox wire:model.live="usePoints">
            <span class="font-semibold text-ink">Use loyalty points</span> · {{ number_format($available) }} available
        </x-ui.checkbox>
        @if ($usePoints)
            <x-ui.field label="Points to use" name="loyaltyPoints" for="pointsToUse" class="mt-2"
                :help="'Blank uses as many as the bill takes. '.number_format($used).' points = Rs '.number_format($value, 2)">
                <x-ui.input wire:model.live.debounce.400ms="pointsToUse" id="pointsToUse" type="number" min="{{ $minimum }}" step="1" max="{{ $available }}" />
            </x-ui.field>
        @endif
    @endif
</div>
