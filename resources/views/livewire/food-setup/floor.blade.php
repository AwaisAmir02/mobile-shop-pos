<?php

use App\Actions\FloorPlan;
use App\Livewire\Concerns\Toasts;
use App\Models\DiningTable;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * The floor plan editor: drag each table to where it stands in the
 * restaurant (or move it with the arrow keys). Position only; a table's name,
 * area and seats are edited on Food Setup. Each area gets its own plan, and
 * Food Orders draws the same plan with each table's live status.
 */
new #[Layout('layouts.app')] #[Title('Floor Plan')] class extends Component
{
    use Toasts;

    #[Url]
    public string $area = '';

    public function place(int $id, mixed $x, mixed $y): void
    {
        if (! is_numeric($x) || ! is_numeric($y)) {
            return;
        }

        FloorPlan::place($this->table($id), (float) $x, (float) $y);
    }

    public function putOnPlan(int $id): void
    {
        FloorPlan::placeAtFreeSpot($this->table($id));
    }

    public function takeOff(int $id): void
    {
        $table = FloorPlan::unplace($this->table($id));
        $this->toastSuccess($table->name.' is off the plan.');
    }

    private function table(int $id): DiningTable
    {
        return DiningTable::query()->where('is_active', true)->findOrFail($id);
    }

    public function with(): array
    {
        $tables = DiningTable::query()->where('is_active', true)->orderBy('area')->orderBy('sort_order')->orderBy('name')->get();
        $areas = FloorPlan::byArea($tables);
        $current = $areas->has($this->area) ? $this->area : (string) $areas->keys()->first();
        $inArea = $areas->get($current, collect());

        return [
            'areas' => $areas->keys(),
            'current' => $current,
            'placed' => $inArea->filter->isPlaced()->values(),
            'unplaced' => $inArea->reject->isPlaced()->values(),
            'step' => FloorPlan::STEP,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Drag each table to where it stands. Food Orders shows the same plan with who is sitting where.">Floor Plan</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <a href="{{ route('food-setup.index') }}" wire:navigate class="text-sm font-semibold text-link hover:underline">Back to Food Setup</a>
        <a href="{{ route('food-orders.index') }}" wire:navigate class="text-sm font-semibold text-link hover:underline">See it on Food Orders</a>
    </div>

    @if ($areas->isEmpty())
        <x-ui.empty-state title="No tables yet" description="Add your tables on Food Setup first, then come back to place them." />
    @else
        @if ($areas->count() > 1)
            <div class="mb-3 flex flex-wrap gap-1" data-floor-areas>
                @foreach ($areas as $name)
                    <button type="button" wire:click="$set('area', @js($name))" wire:key="area-{{ $name }}"
                        @class([
                            'rounded-lg px-3 py-1.5 text-sm font-semibold',
                            'bg-primary-soft text-on-primary-soft' => $name === $current,
                            'text-ink-muted hover:text-ink' => $name !== $current,
                        ])>{{ $name }}</button>
                @endforeach
            </div>
        @endif

        <div x-data="{
                drag: null,
                spot(e) {
                    const box = this.$refs.plan.getBoundingClientRect();
                    const snap = (v) => Math.min(95, Math.max(5, Math.round(v / {{ $step }}) * {{ $step }}));
                    return { x: snap((e.clientX - box.left) / box.width * 100), y: snap((e.clientY - box.top) / box.height * 100) };
                },
                start(e, id) {
                    e.currentTarget.setPointerCapture(e.pointerId);
                    this.drag = { id, el: e.currentTarget, moved: false };
                },
                move(e) {
                    if (! this.drag) return;
                    const at = this.spot(e);
                    Object.assign(this.drag, at, { moved: true });
                    this.drag.el.style.left = at.x + '%';
                    this.drag.el.style.top = at.y + '%';
                },
                end() {
                    const done = this.drag;
                    this.drag = null;
                    if (done && done.moved) $wire.place(done.id, done.x, done.y);
                },
            }">
            <x-food.floor-canvas x-ref="plan" data-floor-editor>
                @foreach ($placed as $table)
                    <div wire:key="placed-{{ $table->id }}" data-placed="{{ $table->id }}" tabindex="0" role="button"
                        aria-label="{{ $table->name }}: drag, or use the arrow keys, to move it"
                        style="left: {{ $table->floor_x }}%; top: {{ $table->floor_y }}%;"
                        x-on:pointerdown="start($event, {{ $table->id }})" x-on:pointermove="move($event)"
                        x-on:pointerup="end()" x-on:pointercancel="end()"
                        x-on:keydown.arrow-left.prevent="$wire.place({{ $table->id }}, {{ $table->floor_x - $step }}, {{ $table->floor_y }})"
                        x-on:keydown.arrow-right.prevent="$wire.place({{ $table->id }}, {{ $table->floor_x + $step }}, {{ $table->floor_y }})"
                        x-on:keydown.arrow-up.prevent="$wire.place({{ $table->id }}, {{ $table->floor_x }}, {{ $table->floor_y - $step }})"
                        x-on:keydown.arrow-down.prevent="$wire.place({{ $table->id }}, {{ $table->floor_x }}, {{ $table->floor_y + $step }})"
                        class="absolute w-28 -translate-x-1/2 -translate-y-1/2 cursor-grab touch-none select-none rounded-2xl border border-line-strong
                            bg-surface px-3 py-2 shadow-soft focus:outline-none focus:ring-2 focus:ring-link active:cursor-grabbing">
                        <span class="block text-base font-bold text-ink">{{ $table->name }}</span>
                        <span class="flex items-center justify-between text-xs text-ink-faint">
                            <span>{{ $table->seats ? $table->seats.' seats' : 'Table' }}</span>
                            <button type="button" x-on:pointerdown.stop wire:click="takeOff({{ $table->id }})" class="font-semibold text-link" data-take-off="{{ $table->id }}">Take off</button>
                        </span>
                    </div>
                @endforeach
                @if ($placed->isEmpty())
                    <p class="absolute inset-0 flex items-center justify-center text-sm text-ink-faint">Put a table on the plan from the list below, then drag it into place.</p>
                @endif
            </x-food.floor-canvas>
        </div>

        <section class="mt-4" data-floor-tray>
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">Not on the plan</h2>
            @if ($unplaced->isEmpty())
                <p class="text-sm text-ink-faint">Every table in {{ $current }} is on the plan.</p>
            @else
                <div class="flex flex-wrap gap-2">
                    @foreach ($unplaced as $table)
                        <x-ui.button size="sm" variant="secondary" wire:click="putOnPlan({{ $table->id }})" wire:key="tray-{{ $table->id }}" data-put-on="{{ $table->id }}">
                            Put {{ $table->name }} on the plan
                        </x-ui.button>
                    @endforeach
                </div>
            @endif
        </section>
    @endif
</div>
