<?php

use App\Actions\BloodStock;
use App\Enums\BloodComponent;
use App\Enums\BloodDiscardReason;
use App\Enums\BloodGroup;
use App\Enums\BloodUnitStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\BloodUnit;
use App\Support\DoseSchedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * The blood bank's stock: in-date units on the shelf by group and component,
 * those about to expire, and every unit with its status. Units received
 * screened from a regional blood centre are entered here; expired and
 * damaged ones are thrown away with the reason.
 */
new #[Layout('layouts.app')] #[Title('Blood Bank')] class extends Component
{
    use Toasts, WithPagination;

    #[Url(except: 'shelf')]
    public string $status = 'shelf';

    #[Url(except: '')]
    public string $component = '';

    #[Url(except: '')]
    public string $group = '';

    /** @var array<string, string> */
    public array $receive = [];

    public ?int $discardId = null;
    public string $discardReason = 'damaged';
    public string $discardNote = '';

    public function updated(string $name): void
    {
        if (in_array($name, ['status', 'component', 'group'], true)) {
            $this->resetPage();
        }
    }

    public function openReceive(): void
    {
        $this->receive = ['unit_no' => '', 'component' => BloodComponent::PackedCells->value, 'blood_group' => '', 'volume_ml' => '', 'expires_at' => '',
            'received_from' => ''];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'bb-receive');
    }

    public function saveReceive(): void
    {
        try {
            $unit = BloodStock::receive(Auth::user()->shop_id, $this->receive, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => ['receive.'.$k => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'bb-receive');
        $this->toastSuccess($unit->unit_no.' is on the shelf.');
    }

    public function openDiscard(int $id): void
    {
        $this->discardId = BloodUnit::findOrFail($id)->id;
        $this->discardReason = BloodDiscardReason::Damaged->value;
        $this->discardNote = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'bb-discard');
    }

    public function discard(): void
    {
        try {
            BloodStock::discard(BloodUnit::findOrFail($this->discardId), BloodDiscardReason::from($this->discardReason), $this->discardNote, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'bb-discard');
        $this->toastSuccess('Thrown away.');
    }

    public function discardExpired(): void
    {
        $count = BloodStock::discardExpired(Auth::user()->shop_id, Auth::user());
        $this->toastSuccess($count.' expired '.str('unit')->plural($count).' thrown away.');
    }

    public function with(): array
    {
        $onShelf = BloodUnit::query()->usable()->whereNotNull('blood_group')
            ->select('component', 'blood_group', 'status', DB::raw('COUNT(*) as n'))->groupBy('component', 'blood_group', 'status')->get();
        $grid = [];

        foreach ($onShelf as $row) {
            $key = $row->blood_group->value.'|'.$row->component->value;
            $grid[$key] ??= ['free' => 0, 'held' => 0];
            $grid[$key][$row->status === BloodUnitStatus::Reserved ? 'held' : 'free'] += (int) $row->n;
        }

        $units = BloodUnit::query()->with('donation:id,donation_no')
            ->when($this->status === 'shelf', fn ($q) => $q->whereIn('status', [BloodUnitStatus::Quarantine->value, BloodUnitStatus::Available->value,
                BloodUnitStatus::Reserved->value]))
            ->when(! in_array($this->status, ['shelf', 'all'], true), fn ($q) => $q->where('status', $this->status))
            ->when($this->component !== '', fn ($q) => $q->where('component', $this->component))
            ->when($this->group !== '', fn ($q) => $q->where('blood_group', $this->group))
            ->orderBy('expires_at')->paginate(25);

        return [
            'grid' => $grid,
            'units' => $units,
            'expired' => BloodUnit::query()->whereIn('status', [BloodUnitStatus::Quarantine->value, BloodUnitStatus::Available->value, BloodUnitStatus::Reserved->value])
                ->where('expires_at', '<=', now())->count(),
            'soon' => BloodUnit::query()->usable()->where('expires_at', '<=', now()->addDays(3))->count(),
            'quarantine' => BloodUnit::query()->where('status', BloodUnitStatus::Quarantine->value)->count(),
            'discardUnit' => $this->discardId ? BloodUnit::find($this->discardId, ['id', 'unit_no']) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Units on the shelf by group, expiry, and every bag's status.">Blood bank</x-ui.page-header>
    </x-slot>
    <x-ui.module-tabs module="blood-bank" />

    <div class="mb-4 flex flex-wrap items-center justify-between gap-2">
        <p class="text-sm text-ink-muted" data-bb-totals>
            <span @class(['font-semibold text-warning' => $soon > 0])>{{ $soon }} expiring within 3 days</span> ·
            {{ $quarantine }} awaiting tests
        </p>
        <div class="flex flex-wrap gap-2">
            @if ($expired > 0)
                <x-ui.button variant="secondary" wire:click="discardExpired" confirm="Throw away every expired unit?" confirm-label="Throw away" data-discard-expired>
                    Throw away {{ $expired }} expired
                </x-ui.button>
            @endif
            <x-ui.button wire:click="openReceive" data-receive-units>Receive units</x-ui.button>
        </div>
    </div>

    <x-ui.card class="mb-6 overflow-x-auto p-0">
        <table class="min-w-full text-sm" data-bb-grid>
            <thead>
                <tr class="border-b border-line text-left text-xs text-ink-muted">
                    <th class="px-4 py-2">Group</th>
                    @foreach (BloodComponent::cases() as $c)
                        <th class="whitespace-nowrap px-3 py-2 text-right">{{ $c->short() }}</th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach (BloodGroup::cases() as $g)
                    <tr class="border-b border-line last:border-0">
                        <td class="px-4 py-2 font-semibold">{{ $g->label() }}</td>
                        @foreach (BloodComponent::cases() as $c)
                            @php($cell = $grid[$g->value.'|'.$c->value] ?? ['free' => 0, 'held' => 0])
                            <td class="whitespace-nowrap px-3 py-2 text-right" data-bb-cell="{{ $g->value }}-{{ $c->value }}">
                                <span @class(['font-semibold', 'text-ink-faint' => $cell['free'] === 0, 'text-danger' => $cell['free'] === 0 && $c->isRedCells()])>{{ $cell['free'] }}</span>
                                @if ($cell['held'] > 0)
                                    <span class="text-xs text-ink-faint">+{{ $cell['held'] }} held</span>
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
            </tbody>
        </table>
        <p class="border-t border-line px-4 py-2 text-xs text-ink-muted">
            In-date units free on the shelf; "held" are cross-matched for a patient.
            @foreach (BloodComponent::cases() as $c) {{ $c->short() }} {{ mb_strtolower($c->label()) }}@if (! $loop->last) · @endif @endforeach
        </p>
    </x-ui.card>

    <div class="mb-4 flex flex-wrap gap-3">
        <x-ui.select wire:model.live="status" aria-label="Status" class="w-48">
            <option value="shelf">On the shelf</option>
            @foreach (BloodUnitStatus::cases() as $s)
                <option value="{{ $s->value }}">{{ $s->label() }}</option>
            @endforeach
            <option value="all">Every unit</option>
        </x-ui.select>
        <x-ui.select wire:model.live="component" aria-label="Component" class="w-52">
            <option value="">Every component</option>
            @foreach (BloodComponent::cases() as $c)
                <option value="{{ $c->value }}">{{ $c->label() }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.select wire:model.live="group" aria-label="Group" class="w-36">
            <option value="">Every group</option>
            @foreach (BloodGroup::cases() as $g)
                <option value="{{ $g->value }}">{{ $g->label() }}</option>
            @endforeach
        </x-ui.select>
    </div>

    @if ($units->isEmpty())
        <x-ui.empty-state title="No units here" description="Take donations, or receive screened units from a regional blood centre." />
    @else
        <x-ui.table :headers="['Unit', 'Group', 'Expires', 'Status', 'From', '']" stack data-bb-units>
            @foreach ($units as $u)
                <x-ui.table-row wire:key="u-{{ $u->id }}">
                    <x-ui.table-cell label="Unit" primary>
                        <span class="font-semibold">{{ $u->unit_no }}</span>
                        <span class="block text-xs text-ink-faint">{{ $u->component->label() }}</span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Group">{{ $u->blood_group?->label() ?? 'Not grouped' }}</x-ui.table-cell>
                    <x-ui.table-cell label="Expires">
                        <span @class(['text-danger' => $u->isExpired(), 'text-warning' => ! $u->isExpired() && $u->expires_at->lte(now()->addDays(3))])>
                            {{ $u->expires_at->timezone(DoseSchedule::TIMEZONE)->format('d M Y') }}
                        </span>
                    </x-ui.table-cell>
                    <x-ui.table-cell label="Status">
                        <x-ui.badge :variant="$u->status->badge()">{{ $u->status->label() }}</x-ui.badge>
                        @if ($u->discard_reason)
                            <span class="block text-xs text-ink-faint">{{ $u->discard_reason->label() }}{{ $u->discard_note ? ': '.$u->discard_note : '' }}</span>
                        @endif
                    </x-ui.table-cell>
                    <x-ui.table-cell label="From">{{ $u->donation?->donation_no ?? $u->received_from }}</x-ui.table-cell>
                    <x-ui.table-cell label="" actions>
                        @if (in_array($u->status, [BloodUnitStatus::Quarantine, BloodUnitStatus::Available, BloodUnitStatus::Reserved], true))
                            <x-ui.button size="sm" variant="ghost" wire:click="openDiscard({{ $u->id }})" data-discard-unit>Throw away</x-ui.button>
                        @endif
                    </x-ui.table-cell>
                </x-ui.table-row>
            @endforeach
        </x-ui.table>
        <div class="mt-3">{{ $units->links() }}</div>
    @endif

    <x-ui.modal name="bb-receive" max-width="lg">
        <form wire:submit="saveReceive" class="space-y-4 p-6" data-receive-form>
            <h2 class="text-lg font-bold text-ink">Receive screened units</h2>
            <p class="text-sm text-ink-muted">From a regional blood centre or another bank, already grouped and screened.</p>
            <div class="grid gap-3 sm:grid-cols-2">
                <x-ui.field label="Bag / unit number" name="receive.unit_no" for="rcNo"><x-ui.input wire:model="receive.unit_no" id="rcNo" /></x-ui.field>
                <x-ui.field label="Received from" name="receive.received_from" for="rcFrom"><x-ui.input wire:model="receive.received_from" id="rcFrom" placeholder="RBC Lahore" /></x-ui.field>
                <x-ui.field label="Component" name="receive.component" for="rcComp">
                    <div wire:key="sel-receive.component-{{ $receive['component'] ?? '' }}">
                        <x-ui.select wire:model="receive.component" id="rcComp">
                            @foreach (BloodComponent::cases() as $c)
                                <option value="{{ $c->value }}">{{ $c->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="Group" name="receive.blood_group" for="rcGroup">
                    <div wire:key="sel-receive.blood_group-{{ $receive['blood_group'] ?? '' }}">
                        <x-ui.select wire:model="receive.blood_group" id="rcGroup">
                            <option value="">Choose</option>
                            @foreach (BloodGroup::cases() as $g)
                                <option value="{{ $g->value }}">{{ $g->label() }}</option>
                            @endforeach
                        </x-ui.select>
                    </div>
                </x-ui.field>
                <x-ui.field label="Expires on" name="receive.expires_at" for="rcExp"><x-ui.input type="date" wire:model="receive.expires_at" id="rcExp" /></x-ui.field>
                <x-ui.field label="Volume (ml, optional)" name="receive.volume_ml" for="rcVol"><x-ui.input type="number" wire:model="receive.volume_ml" id="rcVol" /></x-ui.field>
            </div>
            <div class="flex justify-end"><x-ui.button type="submit">Put on the shelf</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="bb-discard" max-width="md">
        <form wire:submit="discard" class="space-y-4 p-6" data-discard-form>
            <h2 class="text-lg font-bold text-ink">Throw away {{ $discardUnit?->unit_no }}</h2>
            <x-ui.field label="Why" name="discardReason" for="dsReason">
                <div wire:key="sel-discardReason-{{ $discardReason }}">
                    <x-ui.select wire:model="discardReason" id="dsReason">
                        @foreach ([BloodDiscardReason::Damaged, BloodDiscardReason::Expired, BloodDiscardReason::Other] as $r)
                            <option value="{{ $r->value }}">{{ $r->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </div>
            </x-ui.field>
            <x-ui.field label="Note" name="discardNote" for="dsNote"><x-ui.input wire:model="discardNote" id="dsNote" /></x-ui.field>
            <x-ui.error :messages="$errors->get('unit')" />
            <div class="flex justify-end"><x-ui.button type="submit" variant="danger">Throw away</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
