<?php

use App\Actions\Consignments;
use App\Actions\CourierBags;
use App\Actions\CourierManifests;
use App\Actions\ParcelHubs;
use App\Enums\BagStatus;
use App\Enums\ConsignmentStatus;
use App\Enums\ManifestStatus;
use App\Livewire\Concerns\ScansParcels;
use App\Livewire\Concerns\Toasts;
use App\Models\Branch;
use App\Models\Consignment;
use App\Models\CourierBag;
use App\Models\CourierManifest;
use App\Support\BranchContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * Hubs & Bags (Courier Network N1): scanning in what arrives, packing bags,
 * sending trips and chasing what didn't turn up, for the branch being worked
 * in. The owner changes branch with the switcher; on "All branches" it is
 * head office, as everywhere else.
 */
new #[Layout('layouts.app')] #[Title('Hubs & Bags')] class extends Component
{
    use ScansParcels, Toasts, WithPagination;

    #[Url]
    public string $tab = 'arrivals';

    public string $toBranch = '';
    /** @var list<string> bags on the trip being made up */
    public array $bags = [];
    /** @var list<string> loose parcels on it */
    public array $loose = [];
    public string $vehicle = '';
    public string $driver = '';
    public string $driverPhone = '';
    public string $bagTo = '';

    public function mount(): void
    {
        $this->show($this->tab);
    }

    public function show(string $tab): void
    {
        $this->tab = in_array($tab, ['arrivals', 'bags', 'trips', 'missing'], true) ? $tab : 'arrivals';
        $this->reset('scan', 'scanned');
        $this->resetPage();
    }

    protected function here(): int
    {
        return BranchContext::current()->recordingBranchIdFor(Auth::user()->shop_id);
    }

    public function arrive(): void
    {
        $shop = Auth::user()->shop;
        $here = $this->here();
        $this->scanEach(fn (string $number) => ParcelHubs::scan($shop, $number, $here, Auth::id())['message']);
    }

    public function startBag(): void
    {
        $this->resetErrorBag();

        try {
            $bag = CourierBags::start(Auth::user()->shop_id, $this->here(), (int) $this->bagTo, Auth::id());
        } catch (ValidationException $e) {
            $this->addError('bagTo', collect($e->errors())->flatten()->first());

            return;
        }

        $this->redirectRoute('parcel-hubs.bag', $bag, navigate: true);
    }

    /** Onto the trip being made up: a sealed bag or a loose parcel, checked now so the mistake is seen while it's in hand. */
    public function load(): void
    {
        $here = $this->here();
        $this->scanEach(function (string $number) use ($here) {
            $shopId = Auth::user()->shop_id;

            if (($bag = CourierBags::find($shopId, $number)) !== null) {
                if ($bag->status !== BagStatus::Sealed || $bag->current_branch_id !== $here) {
                    throw ValidationException::withMessages(['scan' => 'Bag '.$bag->number.' isn\'t sealed and here.']);
                }

                $this->bags = array_values(array_unique([...$this->bags, (string) $bag->id]));

                return 'Bag '.$bag->number.' added.';
            }

            $parcel = Consignments::find($shopId, $number) ?? throw ValidationException::withMessages(['scan' => 'No parcel or bag has the number '.mb_substr($number, 0, 40).'.']);

            if (($problem = ParcelHubs::problem($parcel, $here)) !== null) {
                throw ValidationException::withMessages(['scan' => $problem]);
            }

            $this->loose = array_values(array_unique([...$this->loose, (string) $parcel->id]));

            return $parcel->tracking_number.' added.';
        });
    }

    public function unload(int $parcelId): void
    {
        $this->loose = array_values(array_diff($this->loose, [(string) $parcelId]));
    }

    public function send(): void
    {
        $this->resetErrorBag();

        try {
            $trip = CourierManifests::send(Auth::user()->shop_id, $this->here(), (int) $this->toBranch, $this->bags, $this->loose, ['vehicle' => $this->vehicle, 'driver' => $this->driver, 'driver_phone' => $this->driverPhone], Auth::id());
        } catch (ValidationException $e) {
            foreach ($e->errors() as $key => $messages) {
                $this->addError($key, $messages[0]);
            }

            return;
        }

        $this->toastSuccess($trip->number().' left with '.$trip->parcel_count.' '.($trip->parcel_count === 1 ? 'parcel' : 'parcels').'.');
        $this->redirectRoute('parcel-hubs.trip', $trip, navigate: true);
    }

    public function with(): array
    {
        $shopId = Auth::user()->shop_id;
        $here = $this->here();
        $branches = BranchContext::current()->branchesFor($shopId);
        $missing = fn () => Consignment::query()->whereNotNull('missing_since')->where('status', '!=', ConsignmentStatus::Lost->value);

        return [
            'here' => $branches->firstWhere('id', $here),
            'others' => $branches->where('id', '!=', $here),
            'names' => Branch::withoutGlobalScopes()->where('shop_id', $shopId)->pluck('name', 'id'),
            'missingCount' => $missing()->count(),
        ] + match ($this->tab) {
            'bags' => [
                'openBags' => CourierBag::query()->with('toBranch')->withCount('items')->where('current_branch_id', $here)->whereIn('status', [BagStatus::Packing->value, BagStatus::Sealed->value, BagStatus::Opening->value])->orderByDesc('id')->get(),
                'waiting' => $this->waiting($here),
            ],
            'trips' => [
                'sealed' => CourierBag::query()->with('toBranch')->withCount('items')->where('current_branch_id', $here)->where('status', BagStatus::Sealed->value)->orderBy('to_branch_id')->orderBy('id')->get(),
                'looseParcels' => Consignment::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', $this->loose)->get(),
                'trips' => CourierManifest::query()->with(['fromBranch', 'toBranch'])->latest('id')->paginate(30),
            ],
            'missing' => [
                'missingBags' => CourierBag::query()->with(['fromBranch', 'toBranch'])->withCount('items')->whereNotNull('missing_since')->where('status', BagStatus::OnTheWay->value)->orderBy('missing_since')->get(),
                'missing' => $missing()->with('bag')->orderBy('missing_since')->paginate(50),
            ],
            default => [
                'coming' => CourierManifest::query()->with('fromBranch')->withCount(['items', 'items as left_count' => fn ($q) => $q->whereNull('received_at')])->where('to_branch_id', $here)->where('status', ManifestStatus::OnTheWay->value)->orderBy('sent_at')->get(),
                'toOpen' => CourierBag::query()->with(['fromBranch', 'toBranch'])->withCount('items')->where('current_branch_id', $here)->where('to_branch_id', $here)->whereIn('status', [BagStatus::Sealed->value, BagStatus::Opening->value])->orderBy('id')->get(),
                'waiting' => $this->waiting($here),
            ],
        };
    }

    /** Parcels here that have to go to another branch and aren't in a bag yet. @return array<int, int> branch id => how many */
    protected function waiting(int $here): array
    {
        return Consignment::query()->heldAt($here)->whereNull('courier_bag_id')->whereIn('status', [ConsignmentStatus::AtOffice->value, ConsignmentStatus::Attempted->value, ConsignmentStatus::Returning->value])
            ->selectRaw('CASE WHEN status = ? THEN branch_id ELSE COALESCE(destination_branch_id, branch_id) END as goes_to, COUNT(*) as total', [ConsignmentStatus::Returning->value])
            ->groupBy('goes_to')->orderByDesc('total')->toBase()->get()->where('goes_to', '!=', $here)->pluck('total', 'goes_to')->all();
    }
}; ?>

@php($selectClass = 'block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link')
@php($at = fn ($time) => $time?->timezone('Asia/Karachi')->format('d M, g:i a'))
@php($parcels = fn ($count) => number_format($count).((int) $count === 1 ? ' parcel' : ' parcels'))
<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Parcels moving between your branches">Hubs &amp; Bags</x-ui.page-header>
    </x-slot>

    <p class="mb-3 text-sm text-ink-muted" data-hub-here>You are working at <b class="text-ink">{{ $here?->name }}</b>. @if ($others->isEmpty())Add your other branches first, then send parcels between them.@elseif (Auth::user()->is_owner || Auth::user()->branch_id === null)Switch branch at the top to work at another one.@endif</p>

    <div class="mb-4 flex flex-wrap gap-2" role="tablist" data-hub-tabs>
        @foreach (['arrivals' => 'Arrivals', 'bags' => 'Bags', 'trips' => 'Trips', 'missing' => 'Missing'.($missingCount ? ' ('.number_format($missingCount).')' : '')] as $key => $label)
            <button type="button" role="tab" wire:click="show('{{ $key }}')" aria-selected="{{ $tab === $key ? 'true' : 'false' }}" @class(['rounded-lg px-3 py-1.5 text-sm font-semibold', 'bg-primary text-on-primary' => $tab === $key, 'bg-surface-sunken text-ink-muted hover:text-ink' => $tab !== $key])>{{ $label }}</button>
        @endforeach
    </div>

    @if ($tab === 'arrivals')
        <x-ui.card title="Scan in what arrived">
            <form wire:submit="arrive" class="flex flex-wrap items-end gap-2" data-arrivals-scan>
                <div class="w-64"><x-ui.input wire:model="scan" aria-label="Scan a bag or parcel" placeholder="Scan a bag or parcel" autocomplete="off" autofocus /></div>
                <x-ui.button type="submit">Scan In</x-ui.button>
            </form>
            <p class="mt-2 text-xs text-ink-faint">A bag is one scan for everything in it. You can also paste many numbers at once.</p>
            @include('livewire.parcel-hubs._scanned')
        </x-ui.card>

        <div class="mt-4 grid gap-4 lg:grid-cols-3">
            <x-ui.card title="On the way here" class="self-start" data-coming>
                @forelse ($coming as $trip)
                    <a wire:key="coming-{{ $trip->id }}" href="{{ route('parcel-hubs.trip', $trip) }}" wire:navigate class="flex items-center justify-between gap-2 border-t border-line py-2 text-sm first:border-t-0 first:pt-0">
                        <span><b class="text-link">{{ $trip->number() }}</b> <span class="text-ink-muted">from {{ $trip->fromBranch?->name }}</span><span class="block text-xs text-ink-faint">{{ collect([$trip->vehicle, $trip->driver, 'left '.$at($trip->sent_at)])->filter()->implode(', ') }}</span></span>
                        <span class="shrink-0 text-right tabular-nums text-ink">{{ $parcels($trip->parcel_count) }}@if ($trip->left_count < $trip->items_count)<span class="block text-xs text-ink-faint">{{ $trip->left_count }} left to scan</span>@endif</span>
                    </a>
                @empty
                    <p class="text-sm text-ink-muted">No trip is on its way here.</p>
                @endforelse
            </x-ui.card>
            <x-ui.card title="Bags to open" class="self-start" data-to-open>
                @forelse ($toOpen as $bag)
                    <a wire:key="open-{{ $bag->id }}" href="{{ route('parcel-hubs.bag', $bag) }}" wire:navigate class="flex items-center justify-between gap-2 border-t border-line py-2 text-sm first:border-t-0 first:pt-0"><span><b class="text-link">{{ $bag->number }}</b><span class="block text-xs text-ink-faint">from {{ $bag->fromBranch?->name }}</span></span><span class="tabular-nums text-ink">{{ $parcels($bag->items_count) }}</span></a>
                @empty
                    <p class="text-sm text-ink-muted">None waiting.</p>
                @endforelse
            </x-ui.card>
            <x-ui.card title="Waiting to go on" class="self-start" data-waiting>
                @forelse ($waiting as $branchId => $total)
                    <p wire:key="wait-{{ $branchId }}" class="flex items-center justify-between gap-2 border-t border-line py-2 text-sm first:border-t-0 first:pt-0"><span class="text-ink">To {{ $names[$branchId] ?? 'a removed branch' }}</span><span class="tabular-nums text-ink">{{ $parcels($total) }}</span></p>
                @empty
                    <p class="text-sm text-ink-muted">Nothing here has to go to another branch.</p>
                @endforelse
            </x-ui.card>
        </div>
    @elseif ($tab === 'bags')
        <x-ui.card title="Start a bag">
            <form wire:submit="startBag" class="flex flex-wrap items-end gap-3" data-start-bag>
                <div class="w-64"><x-ui.field label="Going to" name="bagTo" for="bagTo"><select wire:model="bagTo" id="bagTo" class="{{ $selectClass }}"><option value="">Choose…</option>@foreach ($others as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}{{ isset($waiting[$branch->id]) ? ' ('.number_format($waiting[$branch->id]).' waiting)' : '' }}</option>@endforeach</select></x-ui.field></div>
                <x-ui.button type="submit">Start Bag</x-ui.button>
            </form>
        </x-ui.card>
        @if ($openBags->isEmpty())
            <x-ui.empty-state class="mt-6" title="No bags here" description="Start one for each branch you send parcels to, scan them in and seal it." />
        @else
            <x-ui.table class="mt-4" :headers="['Bag', 'Going to', 'Parcels', 'Status']" data-hub-bags>
                @foreach ($openBags as $bag)
                    <tr wire:key="bag-{{ $bag->id }}">
                        <td class="px-4 py-2.5 text-sm"><a href="{{ route('parcel-hubs.bag', $bag) }}" wire:navigate class="font-semibold text-link">{{ $bag->number }}</a></td>
                        <td class="px-4 py-2.5 text-sm text-ink">{{ $bag->toBranch?->name }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums text-ink">{{ $bag->items_count }}</td>
                        <td class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$bag->status->badge()">{{ $bag->status->label() }}</x-ui.badge></td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    @elseif ($tab === 'trips')
        <x-ui.card title="Send a trip">
            <div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-4">
                <x-ui.field label="Going to" name="toBranch" for="tripTo"><select wire:model="toBranch" id="tripTo" class="{{ $selectClass }}"><option value="">Choose…</option>@foreach ($others as $branch)<option value="{{ $branch->id }}">{{ $branch->name }}</option>@endforeach</select></x-ui.field>
                <x-ui.field label="Vehicle" name="vehicle" for="tripVehicle" help="Optional, or a bus or cargo receipt no."><x-ui.input wire:model="vehicle" id="tripVehicle" /></x-ui.field>
                <x-ui.field label="Driver" name="driver" for="tripDriver" help="Optional"><x-ui.input wire:model="driver" id="tripDriver" /></x-ui.field>
                <x-ui.field label="Driver's phone" name="driverPhone" for="tripPhone" help="Optional"><x-ui.input wire:model="driverPhone" id="tripPhone" type="tel" /></x-ui.field>
            </div>
            <form wire:submit="load" class="mt-4 flex flex-wrap items-end gap-2" data-trip-scan>
                <div class="w-64"><x-ui.input wire:model="scan" aria-label="Scan a bag or parcel onto the trip" placeholder="Scan a bag or loose parcel" autocomplete="off" /></div>
                <x-ui.button type="submit" variant="secondary">Add</x-ui.button>
            </form>
            @include('livewire.parcel-hubs._scanned')

            @if ($sealed->isNotEmpty())
                <fieldset class="mt-4"><legend class="mb-1 text-sm font-semibold text-ink">Sealed bags here</legend>
                    <div class="grid gap-2 sm:grid-cols-2 lg:grid-cols-3">
                        @foreach ($sealed as $bag)
                            <label wire:key="sealed-{{ $bag->id }}" class="flex items-center gap-2 text-sm text-ink"><input type="checkbox" wire:model.live="bags" value="{{ $bag->id }}" class="rounded border-line-strong text-link focus:ring-link"><span>{{ $bag->number }} <span class="text-ink-faint">to {{ $bag->toBranch?->name }}, {{ $parcels($bag->items_count) }}</span></span></label>
                        @endforeach
                    </div>
                </fieldset>
            @endif
            @if ($looseParcels->isNotEmpty())
                <div class="mt-4">
                    <p class="mb-1 text-sm font-semibold text-ink">Loose parcels</p>
                    <ul class="flex flex-wrap gap-2 text-sm" data-loose>
                        @foreach ($looseParcels as $parcel)
                            <li wire:key="loose-{{ $parcel->id }}" class="rounded-lg bg-surface-sunken px-2.5 py-1 text-ink">{{ $parcel->tracking_number }}, {{ $parcel->city_name }} <button type="button" wire:click="unload({{ $parcel->id }})" class="ml-1 font-semibold text-link" aria-label="Take {{ $parcel->tracking_number }} off">Remove</button></li>
                        @endforeach
                    </ul>
                </div>
            @endif
            <x-ui.error :messages="$errors->get('items')" />
            <div class="mt-4 flex justify-end"><x-ui.button wire:click="send" data-send-trip>Send Trip{{ $bags || $loose ? ' ('.(count($bags) + count($loose)).')' : '' }}</x-ui.button></div>
        </x-ui.card>

        @if ($trips->isNotEmpty())
            <x-ui.table class="mt-4" :headers="['Trip', 'From and to', 'Parcels', 'Status']" data-hub-trips>
                @foreach ($trips as $trip)
                    <tr wire:key="trip-{{ $trip->id }}">
                        <td class="px-4 py-2.5 text-sm"><a href="{{ route('parcel-hubs.trip', $trip) }}" wire:navigate class="font-semibold text-link">{{ $trip->number() }}</a><span class="block text-xs text-ink-faint">{{ $at($trip->sent_at) }}</span></td>
                        <td class="px-4 py-2.5 text-sm text-ink">{{ $trip->fromBranch?->name }} to {{ $trip->toBranch?->name }}<span class="block text-xs text-ink-faint">{{ collect([$trip->vehicle, $trip->driver])->filter()->implode(', ') }}</span></td>
                        <td class="px-4 py-2.5 text-sm tabular-nums text-ink">{{ $trip->parcel_count }}</td>
                        <td class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$trip->status->badge()">{{ $trip->status->label() }}</x-ui.badge></td>
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="mt-4">{{ $trips->links() }}</div>
        @endif
    @elseif ($missingBags->isEmpty() && $missing->isEmpty())
        <x-ui.empty-state title="Nothing is missing" description="A bag or parcel that wasn't on its trip when the trip was closed shows here until someone scans it." />
    @else
        <p class="mb-3 text-sm text-ink-muted">Whoever finds one just scans it in at their branch. If it won't turn up, open it and mark it as lost.</p>
        @if ($missingBags->isNotEmpty())
            <x-ui.table class="mb-4" :headers="['Bag', 'From and to', 'Parcels', 'Missing since']" data-missing-bags>
                @foreach ($missingBags as $bag)
                    <tr wire:key="mbag-{{ $bag->id }}">
                        <td class="px-4 py-2.5 text-sm"><a href="{{ route('parcel-hubs.bag', $bag) }}" wire:navigate class="font-semibold text-link">{{ $bag->number }}</a></td>
                        <td class="px-4 py-2.5 text-sm text-ink">{{ $bag->fromBranch?->name }} to {{ $bag->toBranch?->name }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums text-ink">{{ $bag->items_count }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $at($bag->missing_since) }}</td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
        @if ($missing->isNotEmpty())
            <x-ui.table :headers="['Parcel', 'From and to', 'COD', 'Missing since']" data-missing-parcels>
                @foreach ($missing as $parcel)
                    <tr wire:key="miss-{{ $parcel->id }}">
                        <td class="px-4 py-2.5 text-sm"><a href="{{ route('parcels.show', $parcel) }}" wire:navigate class="font-semibold text-link">{{ $parcel->tracking_number }}</a>@if ($parcel->bag)<span class="block text-xs text-ink-faint">in bag {{ $parcel->bag->number }}</span>@endif</td>
                        <td class="px-4 py-2.5 text-sm text-ink">{{ $names[$parcel->branch_id] ?? '' }} to {{ $names[$parcel->destination_branch_id] ?? $parcel->city_name }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums text-ink">{{ (float) $parcel->cod_amount > 0 ? 'Rs '.number_format((float) $parcel->cod_amount) : '—' }}</td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $at($parcel->missing_since) }}</td>
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="mt-4">{{ $missing->links() }}</div>
        @endif
    @endif
</div>
