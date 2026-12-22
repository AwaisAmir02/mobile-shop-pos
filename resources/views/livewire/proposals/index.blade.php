<?php

use App\Actions\Enquiries;
use App\Actions\Proposals;
use App\Enums\CompanyTool;
use App\Enums\Currency;
use App\Enums\ProposalStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\Customer;
use App\Models\Proposal;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Locked;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Proposals, or scopes of work (App\Actions\Proposals): the
 * work section by section with its prices, sent as a private link. The client
 * accepts there by typing their name; an accepted one starts a project with a
 * milestone for each priced section.
 */
new #[Layout('layouts.app')] #[Title('Proposals')] class extends Component
{
    use Toasts;

    #[Url(as: 'show', except: 'open')]
    public string $show = 'open';

    #[Locked]
    public ?int $editingId = null;

    /** The enquiry a new one is made from; it stays open until the client accepts. */
    #[Locked]
    public ?int $enquiryId = null;

    // 'customer' (one of the clients) or 'new' (typed; becomes a client when the project starts).
    public string $who = 'customer';
    public string $customerId = '';
    public string $clientName = '';
    public string $clientBusiness = '';
    public string $clientPhone = '';
    public string $clientEmail = '';
    public string $title = '';
    public string $currency = '';
    public string $dueOn = '';
    public string $validUntil = '';
    public string $intro = '';
    public string $terms = '';
    /** @var list<array{title: string, body: string, amount: string}> */
    public array $sections = [];

    #[Locked]
    public ?int $viewingId = null;
    public string $projectName = '';
    public string $exchangeRate = '';

    public function mount(): void
    {
        $enquiry = Enquiries::openFor(Auth::user()->shop, request()->query('enquiry'));

        if ($enquiry !== null) {
            $this->openForm();
            $this->enquiryId = $enquiry->id;
            $this->who = $enquiry->customer_id ? 'customer' : 'new';
            $this->customerId = (string) $enquiry->customer_id;
            $this->clientName = $enquiry->name;
            $this->clientBusiness = (string) $enquiry->business_name;
            $this->clientPhone = (string) $enquiry->phone;
            $this->title = mb_substr((string) $enquiry->interest, 0, 150);
        } elseif (ctype_digit((string) request()->query('open')) && Proposal::whereKey((int) request()->query('open'))->exists()) {
            $this->view((int) request()->query('open'));
        }
    }

    public function openForm(?int $id = null): void
    {
        $this->resetErrorBag();
        $this->reset('who', 'customerId', 'clientName', 'clientBusiness', 'clientPhone', 'clientEmail', 'title', 'currency', 'dueOn', 'validUntil', 'intro', 'terms', 'enquiryId');
        $this->editingId = $id;
        $this->sections = [$this->blankSection()];

        if ($id !== null) {
            $proposal = Proposal::with('sections')->findOrFail($id);

            if (! $proposal->isOpen()) {
                $this->toastError($proposal->reference().' is '.mb_strtolower($proposal->status->label()).', so it can\'t be changed.');

                return;
            }

            $this->who = $proposal->customer_id ? 'customer' : 'new';
            $this->customerId = (string) $proposal->customer_id;
            $this->clientName = $proposal->client_name;
            $this->clientBusiness = (string) $proposal->client_business;
            $this->clientPhone = (string) $proposal->client_phone;
            $this->clientEmail = (string) $proposal->client_email;
            $this->title = $proposal->title;
            $this->currency = (string) $proposal->currency?->value;
            $this->dueOn = (string) $proposal->due_on?->toDateString();
            $this->validUntil = (string) $proposal->valid_until?->toDateString();
            $this->intro = (string) $proposal->intro;
            $this->terms = (string) $proposal->terms;
            $this->sections = $proposal->sections->map(fn ($section) => ['title' => $section->title, 'body' => (string) $section->body, 'amount' => $section->amount === null ? '' : (string) (0 + $section->amount)])->all();
        }

        $this->dispatch('close-modal', name: 'proposal-view');
        $this->dispatch('open-modal', name: 'proposal-form');
    }

    public function addSection(): void
    {
        $this->sections[] = $this->blankSection();
    }

    public function removeSection(int $i): void
    {
        unset($this->sections[$i]);
        $this->sections = array_values($this->sections);
        $this->resetErrorBag();
    }

    public function save(): void
    {
        $this->resetErrorBag();

        if ($this->who === 'customer' && $this->customerId === '') {
            $this->addError('customerId', 'Choose who it is for.');

            return;
        }

        try {
            $proposal = Proposals::save($this->editingId ? Proposal::findOrFail($this->editingId) : null, Auth::user()->shop_id, [
                'title' => $this->title,
                'customerId' => $this->who === 'customer' ? $this->customerId : null,
                'enquiryId' => $this->enquiryId,
                'clientName' => $this->clientName,
                'clientBusiness' => $this->clientBusiness,
                'clientPhone' => $this->clientPhone,
                'clientEmail' => $this->clientEmail,
                'currency' => $this->currency,
                'dueOn' => $this->dueOn,
                'validUntil' => $this->validUntil,
                'intro' => $this->intro,
                'terms' => $this->terms,
                'sections' => $this->sections,
            ], Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'proposal-form');
        $this->toastSuccess($proposal->reference().' saved.'.($this->editingId ? '' : ' Send its link to the client.'));
        $this->enquiryId = null;
        $this->view($proposal->id);
    }

    public function view(int $id): void
    {
        $proposal = Proposal::findOrFail($id);
        $this->viewingId = $id;
        $this->projectName = $proposal->title;
        $this->exchangeRate = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'proposal-view');
    }

    public function withdraw(int $id): void
    {
        $proposal = Proposal::findOrFail($id);

        try {
            Proposals::withdraw($proposal);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->dispatch('close-modal', name: 'proposal-view');
        $this->toastSuccess($proposal->reference().' withdrawn. Its link can no longer be accepted.');
    }

    public function startProject(): void
    {
        $this->resetErrorBag();

        try {
            $project = Proposals::toProject(Proposal::findOrFail((int) $this->viewingId), $this->projectName, $this->exchangeRate, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'proposal-view');
        $this->toastSuccess('Started as project '.$project->reference().'.');
    }

    protected function blankSection(): array
    {
        return ['title' => '', 'body' => '', 'amount' => ''];
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $viewing = $this->viewingId ? Proposal::with(['sections', 'project'])->find($this->viewingId) : null;
        $phone = $viewing?->client_phone ? preg_replace('/\D+/', '', (string) PhoneNumber::normalize($viewing->client_phone)) : '';

        return [
            'proposals' => Proposal::query()->with(['sections', 'project'])
                ->when($this->show === 'open', fn ($q) => $q->where('status', ProposalStatus::Open->value), fn ($q) => $q->where('status', '!=', ProposalStatus::Open->value)->limit(200))
                ->orderByDesc('number')
                ->get(),
            'customers' => Customer::query()->orderBy('name')->limit(500)->get(['id', 'name', 'business_name', 'phone']),
            'viewing' => $viewing,
            'shareUrl' => $viewing ? 'https://wa.me/'.$phone.'?text='.rawurlencode($viewing->client_name.', here is our proposal for '.$viewing->title.'. You can read and accept it here: '.$viewing->link()) : null,
            'runsProjects' => $shop->usesTool(CompanyTool::Projects),
            'formTotal' => array_sum(array_map(fn ($s) => is_numeric($s['amount'] ?? null) ? (float) $s['amount'] : 0, $this->sections)),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Say what you will do and for how much; the client accepts online">Proposals</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="show" wire:model.live="show" :options="['open' => 'Open', 'done' => 'Accepted & withdrawn']" label="Show" class="w-full max-w-sm" />
        <x-ui.button wire:click="openForm" data-new-proposal>New Proposal</x-ui.button>
    </div>

    @if ($proposals->isEmpty())
        <x-ui.empty-state title="No proposals here" :description="$show === 'open' ? 'Write what you will do for a client, section by section, then send them the link to accept.' : 'Proposals show here once a client accepts them or you withdraw them.'" />
    @else
        <x-ui.table stack :headers="['Proposal', 'For', 'Amount', 'Open until', 'Status', '']" data-proposals>
            @foreach ($proposals as $proposal)
                <tr wire:key="proposal-{{ $proposal->id }}" data-proposal="{{ $proposal->id }}">
                    <td class="ui-cell-primary px-4 py-2.5 text-sm">
                        <button type="button" wire:click="view({{ $proposal->id }})" class="text-left font-semibold text-ink hover:text-link">{{ $proposal->title }}</button>
                        <span class="block text-xs text-ink-faint">{{ $proposal->reference() }}</span>
                    </td>
                    <td data-label="For" class="px-4 py-2.5 text-sm text-ink-muted">{{ $proposal->clientLabel() }}@if (! $proposal->customer_id)<span class="block text-xs text-ink-faint">Not a client yet</span>@endif</td>
                    <td data-label="Amount" class="whitespace-nowrap px-4 py-2.5 text-sm tabular-nums text-ink">{{ $proposal->money($proposal->total()) }}</td>
                    <td data-label="Open until" class="whitespace-nowrap px-4 py-2.5 text-sm {{ $proposal->isExpired() ? 'text-danger' : 'text-ink-muted' }}">{{ $proposal->valid_until?->format('d M Y') ?? '—' }}</td>
                    <td data-label="Status" class="px-4 py-2.5 text-sm">
                        <x-ui.badge :variant="$proposal->isExpired() ? 'warning' : $proposal->status->variant()">{{ $proposal->statusLabel() }}</x-ui.badge>
                        @if ($proposal->project)
                            <a href="{{ route('projects.show', $proposal->project) }}" class="ml-1 text-xs font-semibold text-link">{{ $proposal->project->reference() }}</a>
                        @endif
                    </td>
                    <td class="ui-cell-actions px-4 py-2.5 text-right text-sm">
                        <x-ui.row-actions label="Actions for {{ $proposal->title }}">
                            <x-ui.menu-item wire:click="view({{ $proposal->id }})">Open</x-ui.menu-item>
                            @if ($proposal->isOpen())
                                <x-ui.menu-item wire:click="openForm({{ $proposal->id }})">Edit</x-ui.menu-item>
                                <x-ui.menu-divider />
                                <x-ui.menu-item danger wire:click="withdraw({{ $proposal->id }})" confirm="Withdraw {{ $proposal->reference() }}? The client can no longer read or accept it." confirm-label="Withdraw">Withdraw</x-ui.menu-item>
                            @endif
                        </x-ui.row-actions>
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="proposal-form" max-width="2xl">
        <form wire:submit="save" class="space-y-4 p-6" data-proposal-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit proposal' : 'New proposal' }}</h2>
            <x-ui.error :messages="$errors->get('proposal')" />
            @if ($enquiryId)
                <p class="text-sm text-ink-muted" data-from-enquiry="{{ $enquiryId }}">From an enquiry: it is marked won when the client accepts.</p>
            @elseif ($editingId)
                <p class="text-sm text-ink-muted">The link stays the same. The client sees your changes when they open it.</p>
            @endif
            <x-ui.field label="Title" name="title" for="proposalTitle"><x-ui.input wire:model="title" id="proposalTitle" maxlength="150" placeholder="Online store for Hamza Traders" /></x-ui.field>

            <x-ui.segmented name="proposal-who" wire:model.live="who" :options="['customer' => 'A client', 'new' => 'Someone new']" label="Who it is for" class="max-w-xs" />
            @if ($who === 'customer')
                <x-ui.field label="Client" name="customerId" for="proposalCustomer">
                    <select wire:model="customerId" id="proposalCustomer" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Choose…</option>
                        @foreach ($customers as $customer)
                            <option value="{{ $customer->id }}">{{ $customer->business_name ?: $customer->name }}{{ $customer->phone ? ' · '.$customer->phone : '' }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            @else
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Name" name="clientName" for="proposalClientName"><x-ui.input wire:model="clientName" id="proposalClientName" maxlength="120" /></x-ui.field>
                    <x-ui.field label="Business" name="clientBusiness" for="proposalClientBusiness" help="Optional"><x-ui.input wire:model="clientBusiness" id="proposalClientBusiness" maxlength="150" /></x-ui.field>
                    <x-ui.field label="Phone" name="clientPhone" for="proposalClientPhone" help="Optional"><x-ui.input wire:model="clientPhone" id="proposalClientPhone" type="tel" maxlength="50" /></x-ui.field>
                    <x-ui.field label="Email" name="clientEmail" for="proposalClientEmail" help="Optional"><x-ui.input wire:model="clientEmail" id="proposalClientEmail" type="email" maxlength="150" /></x-ui.field>
                </div>
                <p class="text-xs text-ink-faint">They join your clients when you start the project, not before.</p>
            @endif

            <div class="grid gap-3 sm:grid-cols-3">
                <x-ui.field label="Priced in" name="currency" for="proposalCurrency">
                    <select wire:model.live="currency" id="proposalCurrency" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Rupees</option>
                        @foreach (Currency::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->label() }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Work due by" name="dueOn" for="proposalDue" help="Optional"><x-ui.input wire:model="dueOn" id="proposalDue" type="date" /></x-ui.field>
                <x-ui.field label="Open until" name="validUntil" for="proposalValidUntil" help="Optional: last day to accept"><x-ui.input wire:model="validUntil" id="proposalValidUntil" type="date" /></x-ui.field>
            </div>

            <x-ui.field label="Introduction" name="intro" for="proposalIntro" help="Optional"><textarea wire:model="intro" id="proposalIntro" rows="2" maxlength="5000" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>

            <div class="space-y-3">
                <div>
                    <h3 class="text-sm font-bold text-ink">Scope</h3>
                    <p class="text-xs text-ink-faint">Each section with a price becomes a milestone you bill. Leave the price blank for text only, like what isn’t included.</p>
                </div>
                <x-ui.error :messages="$errors->get('sections')" />
                @foreach ($sections as $i => $section)
                    <div class="space-y-2 rounded-xl border border-line p-3" wire:key="section-{{ $i }}" data-proposal-section>
                        <div class="flex items-start gap-2">
                            <div class="min-w-0 flex-1"><x-ui.input wire:model="sections.{{ $i }}.title" maxlength="150" placeholder="Heading, like Design" aria-label="Section heading" /></div>
                            <div class="w-28 shrink-0 sm:w-36"><x-ui.input wire:model.blur="sections.{{ $i }}.amount" type="number" min="0" step="0.01" placeholder="{{ $currency !== '' ? $currency : 'Rs' }}" aria-label="Price" /></div>
                            @if (count($sections) > 1)
                                <x-ui.button size="sm" variant="ghost" wire:click="removeSection({{ $i }})" aria-label="Remove section">✕</x-ui.button>
                            @endif
                        </div>
                        <textarea wire:model="sections.{{ $i }}.body" rows="3" maxlength="10000" placeholder="What you will do and hand over" aria-label="Section text" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
                        <x-ui.error :messages="array_merge($errors->get('sections.'.$i.'.title'), $errors->get('sections.'.$i.'.amount'))" />
                    </div>
                @endforeach
                <div class="flex items-center justify-between gap-3">
                    <x-ui.button size="sm" variant="ghost" wire:click="addSection" data-add-section>Add a section</x-ui.button>
                    <p class="text-sm text-ink-muted">Total <span class="font-bold tabular-nums text-ink" data-form-total>{{ $currency !== '' ? $currency : 'Rs' }} {{ number_format($formTotal, 2) }}</span></p>
                </div>
            </div>

            <x-ui.field label="Terms" name="terms" for="proposalTerms" help="Optional: payment, changes, ownership of the work"><textarea wire:model="terms" id="proposalTerms" rows="3" maxlength="5000" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'proposal-form' })">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="proposal-view" max-width="xl">
        @if ($viewing)
            <div class="space-y-4 p-6" wire:key="view-{{ $viewing->id }}" data-proposal-view>
                <div>
                    <h2 class="break-words text-lg font-bold text-ink">{{ $viewing->title }}</h2>
                    <p class="text-sm text-ink-muted">{{ $viewing->reference() }} · {{ $viewing->clientLabel() }} · {{ $viewing->statusLabel() }}</p>
                </div>

                @if ($viewing->status === ProposalStatus::Accepted)
                    <dl class="grid gap-x-4 gap-y-2 rounded-xl border border-success/20 bg-success-soft p-4 text-sm sm:grid-cols-2" data-acceptance>
                        <div><dt class="text-xs text-ink-muted">Accepted by</dt><dd class="break-words font-semibold text-ink">{{ $viewing->accepted_name }}</dd></div>
                        <div><dt class="text-xs text-ink-muted">Date</dt><dd class="font-semibold text-ink">{{ $viewing->accepted_on->format('d M Y') }}</dd></div>
                        <div><dt class="text-xs text-ink-muted">Time</dt><dd class="font-semibold text-ink">{{ $viewing->accepted_at->copy()->timezone('Asia/Karachi')->format('d M Y, g:i:s A') }}</dd></div>
                        <div><dt class="text-xs text-ink-muted">IP address</dt><dd class="break-all font-semibold text-ink">{{ $viewing->accepted_ip ?? 'Not known' }}</dd></div>
                    </dl>
                @endif

                @if ($viewing->status !== ProposalStatus::Withdrawn)
                    <div>
                        <label for="proposalLink" class="text-sm font-medium text-ink-muted">{{ $viewing->isOpen() ? 'Link for the client to read and accept' : 'Client’s link, now showing it accepted' }}</label>
                        <div x-data="{ copied: false }" class="mt-1.5 flex flex-wrap items-center gap-2">
                            <input type="text" id="proposalLink" readonly value="{{ $viewing->link() }}" x-ref="link" x-on:focus="$el.select()" class="min-w-0 flex-1 basis-64 rounded-lg border-line-strong bg-surface-sunken/50 py-2 text-sm text-ink-muted" data-proposal-link>
                            <x-ui.button size="sm" variant="secondary" type="button" x-on:click="navigator.clipboard?.writeText($refs.link.value); copied = true; setTimeout(() => copied = false, 1500)">
                                <span x-show="! copied">Copy</span><span x-show="copied" x-cloak>Copied</span>
                            </x-ui.button>
                            <x-ui.button size="sm" variant="secondary" href="{{ $viewing->link() }}" target="_blank">Open</x-ui.button>
                            @if ($viewing->isOpen())
                                <x-ui.button size="sm" variant="secondary" href="{{ $shareUrl }}" target="_blank">Share on WhatsApp</x-ui.button>
                            @endif
                        </div>
                        @if ($viewing->isExpired())
                            <p class="mt-1.5 text-xs text-danger">It was open until {{ $viewing->valid_until->format('d M Y') }}. Edit it and set a later date to let them accept.</p>
                        @endif
                    </div>
                @endif

                <div class="divide-y divide-line rounded-xl border border-line text-sm">
                    @foreach ($viewing->sections as $section)
                        <div class="p-3">
                            <div class="flex justify-between gap-4"><span class="min-w-0 break-words font-semibold text-ink">{{ $section->title }}</span><span class="shrink-0 tabular-nums text-ink">{{ $section->amount !== null ? $viewing->money($section->amount) : '' }}</span></div>
                            @if ($section->body)
                                <p class="mt-1 whitespace-pre-line break-words text-ink-muted">{{ $section->body }}</p>
                            @endif
                        </div>
                    @endforeach
                    <div class="flex justify-between gap-4 p-3 font-bold text-ink"><span>Total</span><span class="tabular-nums">{{ $viewing->money($viewing->total()) }}</span></div>
                </div>

                @if ($viewing->project)
                    <p class="text-sm text-ink-muted">Started as <a href="{{ route('projects.show', $viewing->project) }}" class="font-semibold text-link">{{ $viewing->project->reference() }} · {{ $viewing->project->name }}</a>.</p>
                @elseif ($viewing->status === ProposalStatus::Accepted && $runsProjects)
                    <form wire:submit="startProject" class="space-y-3 border-t border-line pt-4" data-start-project>
                        <h3 class="text-sm font-bold text-ink">Start the project</h3>
                        <p class="text-sm text-ink-muted">Each priced section becomes a milestone, billed when you reach it.{{ $viewing->customer_id ? '' : ' '.$viewing->client_name.' joins your clients.' }}</p>
                        <div class="grid gap-3 sm:grid-cols-2">
                            <x-ui.field label="Project name" name="projectName" for="proposalProjectName"><x-ui.input wire:model="projectName" id="proposalProjectName" maxlength="150" /></x-ui.field>
                            @if ($viewing->currency)
                                <x-ui.field label="Exchange rate" name="exchangeRate" for="proposalRate" :help="'Rupees for 1 '.$viewing->currency->value.', expected'"><x-ui.input wire:model="exchangeRate" id="proposalRate" type="number" min="0" step="0.0001" /></x-ui.field>
                            @endif
                        </div>
                        <x-ui.error :messages="array_merge($errors->get('convert'), $errors->get('milestones'), $errors->get('name'))" />
                        <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="startProject">Start project</x-ui.button>
                    </form>
                @endif

                <div class="flex justify-end gap-3">
                    @if ($viewing->isOpen())
                        <x-ui.button type="button" variant="secondary" wire:click="openForm({{ $viewing->id }})">Edit</x-ui.button>
                    @endif
                    <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'proposal-view' })">Close</x-ui.button>
                </div>
            </div>
        @endif
    </x-ui.modal>
</div>
