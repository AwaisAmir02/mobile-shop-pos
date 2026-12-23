{{-- The floor plan's drawing area: tables sit on it by floor_x / floor_y (App\Actions\FloorPlan). Scrolls sideways on a phone. --}}
<div class="overflow-x-auto rounded-2xl border border-line bg-surface-sunken" data-floor-canvas>
    <div {{ $attributes->merge(['class' => 'relative aspect-[16/10] w-full min-w-[640px]']) }}
        style="background-image: radial-gradient(rgb(148 163 184 / 0.35) 1px, transparent 1px); background-size: 2.5% 4%;">
        {{ $slot }}
    </div>
</div>
