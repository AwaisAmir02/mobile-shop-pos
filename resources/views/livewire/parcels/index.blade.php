<?php

use App\Actions\Consignments;
use App\Actions\ParcelHubs;
use App\Enums\ConsignmentStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Consignment;
use App\Models\CourierCity;
use App\Models\Customer;
use App\Services\ParcelLabelPdfService;
use App\Support\BatchExpiry;
use App\Support\BranchContext;
use App\Support\CourierNetwork;
use App\Support\PhoneNumber;
use App\Support\ReceiverRisk;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/** Parcels (Courier group C1): the list, finding one by any number, scanning them in at the office, and printing labels. */
new #[Layout('layouts.app')] #[Title('Parcels')] class extends Component
{
    use Toasts, WithPagination;

    #[Url]
    public string $status = 'open';
    #[Url]
    public string $search = '';
    #[Url]
    public string $shipper = '';
    public string $city = '';
    public string $from = '';
    public string $to = '';
    public string $scan = '';
    /** @var list<string> */
    public array $selected = [];
    public string $layout = ParcelLabelPdfService::LAYOUT_STICKER;

    public function updated(string $property): void
    {
        if (in_array($property, ['status', 'search', 'shipper', 'city', 'from', 'to'], true)) {
            $this->resetPage();
            $this->selected = [];
        }
    }

    /** The scanner types the number and presses Enter: the box is ready for the next one straight away. */
    public function receive(): void
    {
        $number = trim($this->scan);
        $this->scan = '';

        if ($number === '') {
            return;
        }

        // In a network this is the branch's door: bags too, and parcels from other branches.
        if (CourierNetwork::usedBy(Auth::user()->shop)) {
            try {
                $this->toastSuccess(ParcelHubs::scan(Auth::user()->shop, $number, BranchContext::current()->recordingBranchIdFor(Auth::user()->shop_id), Auth::id())['message']);
            } catch (ValidationException $e) {
                $this->toastError(collect($e->errors())->flatten()->first());
            }

            return;
        }

        $parcel = Consignments::find(Auth::user()->shop_id, $number);

        if ($parcel === null) {
            $this->toastError('No parcel has the number '.$number.'.');

            return;
        }

        try {
            Consignments::receive($parcel, Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess($parcel->tracking_number.' is at the office: '.$parcel->city_name.', '.$parcel->receiver_name.'.');
    }

    public function selectPage(): void
    {
        $ids = $this->parcels()->paginate(50)->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->selected = array_diff($ids, $this->selected) === [] ? [] : $ids;
    }

    public function printLabels(ParcelLabelPdfService $labels)
    {
        $parcels = Consignment::query()->whereIn('id', $this->selected)->where('status', '!=', ConsignmentStatus::Cancelled->value)->orderBy('id')->limit(ParcelLabelPdfService::MAX)->get();

        if ($parcels->isEmpty()) {
            $this->toastError('Tick the parcels to print labels for.');

            return null;
        }

        return $labels->download(Auth::user()->shop, $parcels, $this->layout === ParcelLabelPdfService::LAYOUT_A4 ? ParcelLabelPdfService::LAYOUT_A4 : ParcelLabelPdfService::LAYOUT_STICKER);
    }

    protected function parcels(): Builder
    {
        $term = trim($this->search);
        // Someone with the whole number in hand gets that parcel straight from the index; part of one, or a name, reads through them.
        $number = strtoupper(str_replace([' ', '-'], '', $term));
        $exact = $term !== '' && Consignment::query()->where('tracking_number', $number)->exists();
        $phone = $term !== '' && ! $exact && PhoneNumber::isPakistaniMobile($term) ? PhoneNumber::normalize($term) : null;
        $local = fn (string $date, bool $end = false) => \Carbon\CarbonImmutable::parse($date, 'Asia/Karachi')->{$end ? 'endOfDay' : 'startOfDay'}()->utc();

        return Consignment::query()->with('customer')
            ->when($exact, fn ($q) => $q->where('tracking_number', $number))
            ->when($phone, fn ($q) => $q->where('receiver_phone_normalized', $phone))
            ->when($term !== '' && ! $exact && $phone === null, fn ($q) => $q->where(fn ($q) => $q->where('tracking_number', 'like', '%'.$number.'%')
                ->orWhere('receiver_name', 'like', "%{$term}%")->orWhere('receiver_phone', 'like', "%{$term}%")->orWhere('reference', 'like', "%{$term}%")))
            // A search looks everywhere: whoever calls about a parcel doesn't know its status.
            ->when($term === '' && $this->status === 'open', fn ($q) => $q->whereIn('status', ConsignmentStatus::openValues()))
            ->when($term === '' && ConsignmentStatus::tryFrom($this->status) !== null, fn ($q) => $q->where('status', $this->status))
            ->when($this->shipper === 'walk-in', fn ($q) => $q->whereNull('customer_id'))
            ->when(ctype_digit($this->shipper), fn ($q) => $q->where('customer_id', (int) $this->shipper))
            ->when($this->city !== '', fn ($q) => $q->where('courier_city_id', (int) $this->city))
            ->when($this->validDate($this->from), fn ($q) => $q->where('created_at', '>=', $local($this->from)))
            ->when($this->validDate($this->to), fn ($q) => $q->where('created_at', '<=', $local($this->to, true)))
            ->latest('id');
    }

    protected function validDate(string $date): bool
    {
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1;
    }

    public function with(): array
    {
        $counts = Consignment::query()->whereIn('status', ConsignmentStatus::openValues())->selectRaw('status, count(*) as total')->groupBy('status')->toBase()->pluck('total', 'status');

        $parcels = $this->parcels()->paginate(50);
        // Flagged only while there is still time to call before it goes out.
        $open = collect($parcels->items())->filter(fn (Consignment $p) => ! $p->is_reverse && ! $p->status->isFinal());

        return [
            'parcels' => $parcels,
            'risks' => ReceiverRisk::forParcels(Auth::user()->shop_id, $open),
            'statuses' => ConsignmentStatus::cases(),
            'counts' => $counts,
            'shippers' => Customer::query()->whereIn('id', Consignment::withoutGlobalScopes()->where('shop_id', Auth::user()->shop_id)->whereNotNull('customer_id')->distinct()->toBase()->pluck('customer_id'))->orderBy('name')->get(['id', 'name', 'business_name']),
            'cities' => CourierCity::query()->orderBy('name')->get(['id', 'name']),
            'today' => BatchExpiry::today(),
        ];
    }
}; ?>

@php($selectClass = 'rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link')
<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Every parcel you carry, and where it is">Parcels</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3" data-page-actions>
        <form wire:submit="receive" class="flex items-center gap-2" data-receive-scan>
            <div class="w-56"><x-ui.input wire:model="scan" aria-label="Scan a parcel in at the office" placeholder="Scan in at the office" autocomplete="off" /></div>
            <x-ui.button type="submit" variant="secondary">Receive</x-ui.button>
        </form>
        <div class="flex flex-wrap items-center gap-2">
            <x-ui.button variant="secondary" :href="route('parcels.import')">Upload File</x-ui.button>
            <x-ui.button :href="route('parcels.create')" data-book-parcel>Book Parcel</x-ui.button>
        </div>
    </div>

    <x-ui.card>
        <div class="flex flex-wrap items-end gap-3">
            <div class="w-64"><x-ui.input wire:model.live.debounce.300ms="search" type="search" aria-label="Find a parcel" placeholder="Number, receiver, phone or order no." /></div>
            <select wire:model.live="status" aria-label="Status" class="{{ $selectClass }}">
                <option value="open">All open ({{ number_format($counts->sum()) }})</option>
                @foreach ($statuses as $case)
                    <option value="{{ $case->value }}">{{ $case->label() }}{{ isset($counts[$case->value]) ? ' ('.number_format($counts[$case->value]).')' : '' }}</option>
                @endforeach
                <option value="all">All</option>
            </select>
            <select wire:model.live="shipper" aria-label="Shipper" class="max-w-48 {{ $selectClass }}">
                <option value="">Every shipper</option>
                <option value="walk-in">Walk-in</option>
                @foreach ($shippers as $option)<option value="{{ $option->id }}">{{ $option->business_name ?: $option->name }}</option>@endforeach
            </select>
            <select wire:model.live="city" aria-label="City" class="max-w-40 {{ $selectClass }}">
                <option value="">Every city</option>
                @foreach ($cities as $option)<option value="{{ $option->id }}">{{ $option->name }}</option>@endforeach
            </select>
            <div class="flex items-center gap-2">
                <div class="w-40"><x-ui.input wire:model.live="from" type="date" aria-label="Booked from" max="{{ $today }}" /></div>
                <div class="w-40"><x-ui.input wire:model.live="to" type="date" aria-label="Booked to" max="{{ $today }}" /></div>
            </div>
        </div>

        @if ($parcels->isEmpty())
            <x-ui.empty-state class="mt-6" title="No parcels here" description="Book a parcel, or upload a shipper's file to book many at once." />
        @else
            <div class="mt-4 flex flex-wrap items-center gap-3 text-sm" data-label-actions>
                <x-ui.button size="sm" variant="ghost" wire:click="selectPage">Select this page</x-ui.button>
                <select wire:model="layout" aria-label="Label size" class="{{ $selectClass }}">
                    <option value="sticker">4 × 6 inch stickers</option>
                    <option value="a4">A4, four to a page</option>
                </select>
                <x-ui.button size="sm" variant="secondary" wire:click="printLabels" data-print-labels>Print Labels{{ $selected ? ' ('.count($selected).')' : '' }}</x-ui.button>
            </div>
            <x-ui.table class="mt-3" :headers="['', 'Parcel', 'Receiver', 'Shipper', 'COD', 'Status']" data-parcels>
                @foreach ($parcels as $parcel)
                    <tr wire:key="parcel-{{ $parcel->id }}" data-parcel="{{ $parcel->id }}">
                        <td class="px-4 py-2.5"><input type="checkbox" wire:model.live="selected" value="{{ $parcel->id }}" aria-label="Select {{ $parcel->tracking_number }}" class="rounded border-line-strong text-link focus:ring-link"></td>
                        <td class="px-4 py-2.5 text-sm"><a href="{{ route('parcels.show', $parcel) }}" wire:navigate class="font-semibold text-link">{{ $parcel->tracking_number }}</a><span class="block text-xs text-ink-faint">{{ $parcel->created_at->timezone('Asia/Karachi')->format('d M, g:i a') }}{{ $parcel->reference ? ' · '.$parcel->reference : '' }}</span></td>
                        <td class="px-4 py-2.5 text-sm text-ink">{{ $parcel->receiver_name }}<span class="block text-xs text-ink-faint">{{ $parcel->city_name }} · {{ $parcel->receiver_phone }}</span>
                            <x-parcels.receiver-risk :risk="$risks[$parcel->id] ?? null" class="mt-1" /></td>
                        <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $parcel->sender_name }}@if ($parcel->isWalkIn())<span class="block text-xs text-ink-faint">Walk-in</span>@endif
                            @if ($parcel->is_reverse)<x-ui.badge variant="info" class="mt-1">Reverse</x-ui.badge>@endif</td>
                        <td class="px-4 py-2.5 text-right text-sm tabular-nums text-ink">{{ (float) $parcel->cod_amount > 0 ? 'Rs '.number_format((float) $parcel->cod_amount) : '—' }}</td>
                        <td class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$parcel->status->badge()">{{ $parcel->status->label() }}</x-ui.badge></td>
                    </tr>
                @endforeach
            </x-ui.table>
            <div class="mt-4">{{ $parcels->links() }}</div>
        @endif
    </x-ui.card>
</div>
