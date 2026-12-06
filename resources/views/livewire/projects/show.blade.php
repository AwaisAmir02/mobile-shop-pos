<?php

use App\Actions\Projects;
use App\Livewire\Concerns\Toasts;
use App\Models\Project;
use App\Models\ProjectMilestone;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * One project (Company group P1): its milestones, billing each as its own
 * invoice when it is reached, what has been billed and is still owed on
 * those invoices, and closing the project.
 */
new #[Layout('layouts.app')] #[Title('Project')] class extends Component
{
    use Toasts;

    public Project $project;

    /** @var list<array{title: string, amount: string, due_on: string}> */
    public array $unbilled = [];

    // Company group P2: a foreign project's milestone is billed at the rate on the day.
    public string $billRate = '';

    public function mount(Project $project): void
    {
        $this->project = $project;
        $this->billRate = $project->exchange_rate !== null ? rtrim(rtrim((string) $project->exchange_rate, '0'), '.') : '';
    }

    public function bill(int $milestoneId): void
    {
        try {
            $sale = Projects::billMilestone(ProjectMilestone::where('project_id', $this->project->id)->findOrFail($milestoneId), Auth::id(), $this->project->currency !== null ? $this->billRate : null);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Billed as '.$sale->invoiceNumber().'.');
    }

    public function editMilestones(): void
    {
        $this->unbilled = $this->project->milestones()->whereNull('sale_id')->get()
            ->map(fn (ProjectMilestone $m) => ['title' => $m->title, 'amount' => (string) (0 + $m->amount), 'due_on' => (string) $m->due_on?->toDateString()])->all();
        $this->unbilled[] = ['title' => '', 'amount' => '', 'due_on' => ''];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'project-milestones');
    }

    public function addMilestone(): void
    {
        $this->unbilled[] = ['title' => '', 'amount' => '', 'due_on' => ''];
    }

    public function saveMilestones(): void
    {
        try {
            Projects::saveMilestones($this->project, $this->unbilled);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'project-milestones');
        $this->toastSuccess('Milestones saved.');
    }

    public function complete(): void
    {
        $this->close(fn () => Projects::complete($this->project), 'Marked as completed.');
    }

    public function cancelProject(): void
    {
        $this->close(fn () => Projects::cancel($this->project, 'Cancelled from the project page'), 'Cancelled.');
    }

    protected function close(\Closure $action, string $done): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->project->refresh();
        $this->toastSuccess($done);
    }

    public function with(): array
    {
        return [
            'milestones' => $this->project->milestones()->with('sale')->get(),
            'figures' => Projects::figures($this->project),
            'profit' => Projects::profit($this->project),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('projects.index') }}" back-label="Projects" subtitle="{{ $project->reference() }} · {{ $project->customer?->business_name ?: $project->customer?->name }} · {{ $project->status->label() }}">{{ $project->name }}</x-ui.page-header>
    </x-slot>

    @if ($project->isActive())
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            <x-ui.button variant="secondary" wire:click="editMilestones">Change milestones</x-ui.button>
            <x-ui.button variant="secondary" wire:click="complete" confirm="Mark {{ $project->name }} as completed? Milestones not billed by then stay unbilled.">Completed</x-ui.button>
            <x-ui.button variant="ghost" wire:click="cancelProject" confirm="Cancel {{ $project->name }}? Invoices already made stay; cancel them on their own if they shouldn't stand.">Cancel project</x-ui.button>
        </div>
    @endif

    <x-ui.stat-row>
        <x-ui.stat label="Project value" :value="$project->money($figures['value'])" tone="brand" />
        <x-ui.stat label="Billed" :value="$project->money($figures['billed'])" :sub="$project->money($figures['unbilled']).' still to bill'" />
        <x-ui.stat label="Owed on its invoices" :value="$project->money($figures['due'])" />
    </x-ui.stat-row>

    @if ($project->currency && $project->isActive())
        <div class="mb-3 mt-4 flex flex-wrap items-end gap-3" data-bill-rate>
            <x-ui.field label="Today's rate" name="billRate" for="billRate" :help="'Rupees for 1 '.$project->currency->value.': the next milestone billed is booked at this'" class="sm:w-64">
                <x-ui.input wire:model="billRate" id="billRate" type="number" min="0" step="0.0001" />
            </x-ui.field>
        </div>
        <x-ui.error :messages="$errors->get('exchangeRate')" class="mb-2" />
    @endif

    <x-ui.table :headers="['Milestone', 'Due', 'Amount', 'Invoice', '']" data-milestones>
        @foreach ($milestones as $milestone)
            <tr wire:key="milestone-{{ $milestone->id }}">
                <td class="px-4 py-2.5 text-sm text-ink">{{ $milestone->title }}</td>
                <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $milestone->due_on?->format('d M Y') ?? '—' }}</td>
                <td class="px-4 py-2.5 text-sm text-ink">{{ $project->money($milestone->amount) }}</td>
                <td class="px-4 py-2.5 text-sm">
                    @if ($milestone->sale)
                        <a href="{{ route('sales.show', $milestone->sale) }}" class="font-semibold text-link">{{ $milestone->sale->invoiceNumber() }}</a>
                        <span class="block text-xs text-ink-faint">{{ $milestone->sale->amountDue() > 0 ? ($milestone->sale->currency ? $milestone->sale->currency->format(\App\Actions\ForeignPayments::foreignDue($milestone->sale)) : 'Rs '.number_format($milestone->sale->amountDue(), 2)).' due' : 'Paid' }}</span>
                    @else
                        <span class="text-ink-faint">Not billed</span>
                    @endif
                </td>
                <td class="px-4 py-2.5 text-right text-sm">
                    @if (! $milestone->isBilled() && $project->isActive())
                        <x-ui.button size="sm" wire:click="bill({{ $milestone->id }})" confirm="Bill {{ $project->money($milestone->amount) }} for {{ $milestone->title }}?" data-bill-milestone="{{ $milestone->id }}">Bill</x-ui.button>
                    @endif
                </td>
            </tr>
        @endforeach
    </x-ui.table>
    <p class="mt-3 text-xs text-ink-faint">{{ $project->currency ? 'Each milestone is billed as its own invoice in '.$project->currency->value.', booked in rupees at the rate above, with no sales tax (an export of services). A payment in '.$project->currency->value.' on the invoice keeps the rupee difference as an exchange gain or loss.' : 'Each milestone is billed as its own invoice with your sales tax, and paid like any invoice.' }} Cancelling the invoice lets you bill the milestone again.</p>

    <x-ui.card title="Profit" description="What its milestones billed (in rupees, before sales tax), less staff time at each hour's cost and the expenses tagged to it." class="mt-6" data-project-profit>
        <dl class="grid grid-cols-2 gap-4 text-sm sm:grid-cols-5">
            <div><dt class="text-ink-faint">Billed</dt><dd class="font-semibold tabular-nums text-ink">Rs {{ number_format($profit['billed'], 2) }}</dd></div>
            @if ($profit['exchange'] != 0)
                <div><dt class="text-ink-faint">Exchange {{ $profit['exchange'] > 0 ? 'gain' : 'loss' }}</dt><dd class="font-semibold tabular-nums text-ink">Rs {{ number_format($profit['exchange'], 2) }}</dd></div>
            @endif
            <div><dt class="text-ink-faint">Staff time</dt><dd class="font-semibold tabular-nums text-ink">Rs {{ number_format($profit['labour'], 2) }}<span class="block text-xs font-normal text-ink-faint">{{ rtrim(rtrim(number_format($profit['hours'], 2), '0'), '.') }} hours</span></dd></div>
            <div><dt class="text-ink-faint">Expenses</dt><dd class="font-semibold tabular-nums text-ink">Rs {{ number_format($profit['expenses'], 2) }}</dd></div>
            <div><dt class="text-ink-faint">Profit</dt><dd class="font-bold tabular-nums {{ $profit['profit'] < 0 ? 'text-danger' : 'text-ink' }}">Rs {{ number_format($profit['profit'], 2) }}@if ($profit['margin'] !== null)<span class="block text-xs font-normal text-ink-faint">{{ $profit['margin'] }}% margin</span>@endif</dd></div>
        </dl>
        @if ($profit['byEmployee'] !== [])
            <x-ui.table :headers="['Staff', 'Hours', 'Cost']" class="mt-4" data-project-hours>
                @foreach ($profit['byEmployee'] as $row)
                    <tr wire:key="hours-{{ $loop->index }}">
                        <td class="px-4 py-2 text-sm text-ink">{{ $row['name'] }}</td>
                        <td class="px-4 py-2 text-sm text-ink-muted">{{ rtrim(rtrim(number_format($row['hours'], 2), '0'), '.') }}</td>
                        <td class="px-4 py-2 text-sm text-ink-muted">Rs {{ number_format($row['cost'], 2) }}</td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
        <p class="mt-3 text-sm"><a href="{{ route('timesheets.index', ['project' => $project->id]) }}" wire:navigate class="font-semibold text-link hover:underline">Timesheets for this project</a></p>
    </x-ui.card>

    <x-ui.modal name="project-milestones" max-width="2xl">
        <form wire:submit="saveMilestones" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Milestones not billed yet</h2>
            <p class="text-sm text-ink-muted">Billed milestones stay as they were billed.</p>
            @foreach ($unbilled as $i => $row)
                <div class="grid grid-cols-12 gap-2" wire:key="um-{{ $i }}">
                    <x-ui.input wire:model="unbilled.{{ $i }}.title" class="col-span-6" aria-label="Milestone" />
                    <x-ui.input wire:model="unbilled.{{ $i }}.amount" class="col-span-3" type="number" min="0" step="0.01" aria-label="Amount" />
                    <x-ui.input wire:model="unbilled.{{ $i }}.due_on" class="col-span-3" type="date" aria-label="Due" />
                    <x-ui.error class="col-span-12" :messages="array_merge($errors->get('milestones.'.$i.'.title'), $errors->get('milestones.'.$i.'.amount'))" />
                </div>
            @endforeach
            <x-ui.button size="sm" variant="ghost" wire:click="addMilestone">Add a milestone</x-ui.button>
            <x-ui.error :messages="$errors->get('milestone')" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'project-milestones' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
