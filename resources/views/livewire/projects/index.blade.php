<?php

use App\Actions\Projects;
use App\Enums\ProjectStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\Project;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * An agency's projects (Company group P1, App\Actions\Projects): each one's
 * client, milestones and what has been billed. A project is opened here or
 * from an accepted quotation; its milestones are billed on its own page.
 */
new #[Layout('layouts.app')] #[Title('Projects')] class extends Component
{
    use Toasts;

    #[Url(as: 'show', except: 'active')]
    public string $show = 'active';

    public string $customerId = '';
    public string $name = '';
    public string $startsOn = '';
    public string $dueOn = '';
    public string $note = '';
    // Company group P2: billed in a foreign currency, booked in rupees at the rate on each bill's day.
    public string $currency = '';
    public string $exchangeRate = '';
    /** @var list<array{title: string, amount: string, due_on: string}> */
    public array $milestones = [];

    public function openForm(): void
    {
        $this->reset('customerId', 'name', 'startsOn', 'dueOn', 'note', 'currency', 'exchangeRate');
        $this->milestones = [['title' => '', 'amount' => '', 'due_on' => '']];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'project-form');
    }

    public function addMilestone(): void
    {
        $this->milestones[] = ['title' => '', 'amount' => '', 'due_on' => ''];
    }

    public function save(): void
    {
        try {
            $project = Projects::create(Auth::user()->shop_id, (int) $this->customerId, $this->name, $this->startsOn ?: null, $this->dueOn ?: null, $this->note, $this->milestones, Auth::id(), $this->currency, $this->exchangeRate);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'project-form');
        $this->redirectRoute('projects.show', $project, navigate: true);
    }

    public function with(): array
    {
        return [
            'projects' => Project::query()->with(['customer', 'milestones'])
                ->when($this->show === 'active', fn ($q) => $q->where('status', ProjectStatus::Active->value), fn ($q) => $q->where('status', '!=', ProjectStatus::Active->value))
                ->orderByDesc('number')
                ->limit(200)
                ->get(),
            'customers' => Customer::query()->orderBy('name')->limit(500)->get(['id', 'name', 'business_name']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Client work billed milestone by milestone">Projects</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="show" wire:model.live="show" :options="['active' => 'Active', 'closed' => 'Completed & cancelled']" label="Show" class="max-w-md" />
        <x-ui.button wire:click="openForm" data-new-project>New Project</x-ui.button>
    </div>

    @if ($projects->isEmpty())
        <x-ui.empty-state title="No projects here" description="Start one with its client and milestones, or accept a quotation as a project." />
    @else
        <x-ui.table :headers="['Project', 'Client', 'Value', 'Billed', 'Due', '']" data-projects>
            @foreach ($projects as $project)
                @php($value = round((float) $project->milestones->sum('amount'), 2))
                @php($billed = round((float) $project->milestones->whereNotNull('sale_id')->sum('amount'), 2))
                <tr wire:key="project-{{ $project->id }}">
                    <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $project->name }}<span class="block text-xs font-normal text-ink-faint">{{ $project->reference() }} · {{ $project->status->label() }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $project->customer?->business_name ?: $project->customer?->name }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $project->money($value) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $project->money($billed) }}</td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $project->due_on?->format('d M Y') ?? '—' }}</td>
                    <td class="px-4 py-2.5 text-right text-sm"><a href="{{ route('projects.show', $project) }}" wire:navigate class="text-xs font-semibold text-link">Open</a></td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="project-form" max-width="2xl">
        <form wire:submit="save" class="space-y-4 p-6" data-project-form>
            <h2 class="text-lg font-bold text-ink">New project</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Client" name="customerId" for="projectCustomer">
                    <select wire:model="customerId" id="projectCustomer" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Choose…</option>
                        @foreach ($customers as $customer)
                            <option value="{{ $customer->id }}">{{ $customer->business_name ?: $customer->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Project name" name="name" for="projectName"><x-ui.input wire:model="name" id="projectName" placeholder="Website redesign" /></x-ui.field>
                <x-ui.field label="Starts" name="startsOn" for="projectStarts" help="Optional"><x-ui.input wire:model="startsOn" id="projectStarts" type="date" /></x-ui.field>
                <x-ui.field label="Due" name="dueOn" for="projectDue" help="Optional"><x-ui.input wire:model="dueOn" id="projectDue" type="date" /></x-ui.field>
                <x-ui.field label="Billed in" name="currency" for="projectCurrency" help="A foreign client: no sales tax, booked in rupees at each bill's rate">
                    <select wire:model.live="currency" id="projectCurrency" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link" data-project-currency>
                        <option value="">Pakistani rupee (PKR)</option>
                        @foreach (\App\Enums\Currency::options() as $code => $label)
                            <option value="{{ $code }}">{{ $label }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                @if ($currency !== '')
                    <x-ui.field label="Exchange rate" name="exchangeRate" for="projectRate" :help="'Rupees for 1 '.$currency.', expected'"><x-ui.input wire:model="exchangeRate" id="projectRate" type="number" min="0" step="0.0001" /></x-ui.field>
                @endif
            </div>
            <div class="space-y-2">
                <h3 class="text-sm font-semibold text-ink">Milestones</h3>
                <x-ui.error :messages="$errors->get('milestones')" />
                @foreach ($milestones as $i => $row)
                    <div class="grid grid-cols-12 gap-2" wire:key="pm-{{ $i }}">
                        <x-ui.input wire:model="milestones.{{ $i }}.title" class="col-span-6" placeholder="Design approved" aria-label="Milestone" />
                        <x-ui.input wire:model="milestones.{{ $i }}.amount" class="col-span-3" type="number" min="0" step="0.01" placeholder="{{ $currency !== '' ? $currency : 'Rs' }}" aria-label="Amount" />
                        <x-ui.input wire:model="milestones.{{ $i }}.due_on" class="col-span-3" type="date" aria-label="Due" />
                        <x-ui.error class="col-span-12" :messages="array_merge($errors->get('milestones.'.$i.'.title'), $errors->get('milestones.'.$i.'.amount'), $errors->get('milestones.'.$i.'.due_on'))" />
                    </div>
                @endforeach
                <x-ui.button size="sm" variant="ghost" wire:click="addMilestone">Add a milestone</x-ui.button>
            </div>
            <x-ui.field label="Note" name="note" for="projectNote" help="Optional"><textarea wire:model="note" id="projectNote" rows="2" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'project-form' })">Cancel</x-ui.button><x-ui.button type="submit">Start project</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
