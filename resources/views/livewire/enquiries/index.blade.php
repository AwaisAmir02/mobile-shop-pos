<?php

use App\Actions\Enquiries;
use App\Enums\CompanyTool;
use App\Enums\EnquiryOutcome;
use App\Enums\EnquirySource;
use App\Enums\EnquiryStatus;
use App\Enums\WholesaleTool;
use App\Livewire\Concerns\Toasts;
use App\Models\DeliveryRoute;
use App\Models\Enquiry;
use App\Models\User;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Enquiries (SharedTool::Enquiries, App\Actions\Enquiries): people who asked
 * before buying, followed up until they are won or lost. Won opens the
 * business's own first document, made the usual way on its own screen
 * (a quotation, an admission, a membership on the bill) or, for a
 * distributor, puts the new shop on a route right here.
 */
new #[Layout('layouts.app')] #[Title('Enquiries')] class extends Component
{
    use Toasts;

    #[Url(as: 'show', except: 'open')]
    public string $show = 'open';

    #[Url(as: 'q', except: '')]
    public string $search = '';

    #[Url(except: false)]
    public bool $mine = false;

    public ?int $editingId = null;
    public string $name = '';
    public string $businessName = '';
    public string $phone = '';
    public string $interest = '';
    public string $source = 'walk_in';
    public string $routeId = '';
    public string $assignedTo = '';
    public string $nextFollowUpOn = '';
    public string $note = '';

    public ?int $followingId = null;
    public string $followUpNote = '';
    public string $followUpNext = '';

    public ?int $losingId = null;
    public string $lostReason = '';

    public ?int $routingId = null;
    public string $convertRouteId = '';

    public function openForm(?int $id = null): void
    {
        $this->resetErrorBag();
        $this->editingId = $id;

        if ($id === null) {
            $this->reset('name', 'businessName', 'phone', 'interest', 'routeId', 'note');
            $this->source = EnquirySource::WalkIn->value;
            $this->assignedTo = (string) Auth::id();
            $this->nextFollowUpOn = now('Asia/Karachi')->addDays(2)->toDateString();
        } else {
            $enquiry = Enquiry::findOrFail($id);
            $this->name = $enquiry->name;
            $this->businessName = (string) $enquiry->business_name;
            $this->phone = (string) $enquiry->phone;
            $this->interest = (string) $enquiry->interest;
            $this->source = $enquiry->source->value;
            $this->routeId = (string) $enquiry->route_id;
            $this->assignedTo = (string) $enquiry->assigned_to;
            $this->nextFollowUpOn = (string) $enquiry->next_follow_up_on?->toDateString();
            $this->note = (string) $enquiry->note;
        }

        $this->dispatch('open-modal', name: 'enquiry-form');
    }

    public function save(): void
    {
        $this->resetErrorBag();
        $shop = Auth::user()->shop;

        try {
            $enquiry = Enquiries::save($this->editingId ? Enquiry::findOrFail($this->editingId) : null, $shop, [
                'name' => $this->name,
                'business_name' => $this->businessName,
                'phone' => $this->phone,
                'interest' => $this->interest,
                'source' => $this->source,
                'route_id' => $shop->usesTool(WholesaleTool::Routes) ? $this->routeId : null,
                'assigned_to' => $this->assignedTo,
                'next_follow_up_on' => $this->nextFollowUpOn,
                'note' => $this->note,
            ], Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($messages, $key) => [self::FIELDS[$key] ?? $key => $messages])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'enquiry-form');
        $this->toastSuccess($enquiry->reference().' saved.');
    }

    /** Action field => this form's property, so each error shows under its own field. */
    private const FIELDS = ['business_name' => 'businessName', 'route_id' => 'routeId', 'assigned_to' => 'assignedTo', 'next_follow_up_on' => 'nextFollowUpOn'];

    public function openFollowUp(int $id): void
    {
        $enquiry = Enquiry::findOrFail($id);
        $this->followingId = $enquiry->id;
        $this->followUpNote = '';
        $this->followUpNext = now('Asia/Karachi')->addDays(3)->toDateString();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'enquiry-follow-up');
    }

    public function saveFollowUp(): void
    {
        $this->resetErrorBag();
        try {
            Enquiries::followUp(Enquiry::findOrFail((int) $this->followingId), $this->followUpNote, $this->followUpNext ?: null, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($messages, $key) => [['note' => 'followUpNote', 'next_follow_up_on' => 'followUpNext'][$key] ?? $key => $messages])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'enquiry-follow-up');
        $this->toastSuccess($this->followUpNext ? 'Noted. Next follow-up '.\Illuminate\Support\Carbon::parse($this->followUpNext)->format('d M').'.' : 'Noted.');
    }

    public function openLost(int $id): void
    {
        $this->losingId = Enquiry::findOrFail($id)->id;
        $this->lostReason = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'enquiry-lost');
    }

    public function markLost(): void
    {
        $this->resetErrorBag();
        try {
            Enquiries::lose(Enquiry::findOrFail((int) $this->losingId), $this->lostReason);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'enquiry-lost');
        $this->toastSuccess('Marked as lost.');
    }

    public function reopen(int $id): void
    {
        $this->attempt(fn () => Enquiries::reopen(Enquiry::findOrFail($id)), 'Open again.');
    }

    public function delete(int $id): void
    {
        $this->attempt(fn () => Enquiries::delete(Enquiry::findOrFail($id)), 'Deleted.');
    }

    /**
     * Won: opens the business's own screen for its first document, with this
     * enquiry's contact filled in (the document wins it when it is saved),
     * or for a distributor, asks for the route.
     */
    public function convert(int $id): void
    {
        $enquiry = Enquiry::findOrFail($id);
        $outcome = Enquiries::outcomeFor(Auth::user()->shop);
        abort_unless($outcome !== null && Auth::user()->hasAccessTo(Enquiries::permissionFor($outcome)), 403);

        if (! $enquiry->isOpen()) {
            $this->toastError('This enquiry is already '.mb_strtolower($enquiry->status->label()).'.');

            return;
        }

        if ($outcome === EnquiryOutcome::RouteCustomer) {
            $this->routingId = $enquiry->id;
            $this->convertRouteId = (string) $enquiry->route_id;
            $this->resetErrorBag();
            $this->dispatch('open-modal', name: 'enquiry-route');

            return;
        }

        // A quotation and a bill need the customer first; an admission makes the family itself.
        if (in_array($outcome, [EnquiryOutcome::Quotation, EnquiryOutcome::Membership], true)) {
            Enquiries::customerFor($enquiry);
        }

        $this->redirectRoute(match ($outcome) {
            EnquiryOutcome::Quotation => 'quotations.index',
            EnquiryOutcome::Student => 'students.index',
            EnquiryOutcome::Membership => 'sales.index',
        }, ['enquiry' => $enquiry->id]);
    }

    public function addToRoute(): void
    {
        abort_unless(Auth::user()->shop->usesTool(WholesaleTool::Routes), 404);
        $this->resetErrorBag();

        try {
            $customer = Enquiries::toRoute(Enquiry::findOrFail((int) $this->routingId), (int) $this->convertRouteId);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'enquiry-route');
        $this->toastSuccess($customer->name.' is a customer now, on '.$customer->deliveryRoute?->name.'.');
    }

    protected function attempt(\Closure $action, string $done): void
    {
        try {
            $action();
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess($done);
    }

    public function with(): array
    {
        $user = Auth::user();
        $shop = $user->shop;
        $outcome = Enquiries::outcomeFor($shop);
        $term = trim($this->search);

        $enquiries = Enquiry::query()->with(['assignee', 'deliveryRoute'])
            ->when($this->mine, fn ($q) => $q->where('assigned_to', $user->id))
            ->when($term !== '', fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', "%{$term}%")->orWhere('business_name', 'like', "%{$term}%")->orWhere('phone', 'like', "%{$term}%")->orWhere('interest', 'like', "%{$term}%")))
            ->when(match ($this->show) {
                'due' => fn ($q) => $q->due()->orderBy('next_follow_up_on'),
                'won' => fn ($q) => $q->where('status', EnquiryStatus::Won->value)->latest('closed_at')->limit(200),
                'lost' => fn ($q) => $q->where('status', EnquiryStatus::Lost->value)->latest('closed_at')->limit(200),
                // Open: the next follow-up first, those with no date at the end.
                default => fn ($q) => $q->where('status', EnquiryStatus::Open->value)->orderByRaw('next_follow_up_on IS NULL')->orderBy('next_follow_up_on'),
            })
            ->orderByDesc('number')
            ->get();

        return [
            'enquiries' => $enquiries,
            'dueCount' => Enquiry::query()->dueFor($user)->count(),
            'today' => BatchExpiry::today(),
            'outcome' => $outcome,
            'canConvert' => $outcome !== null && $user->hasAccessTo(Enquiries::permissionFor($outcome)),
            // Agencies: a proposal goes out while the enquiry stays open, and wins it when the client accepts.
            'canPropose' => $shop->usesTool(CompanyTool::Proposals) && $user->hasAccessTo('sales'),
            'usesRoutes' => $shop->usesTool(WholesaleTool::Routes),
            'routes' => $shop->usesTool(WholesaleTool::Routes) ? DeliveryRoute::query()->orderBy('name')->get(['id', 'name']) : collect(),
            'staff' => User::query()->where('shop_id', $shop->id)->where('is_active', true)->orderBy('name')->get(['id', 'name']),
            'following' => $this->followingId ? Enquiry::with('followUps.user')->find($this->followingId) : null,
            'routing' => $this->routingId ? Enquiry::find($this->routingId) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Who asked before buying, and when to follow them up">Enquiries</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2" data-page-actions>
        <x-ui.segmented name="show" wire:model.live="show" :options="['due' => 'Due'.($dueCount ? ' ('.$dueCount.')' : ''), 'open' => 'Open', 'won' => 'Won', 'lost' => 'Lost']" label="Show" class="max-w-md" />
        <div class="flex flex-wrap items-center gap-3">
            <x-ui.input wire:model.live.debounce.300ms="search" type="search" placeholder="Name, phone or what about" aria-label="Search enquiries" class="w-56" />
            <label class="flex items-center gap-2 text-sm text-ink-muted"><input type="checkbox" wire:model.live="mine" class="rounded border-line-strong text-link focus:ring-link" data-mine> Mine only</label>
            <x-ui.button wire:click="openForm" data-new-enquiry>New Enquiry</x-ui.button>
        </div>
    </div>

    @if ($enquiries->isEmpty())
        <x-ui.empty-state :title="$show === 'due' ? 'No follow-ups due' : 'No enquiries here'" description="Write down everyone who asks, with when to call them back. The ones due show here and on the menu." />
    @else
        <x-ui.table :headers="['Enquiry', 'Who', 'About', 'Follow up', '']" data-enquiries>
            @foreach ($enquiries as $enquiry)
                @php($dueDate = $enquiry->next_follow_up_on?->toDateString())
                <tr wire:key="enquiry-{{ $enquiry->id }}" data-enquiry="{{ $enquiry->id }}">
                    <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $enquiry->reference() }}<span class="block text-xs font-normal text-ink-faint">{{ $enquiry->source->label() }} · {{ $enquiry->created_at->format('d M') }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink">{{ $enquiry->displayName() }}<span class="block text-xs text-ink-faint">{{ $enquiry->phone }}{{ $enquiry->deliveryRoute ? ' · '.$enquiry->deliveryRoute->name : '' }}</span></td>
                    <td class="px-4 py-2.5 text-sm text-ink-muted">{{ $enquiry->interest ?: '—' }}
                        @if ($enquiry->status === \App\Enums\EnquiryStatus::Lost)
                            <span class="block text-xs text-danger">Lost: {{ $enquiry->lost_reason }}</span>
                        @endif
                    </td>
                    <td class="px-4 py-2.5 text-sm">
                        @if ($enquiry->isOpen() && $dueDate)
                            <span @class(['text-danger font-semibold' => $dueDate < $today, 'text-warning font-semibold' => $dueDate === $today, 'text-ink-muted' => $dueDate > $today]) data-follow-up-on="{{ $dueDate }}">{{ $dueDate === $today ? 'Today' : $enquiry->next_follow_up_on->format('d M Y') }}</span>
                        @elseif ($enquiry->isOpen())
                            <span class="text-ink-faint">No date</span>
                        @else
                            <x-ui.badge :variant="$enquiry->status === \App\Enums\EnquiryStatus::Won ? 'success' : 'neutral'">{{ $enquiry->status->label() }}</x-ui.badge>
                        @endif
                        <span class="block text-xs text-ink-faint">{{ $enquiry->assignee?->name ?? 'Anyone' }}</span>
                    </td>
                    <td class="px-4 py-2.5 text-right text-sm">
                        @if ($enquiry->isOpen())
                            <x-ui.button size="sm" variant="ghost" wire:click="openFollowUp({{ $enquiry->id }})" data-follow-up="{{ $enquiry->id }}">Follow up</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="openForm({{ $enquiry->id }})">Edit</x-ui.button>
                            @if ($canPropose)
                                <x-ui.button size="sm" variant="secondary" href="{{ route('proposals.index', ['enquiry' => $enquiry->id]) }}" wire:navigate data-propose="{{ $enquiry->id }}">Make proposal</x-ui.button>
                            @endif
                            @if ($canConvert)
                                <x-ui.button size="sm" wire:click="convert({{ $enquiry->id }})" data-convert="{{ $enquiry->id }}">{{ $outcome->actionLabel() }}</x-ui.button>
                            @endif
                            <x-ui.button size="sm" variant="ghost" wire:click="openLost({{ $enquiry->id }})" data-lose="{{ $enquiry->id }}">Lost</x-ui.button>
                        @elseif ($enquiry->status === \App\Enums\EnquiryStatus::Won)
                            @php($document = $enquiry->outcomeDocument())
                            @if ($document instanceof \App\Models\Quotation)
                                <a href="{{ route('quotations.pdf', $document) }}" class="text-xs font-semibold text-link" data-outcome>{{ $document->reference() }}</a>
                            @elseif ($document instanceof \App\Models\Proposal)
                                <a href="{{ route('proposals.index', ['open' => $document->id]) }}" class="text-xs font-semibold text-link" data-outcome>{{ $document->reference() }}</a>
                            @elseif ($document instanceof \App\Models\Student)
                                <a href="{{ route('students.show', $document) }}" class="text-xs font-semibold text-link" data-outcome>{{ $document->name }} ({{ $document->admission_no }})</a>
                            @elseif ($enquiry->customer_id)
                                <a href="{{ route('customers.show', $enquiry->customer_id) }}" class="text-xs font-semibold text-link" data-outcome>{{ $enquiry->outcome?->label() ?? 'Customer' }}</a>
                            @endif
                        @else
                            <x-ui.button size="sm" variant="ghost" wire:click="reopen({{ $enquiry->id }})" data-reopen="{{ $enquiry->id }}">Reopen</x-ui.button>
                        @endif
                        @if ($enquiry->status !== \App\Enums\EnquiryStatus::Won)
                            <x-ui.button size="sm" variant="ghost" wire:click="delete({{ $enquiry->id }})" confirm="Delete {{ $enquiry->reference() }} and its follow-ups?">Delete</x-ui.button>
                        @endif
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="enquiry-form" max-width="2xl">
        <form wire:submit="save" class="space-y-4 p-6" data-enquiry-form>
            <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit enquiry' : 'New enquiry' }}</h2>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Name" name="name" for="enqName"><x-ui.input wire:model="name" id="enqName" /></x-ui.field>
                <x-ui.field label="Phone" name="phone" for="enqPhone"><x-ui.input wire:model="phone" id="enqPhone" type="tel" /></x-ui.field>
                <x-ui.field label="Business" name="businessName" for="enqBusiness" help="Optional: their shop or company"><x-ui.input wire:model="businessName" id="enqBusiness" /></x-ui.field>
                <x-ui.field label="How they reached you" name="source" for="enqSource">
                    <select wire:model="source" id="enqSource" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        @foreach (\App\Enums\EnquirySource::cases() as $case)
                            <option value="{{ $case->value }}">{{ $case->label() }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            </div>
            <x-ui.field label="What about" name="interest" for="enqInterest" help="Optional: what they asked for"><x-ui.input wire:model="interest" id="enqInterest" /></x-ui.field>
            <div class="grid gap-3 sm:grid-cols-3">
                @if ($usesRoutes)
                    <x-ui.field label="Route" name="routeId" for="enqRoute" help="Optional: the beat they're on">
                        <select wire:model="routeId" id="enqRoute" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                            <option value="">None</option>
                            @foreach ($routes as $route)
                                <option value="{{ $route->id }}">{{ $route->name }}</option>
                            @endforeach
                        </select>
                    </x-ui.field>
                @endif
                <x-ui.field label="Follow-up by" name="assignedTo" for="enqAssigned">
                    <select wire:model="assignedTo" id="enqAssigned" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Anyone</option>
                        @foreach ($staff as $member)
                            <option value="{{ $member->id }}">{{ $member->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <x-ui.field label="Follow up on" name="nextFollowUpOn" for="enqNext" help="Optional"><x-ui.input wire:model="nextFollowUpOn" id="enqNext" type="date" /></x-ui.field>
            </div>
            <x-ui.field label="Note" name="note" for="enqNote" help="Optional"><textarea wire:model="note" id="enqNote" rows="2" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'enquiry-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="enquiry-follow-up" max-width="lg">
        <form wire:submit="saveFollowUp" class="space-y-4 p-6" data-enquiry-follow-up-form>
            <h2 class="text-lg font-bold text-ink">Follow up {{ $following?->displayName() }}</h2>
            @if ($following)
                <p class="text-sm text-ink-muted">{{ $following->phone }}{{ $following->interest ? ' · '.$following->interest : '' }}</p>
                @if ($following->note)
                    <p class="text-sm text-ink-muted">{{ $following->note }}</p>
                @endif
                @if ($following->followUps->isNotEmpty())
                    <ul class="max-h-48 space-y-2 overflow-y-auto rounded-lg border border-line p-3 text-sm" data-follow-up-history>
                        @foreach ($following->followUps as $line)
                            <li><span class="text-xs text-ink-faint">{{ $line->created_at->timezone('Asia/Karachi')->format('d M, g:i a') }} · {{ $line->user?->name ?? '—' }}</span><span class="block text-ink">{{ $line->note }}</span></li>
                        @endforeach
                    </ul>
                @endif
            @endif
            <x-ui.field label="What was said" name="followUpNote" for="fuNote"><textarea wire:model="followUpNote" id="fuNote" rows="3" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            <x-ui.field label="Next follow-up" name="followUpNext" for="fuNext" help="Leave empty for no date"><x-ui.input wire:model="followUpNext" id="fuNext" type="date" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'enquiry-follow-up' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="enquiry-lost" max-width="md">
        <form wire:submit="markLost" class="space-y-4 p-6" data-enquiry-lost-form>
            <h2 class="text-lg font-bold text-ink">Lost</h2>
            <x-ui.field label="Why" name="lostReason" for="lostReason"><x-ui.input wire:model="lostReason" id="lostReason" placeholder="Price, went elsewhere, no reply..." /></x-ui.field>
            <p class="text-xs text-ink-faint">Nothing is made. If they come back, reopen it.</p>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'enquiry-lost' })">Cancel</x-ui.button><x-ui.button type="submit">Mark as lost</x-ui.button></div>
        </form>
    </x-ui.modal>

    @if ($usesRoutes)
        <x-ui.modal name="enquiry-route" max-width="md">
            <form wire:submit="addToRoute" class="space-y-4 p-6" data-enquiry-route-form>
                <h2 class="text-lg font-bold text-ink">Add {{ $routing?->displayName() }} to a route</h2>
                <x-ui.field label="Route" name="convertRouteId" for="convertRouteId">
                    <select wire:model="convertRouteId" id="convertRouteId" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Choose…</option>
                        @foreach ($routes as $route)
                            <option value="{{ $route->id }}">{{ $route->name }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
                <p class="text-xs text-ink-faint">They become a customer (or the customer with the same phone is used), last in the route's visiting order. Set their trade price and credit on Customers.</p>
                <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'enquiry-route' })">Cancel</x-ui.button><x-ui.button type="submit">Add to route</x-ui.button></div>
            </form>
        </x-ui.modal>
    @endif
</div>
