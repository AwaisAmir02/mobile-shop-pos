<?php

use App\Actions\PrintAgents;
use App\Actions\PrintJobs;
use App\Enums\PrinterConnection;
use App\Livewire\Concerns\Toasts;
use App\Models\KitchenStation;
use App\Models\PrintAgent;
use App\Models\Printer;
use App\Models\PrintJob;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Printers (Food group P2): the print agents on the shop's computers (each
 * with a token shown once), the thermal printers they print to and which
 * station each prints for, a test print, and the latest jobs with Retry.
 * With no printer set up, kitchen tickets and bills print from the browser
 * as before; they always can.
 */
new #[Layout('layouts.app')] #[Title('Printers')] class extends Component
{
    use Toasts;

    public string $agentName = '';
    public ?string $newToken = null;

    public ?int $printerId = null;
    public string $printerName = '';
    public string $printerConnection = 'network';
    public string $printerAddress = '';
    public string $printerPaper = '80';
    public string $printerStation = '';
    public bool $printsTickets = true;
    public bool $printsReceipts = false;

    public function addAgent(): void
    {
        try {
            $made = PrintAgents::create(Auth::user()->shop_id, $this->agentName, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->newToken = $made['token'];
        $this->agentName = '';
    }

    public function revoke(int $id): void
    {
        PrintAgents::revoke(PrintAgent::findOrFail($id));
        $this->toastSuccess('Agent switched off. It can\'t take any more jobs.');
    }

    public function editPrinter(?int $id = null): void
    {
        $printer = $id ? Printer::findOrFail($id) : null;
        $this->printerId = $printer?->id;
        $this->printerName = (string) $printer?->name;
        $this->printerConnection = $printer?->connection->value ?? 'network';
        $this->printerAddress = (string) $printer?->address;
        $this->printerPaper = (string) ($printer?->paper_mm ?? 80);
        $this->printerStation = (string) ($printer?->kitchen_station_id ?? '');
        $this->printsTickets = $printer?->prints_tickets ?? true;
        $this->printsReceipts = $printer?->prints_receipts ?? false;
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'printer-form');
    }

    public function savePrinter(): void
    {
        try {
            PrintAgents::savePrinter(Auth::user()->shop_id, [
                'name' => $this->printerName, 'connection' => $this->printerConnection, 'address' => $this->printerAddress, 'paper_mm' => $this->printerPaper,
                'kitchen_station_id' => $this->printerStation, 'prints_tickets' => $this->printsTickets, 'prints_receipts' => $this->printsReceipts,
            ], $this->printerId ? Printer::findOrFail($this->printerId) : null);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'printer-form');
        $this->toastSuccess('Printer saved.');
    }

    public function testPrint(int $id): void
    {
        PrintJobs::test(Printer::findOrFail($id));
        $this->toastSuccess('Test print sent to the queue. The agent prints it within a few seconds.');
    }

    public function removePrinter(int $id): void
    {
        Printer::findOrFail($id)->update(['is_active' => false]);
        $this->toastSuccess('Printer switched off.');
    }

    public function retry(int $id): void
    {
        try {
            PrintJobs::retry(PrintJob::findOrFail($id));
            $this->toastSuccess('Queued again.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function with(): array
    {
        return [
            'agents' => PrintAgent::query()->whereNull('revoked_at')->orderBy('name')->get(),
            'printers' => Printer::query()->with('station')->orderByDesc('is_active')->orderBy('name')->get(),
            'stations' => KitchenStation::query()->orderBy('name')->get(),
            'jobs' => PrintJob::query()->with('printer')->latest('id')->limit(15)->get(),
            'download' => config('printing.agent_download_url'),
            'connections' => PrinterConnection::cases(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header :back="route('food-setup.index')" back-label="Food Setup" subtitle="Kitchen tickets and bills straight to your thermal printers, with no browser window">Printers</x-ui.page-header>
    </x-slot>

    <div class="grid gap-4 lg:grid-cols-2">
        <x-ui.card data-agents>
            <h2 class="text-base font-bold text-ink">Print agent</h2>
            <p class="mt-1 text-sm text-ink-muted">A small Windows program on the computer your printers are connected to. It calls out to us for print jobs; nothing on your network is opened.
                @if ($download)
                    <a href="{{ $download }}" class="font-semibold text-link" data-agent-download>Download it</a>.
                @else
                    Ask support for the download.
                @endif
            </p>
            <ul class="mt-3 divide-y divide-line text-sm">
                @foreach ($agents as $agent)
                    <li wire:key="agent-{{ $agent->id }}" class="flex items-center justify-between py-2">
                        <span class="text-ink">{{ $agent->name }} <span class="text-xs text-ink-faint">{{ $agent->token_prefix }}… · {{ $agent->isOnline() ? 'online' : ($agent->last_seen_at ? 'last seen '.$agent->last_seen_at->diffForHumans() : 'not connected yet') }}</span></span>
                        <x-ui.button size="sm" variant="ghost" wire:click="revoke({{ $agent->id }})" confirm="Switch off {{ $agent->name }}? It stops printing until it gets a new token.">Switch off</x-ui.button>
                    </li>
                @endforeach
            </ul>
            @if ($newToken)
                <div class="mt-3 rounded-xl border border-warning/20 bg-warning-soft p-3 text-sm text-warning" data-new-token>
                    Copy this token now; it isn't shown again. On the computer, run:<br>
                    <code class="break-all text-xs">HisabPrintAgent setup {{ url('/') }} {{ $newToken }}</code>
                </div>
            @endif
            <form wire:submit="addAgent" class="mt-3 flex gap-2">
                <x-ui.input wire:model="agentName" aria-label="Computer name" placeholder="Kitchen PC" />
                <x-ui.button type="submit" variant="secondary">Add agent</x-ui.button>
            </form>
            <x-ui.error :messages="$errors->get('agentName')" />
        </x-ui.card>

        <x-ui.card data-printers>
            <div class="flex items-center justify-between"><h2 class="text-base font-bold text-ink">Printers</h2><x-ui.button size="sm" variant="secondary" wire:click="editPrinter" data-add-printer>Add Printer</x-ui.button></div>
            <ul class="mt-2 divide-y divide-line text-sm">
                @forelse ($printers as $printer)
                    <li wire:key="printer-{{ $printer->id }}" class="flex items-center justify-between gap-2 py-2">
                        <span class="{{ $printer->is_active ? 'text-ink' : 'text-ink-faint line-through' }}">{{ $printer->name }}
                            <span class="block text-xs text-ink-faint">{{ $printer->address }} · {{ $printer->paper_mm }}mm · {{ $printer->station?->name ?? 'every station' }}{{ $printer->prints_receipts ? ' · bills' : '' }}</span></span>
                        <span class="flex gap-1">
                            <x-ui.button size="sm" variant="ghost" wire:click="testPrint({{ $printer->id }})" data-test-print="{{ $printer->id }}">Test</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="editPrinter({{ $printer->id }})">Edit</x-ui.button>
                            @if ($printer->is_active)<x-ui.button size="sm" variant="ghost" wire:click="removePrinter({{ $printer->id }})">Off</x-ui.button>@endif
                        </span>
                    </li>
                @empty
                    <li class="py-2 text-ink-faint">No printers yet. Tickets print from the browser until you add one.</li>
                @endforelse
            </ul>
        </x-ui.card>

        <div class="lg:col-span-2">
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">Latest print jobs</h2>
            @if ($jobs->isEmpty())
                <x-ui.empty-state title="Nothing printed yet" />
            @else
                <x-ui.table :headers="['When', 'What', 'Printer', 'Status', '']" data-jobs>
                    @foreach ($jobs as $job)
                        <tr wire:key="job-{{ $job->id }}">
                            <td class="px-4 py-2 text-sm text-ink-muted">{{ $job->created_at->timezone(\App\Services\Billing\Entitlements::TIMEZONE)->format('d M g:i a') }}</td>
                            <td class="px-4 py-2 text-sm text-ink">{{ $job->reference }}</td>
                            <td class="px-4 py-2 text-sm text-ink-muted">{{ $job->printer?->name }}</td>
                            <td class="px-4 py-2 text-sm"><x-ui.badge :variant="match ($job->status) { \App\Enums\PrintJobStatus::Printed => 'success', \App\Enums\PrintJobStatus::Failed => 'danger', default => 'info' }">{{ $job->status->label() }}</x-ui.badge>
                                @if ($job->error)<span class="block text-xs text-ink-faint">{{ $job->error }}</span>@endif</td>
                            <td class="px-4 py-2 text-right text-sm">@if ($job->status === \App\Enums\PrintJobStatus::Failed)<x-ui.button size="sm" variant="ghost" wire:click="retry({{ $job->id }})">Retry</x-ui.button>@endif</td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>
    </div>

    <x-ui.modal name="printer-form" max-width="lg">
        <form wire:submit="savePrinter" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ $printerId ? 'Edit printer' : 'Add a printer' }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Name" name="printerName" for="printerName"><x-ui.input wire:model="printerName" id="printerName" placeholder="Grill printer" /></x-ui.field>
                <x-ui.field label="Connected by" name="printerConnection" for="printerConnection">
                    <select wire:model.live="printerConnection" id="printerConnection" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink">
                        @foreach ($connections as $c)<option value="{{ $c->value }}">{{ $c->label() }}</option>@endforeach
                    </select>
                </x-ui.field>
                <x-ui.field :label="$printerConnection === 'network' ? 'IP address' : 'Name in Windows'" name="printerAddress" for="printerAddress" :help="$printerConnection === 'network' ? 'Like 192.168.1.50 (port 9100)' : 'Exactly as Settings › Printers shows it'"><x-ui.input wire:model="printerAddress" id="printerAddress" /></x-ui.field>
                <x-ui.field label="Paper" name="printerPaper" for="printerPaper">
                    <select wire:model="printerPaper" id="printerPaper" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"><option value="80">80 mm</option><option value="58">58 mm</option></select>
                </x-ui.field>
                <x-ui.field label="Prints tickets for" name="printerStation" for="printerStation">
                    <select wire:model="printerStation" id="printerStation" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink">
                        <option value="">Every station without its own printer</option>
                        @foreach ($stations as $s)<option value="{{ $s->id }}">{{ $s->name }}</option>@endforeach
                    </select>
                </x-ui.field>
            </div>
            <div class="flex flex-wrap gap-4">
                <x-ui.checkbox wire:model="printsTickets" value="1" label="Kitchen tickets" />
                <x-ui.checkbox wire:model="printsReceipts" value="1" label="Customer bills" />
            </div>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'printer-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
