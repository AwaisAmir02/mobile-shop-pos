<?php

use App\Livewire\Concerns\Toasts;
use App\Models\Consignment;
use App\Models\Customer;
use App\Services\ParcelImportService;
use App\Services\ParcelLabelPdfService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/** A shipper's CSV or Excel file: checked first, then the good rows are booked and the rest shown with what's wrong. */
new #[Layout('layouts.app')] #[Title('Upload Parcels')] class extends Component
{
    use Toasts, WithFileUploads;

    public string $customerId = '';
    public $file = null;
    public ?string $fileError = null;
    /** @var list<array{row: int, error: string}> */
    public array $problems = [];
    public int $ready = 0;
    public float $charges = 0.0;
    public float $cod = 0.0;
    /** @var list<int> */
    public array $bookedIds = [];

    public function updated(string $property): void
    {
        if (in_array($property, ['file', 'customerId'], true)) {
            $this->check();
        }
    }

    protected function check(): void
    {
        $this->reset('fileError', 'problems', 'ready', 'charges', 'cod', 'bookedIds');
        $this->resetErrorBag();

        if ($this->file === null || $this->customerId === '') {
            return;
        }

        $this->validate(['file' => ['file', 'mimes:csv,txt,xlsx,xls', 'max:'.ParcelImportService::MAX_FILE_SIZE_KB]], ['file.mimes' => 'Upload a CSV or Excel file.', 'file.max' => 'The file can be up to 2 MB.']);

        $result = app(ParcelImportService::class)->analyze($this->file->getRealPath(), Customer::findOrFail((int) $this->customerId));
        $good = collect($result['rows'])->whereNull('error');
        $this->fileError = $result['error'];
        $this->problems = collect($result['rows'])->whereNotNull('error')->map(fn ($row) => ['row' => $row['row'], 'error' => $row['error']])->values()->all();
        $this->ready = $good->count();
        $this->charges = round($good->sum('charge'), 2);
        $this->cod = round($good->sum(fn ($row) => (float) ($row['data']['cod_amount'] ?? 0)), 2);
    }

    public function book(): void
    {
        if ($this->file === null || $this->customerId === '' || $this->ready === 0) {
            return;
        }

        $result = app(ParcelImportService::class)->book($this->file->getRealPath(), Customer::findOrFail((int) $this->customerId), Auth::id());
        $this->bookedIds = $result['booked'];
        $this->problems = $result['failed'];
        $this->fileError = $result['error'];
        $this->ready = 0;
        $this->file = null;

        if ($this->bookedIds !== []) {
            $this->toastSuccess(count($this->bookedIds) === 1 ? '1 parcel booked.' : number_format(count($this->bookedIds)).' parcels booked.');
        }
    }

    public function printLabels(ParcelLabelPdfService $labels, string $layout)
    {
        $parcels = Consignment::query()->whereIn('id', $this->bookedIds)->orderBy('id')->limit(ParcelLabelPdfService::MAX)->get();

        return $parcels->isEmpty() ? null : $labels->download(Auth::user()->shop, $parcels, $layout === ParcelLabelPdfService::LAYOUT_A4 ? ParcelLabelPdfService::LAYOUT_A4 : ParcelLabelPdfService::LAYOUT_STICKER);
    }

    public function template()
    {
        return app(ParcelImportService::class)->template();
    }

    public function with(): array
    {
        return ['shippers' => Customer::query()->orderBy('name')->get(['id', 'name', 'business_name', 'phone'])];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('parcels.index') }}" back-label="Parcels" subtitle="Book a shipper's whole list at once">Upload Parcels</x-ui.page-header>
    </x-slot>

    <div class="grid gap-4 lg:grid-cols-2">
        <x-ui.card>
            <div class="space-y-4" data-parcel-upload>
                <div wire:key="upload-shipper-{{ $customerId }}">
                    <x-ui.field label="Shipper" name="customerId" for="uploadShipper">
                        <x-ui.select wire:model.live="customerId" id="uploadShipper">
                            <option value="">Choose…</option>
                            @foreach ($shippers as $option)<option value="{{ $option->id }}">{{ $option->business_name ?: $option->name }}{{ $option->phone ? ' · '.$option->phone : '' }}</option>@endforeach
                        </x-ui.select>
                    </x-ui.field>
                </div>
                <x-ui.field label="File" name="file" for="parcelFile" help="CSV or Excel, up to 500 parcels">
                    <input type="file" wire:model="file" id="parcelFile" accept=".csv,.xlsx,.xls,text/csv" class="block w-full text-sm text-ink-muted">
                </x-ui.field>
                <p wire:loading wire:target="file,customerId" class="text-sm text-ink-faint">Checking the file…</p>
                <x-ui.button type="button" size="sm" variant="ghost" wire:click="template">Download Template</x-ui.button>
            </div>
        </x-ui.card>

        <x-ui.card title="Result">
            @if ($fileError)
                <x-ui.alert variant="danger" data-file-error>{{ $fileError }}</x-ui.alert>
            @endif
            @if ($bookedIds)
                <p class="text-sm text-ink" data-booked-count>{{ number_format(count($bookedIds)) }} booked.</p>
                <div class="mt-3 flex flex-wrap gap-2">
                    <x-ui.button size="sm" wire:click="printLabels('sticker')">Print 4 × 6 Labels</x-ui.button>
                    <x-ui.button size="sm" variant="secondary" wire:click="printLabels('a4')">Print A4 Labels</x-ui.button>
                </div>
                @if (count($bookedIds) > \App\Services\ParcelLabelPdfService::MAX)<p class="mt-2 text-xs text-ink-faint">Prints the first {{ \App\Services\ParcelLabelPdfService::MAX }}. Print the rest from Parcels.</p>@endif
            @elseif ($ready > 0)
                <dl class="space-y-1.5 text-sm">
                    <div class="flex justify-between"><dt class="text-ink-muted">Ready to book</dt><dd class="font-bold text-ink" data-ready>{{ number_format($ready) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-ink-muted">COD to collect</dt><dd class="tabular-nums text-ink">Rs {{ number_format($cod, 2) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-ink-muted">Charges if all delivered</dt><dd class="tabular-nums text-ink">Rs {{ number_format($charges, 2) }}</dd></div>
                </dl>
                <x-ui.button class="mt-4" wire:click="book" data-book-file>Book {{ number_format($ready) }} {{ $ready === 1 ? 'Parcel' : 'Parcels' }}</x-ui.button>
            @elseif (! $fileError && ! $problems)
                <p class="text-sm text-ink-faint">Choose the shipper and their file. You see what's in it before anything is booked.</p>
            @endif

            @if ($problems)
                <div class="mt-4" data-row-problems>
                    <h3 class="text-sm font-bold text-ink">{{ count($problems) }} {{ count($problems) === 1 ? 'row has a problem and is' : 'rows have problems and are' }} left out</h3>
                    <ul class="mt-2 max-h-72 divide-y divide-line overflow-y-auto text-sm">
                        @foreach (array_slice($problems, 0, 100) as $problem)
                            <li class="py-1.5"><b class="text-ink">Row {{ $problem['row'] }}</b> <span class="text-ink-muted">{{ $problem['error'] }}</span></li>
                        @endforeach
                    </ul>
                    <p class="mt-2 text-xs text-ink-faint">Fix these in the file and upload it again. Rows already booked are skipped if they have an order number.</p>
                </div>
            @endif
        </x-ui.card>
    </div>
</div>
