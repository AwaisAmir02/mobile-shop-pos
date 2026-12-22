@props(['property' => null, 'label' => 'Customer\'s signature'])

{{-- A signature drawn with a finger or the mouse (Alpine signaturePad, resources/js/app.js).
     A parent hears each change as a 'signed' event; property keeps it on the Livewire component. --}}
<div x-data="signaturePad(@js($property))" {{ $attributes->class('space-y-1') }} data-signature-pad>
    <div class="flex items-center justify-between gap-3">
        <span class="text-sm font-semibold text-ink">{{ $label }}</span>
        <button type="button" x-on:click="clear()" x-show="value !== ''" class="text-sm font-semibold text-link">Clear</button>
    </div>
    <canvas x-ref="canvas" wire:ignore class="block h-36 w-full touch-none rounded-lg border border-dashed border-line-strong bg-surface"
        x-on:pointerdown.prevent="start($event)" x-on:pointermove.prevent="move($event)"
        x-on:pointerup="end()" x-on:pointercancel="end()" x-on:pointerleave="end()"
        aria-label="{{ $label }}: sign in this box"></canvas>
    <p class="text-xs text-ink-faint" x-show="value === ''">Sign inside the box.</p>
</div>
