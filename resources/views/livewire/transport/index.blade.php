<?php

use App\Actions\TransportRoutes;
use App\Livewire\Concerns\Toasts;
use App\Models\Student;
use App\Models\TransportRoute;
use App\Support\ClassScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Transport (Education group P2): the school's van and bus routes, each with
 * its monthly fee, and who rides each. A rider is billed the route's fee on
 * the family's voucher under the Transport fee head (TransportRoutes); a
 * student is put on a route from their own page. The riders list shows the
 * pickup stop and, for the driver's sheet, the home address: staff only.
 */
new #[Layout('layouts.app')] #[Title('Transport')] class extends Component
{
    use Toasts;

    #[Url(as: 'route', except: '')]
    public string $selected = '';

    public ?int $editingId = null;
    public string $name = '';
    public string $fee = '';
    public string $vehicle = '';
    public string $driverName = '';
    public string $driverPhone = '';
    public string $stops = '';
    public bool $active = true;

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    protected function guardManage(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);
    }

    public function openRoute(?int $id = null): void
    {
        $this->guardManage();
        $transportRoute = $id ? TransportRoute::findOrFail($id) : null;
        $this->editingId = $transportRoute?->id;
        $this->name = $transportRoute?->name ?? '';
        $this->fee = $transportRoute ? (string) (0 + $transportRoute->monthly_fee) : '';
        $this->vehicle = (string) $transportRoute?->vehicle;
        $this->driverName = (string) $transportRoute?->driver_name;
        $this->driverPhone = (string) $transportRoute?->driver_phone;
        $this->stops = (string) $transportRoute?->stops;
        $this->active = $transportRoute?->is_active ?? true;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'route-form');
    }

    public function saveRoute(): void
    {
        $this->guardManage();

        try {
            $saved = TransportRoutes::save(Auth::user()->shop_id, [
                'name' => $this->name, 'monthly_fee' => $this->fee, 'vehicle' => $this->vehicle, 'driver_name' => $this->driverName,
                'driver_phone' => $this->driverPhone, 'stops' => $this->stops, 'is_active' => $this->active,
            ], $this->editingId ? TransportRoute::findOrFail($this->editingId) : null);
        } catch (ValidationException $e) {
            $map = ['monthly_fee' => 'fee', 'driver_name' => 'driverName', 'driver_phone' => 'driverPhone'];
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$map[$k] ?? $k => $m])->all());

            return;
        }

        $this->selected = (string) $saved->id;
        $this->dispatch('close-modal', name: 'route-form');
        $this->toastSuccess('Route saved. A new fee applies from the next vouchers.');
    }

    public function removeRoute(int $id): void
    {
        $this->guardManage();

        try {
            TransportRoutes::remove(TransportRoute::findOrFail($id));
            $this->selected = '';
            $this->toastSuccess('Route removed.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        $routes = TransportRoute::query()->withCount('students')->orderByDesc('is_active')->orderBy('name')->get();
        $current = $routes->firstWhere('id', (int) $this->selected) ?? $routes->first();

        return [
            'routes' => $routes,
            'current' => $current,
            'riders' => $current ? ClassScope::apply(Student::query()->with(['section.schoolClass', 'family']), Auth::user())->where('transport_route_id', $current->id)->where('status', \App\Enums\StudentStatus::Active->value)->orderBy('transport_stop')->orderBy('name')->get() : collect(),
            'limited' => ClassScope::limited(Auth::user()),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Van and bus routes, their monthly fee, and who rides each">Transport</x-ui.page-header>
    </x-slot>

    @unless ($limited)
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            <x-ui.button wire:click="openRoute" data-add-route>Add Route</x-ui.button>
        </div>
    @endunless

    @if ($routes->isEmpty())
        <x-ui.empty-state title="No routes yet" description="Add a route with its monthly fee, then put students on it from their own page (Students → a student → Transport)." />
    @else
        <div class="grid gap-4 lg:grid-cols-3">
            <x-ui.card :padding="false">
                <ul class="divide-y divide-line text-sm" data-routes>
                    @foreach ($routes as $r)
                        <li wire:key="route-{{ $r->id }}">
                            <button type="button" wire:click="$set('selected', '{{ $r->id }}')" @class(['block w-full px-5 py-2.5 text-left', 'bg-surface-sunken/70' => $current?->id === $r->id])>
                                <span class="font-semibold {{ $r->is_active ? 'text-ink' : 'text-ink-faint line-through' }}">{{ $r->name }}</span>
                                <span class="block text-xs text-ink-faint">Rs {{ number_format((float) $r->monthly_fee, 0) }} a month · {{ $r->students_count }} {{ str('rider')->plural($r->students_count) }}</span>
                            </button>
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>

            @if ($current)
                <div class="space-y-3 lg:col-span-2">
                    <x-ui.card>
                        <div class="flex flex-wrap items-center justify-between gap-2">
                            <h2 class="text-base font-bold text-ink">{{ $current->name }}</h2>
                            @unless ($limited)
                                <span class="flex gap-1">
                                    <x-ui.button size="sm" variant="ghost" wire:click="openRoute({{ $current->id }})">Edit</x-ui.button>
                                    @if ($current->students_count === 0)
                                        <x-ui.button size="sm" variant="ghost" wire:click="removeRoute({{ $current->id }})" wire:confirm="Remove {{ $current->name }}?">Remove</x-ui.button>
                                    @endif
                                </span>
                            @endunless
                        </div>
                        <p class="mt-1 text-sm text-ink-muted">{{ collect([$current->vehicle, $current->driver_name, $current->driver_phone])->filter()->implode(' · ') ?: 'No vehicle or driver yet.' }}</p>
                        @if ($current->stops)
                            <p class="mt-1 whitespace-pre-line text-xs text-ink-faint">{{ $current->stops }}</p>
                        @endif
                    </x-ui.card>
                    @if ($riders->isEmpty())
                        <x-ui.empty-state title="No riders" description="Put a student on this route from their own page." />
                    @else
                        <x-ui.table :headers="['Student', 'Class', 'Stop', 'Parent']" data-riders>
                            @foreach ($riders as $student)
                                <tr wire:key="rider-{{ $student->id }}">
                                    <td class="px-4 py-2.5 text-sm"><a href="{{ route('students.show', $student) }}" class="font-semibold text-link hover:underline" wire:navigate>{{ $student->name }}</a>
                                        @if ($student->home_address)
                                            <span class="block text-xs text-ink-faint">{{ $student->home_address }}</span>
                                        @endif
                                    </td>
                                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $student->classLabel() }}</td>
                                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $student->transport_stop ?: '—' }}</td>
                                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $student->family?->phone }}</td>
                                </tr>
                            @endforeach
                        </x-ui.table>
                    @endif
                </div>
            @endif
        </div>
    @endif

    <x-ui.modal name="route-form" max-width="lg">
        <form wire:submit="saveRoute" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit route' : 'Add a route' }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Route name" name="name" for="routeName"><x-ui.input wire:model="name" id="routeName" placeholder="Route 1 · Gulberg" /></x-ui.field>
                <x-ui.field label="Monthly fee (Rs)" name="fee" for="routeFee"><x-ui.input wire:model="fee" id="routeFee" type="number" min="0" step="1" /></x-ui.field>
                <x-ui.field label="Vehicle" name="vehicle" for="routeVehicle" help="Optional"><x-ui.input wire:model="vehicle" id="routeVehicle" placeholder="Hiace LEA-1234" /></x-ui.field>
                <x-ui.field label="Driver" name="driverName" for="routeDriver" help="Optional"><x-ui.input wire:model="driverName" id="routeDriver" /></x-ui.field>
                <x-ui.field label="Driver's mobile" name="driverPhone" for="routeDriverPhone" help="Optional"><x-ui.input wire:model="driverPhone" id="routeDriverPhone" inputmode="tel" /></x-ui.field>
            </div>
            <x-ui.field label="Stops" name="stops" for="routeStops" help="Optional, one per line"><textarea wire:model="stops" id="routeStops" rows="3" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            @if ($editingId)
                <x-ui.checkbox wire:model="active" value="1" label="Running (off: no transport fee is billed on it)" />
            @endif
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'route-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
