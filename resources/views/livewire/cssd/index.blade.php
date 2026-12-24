<?php

use App\Actions\SterileSupply;
use App\Enums\CycleResult;
use App\Enums\SterilizationMethod;
use App\Livewire\Concerns\Toasts;
use App\Models\OperationTheatre;
use App\Models\SterilePack;
use App\Models\SterileSet;
use App\Models\SterilizationCycle;
use App\Models\Ward;
use App\Support\DoseSchedule;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Livewire\WithPagination;

/**
 * The sterile supply department: instrument sets, the sterilizer loads they
 * went through and who ran and checked them, the sterile packs on the shelf,
 * and which ward or theatre each pack went to until it comes back.
 */
new #[Layout('layouts.app')] #[Title('CSSD')] class extends Component
{
    use Toasts, WithPagination;

    public const TABS = ['store' => 'On the shelf', 'loads' => 'Loads', 'out' => 'Sent out', 'sets' => 'Sets'];

    #[Url(except: 'store')]
    public string $show = 'store';

    public ?int $setId = null;
    /** @var array<string, mixed> */
    public array $setForm = [];

    public string $method = '';
    public string $machine = '';
    public string $runAt = '';
    /** @var list<string> */
    public array $setIds = [];

    public ?int $cycleId = null;
    public string $result = '';
    public string $note = '';

    public ?int $packId = null;
    public string $destination = '';
    public string $elsewhere = '';

    public function mount(): void
    {
        $this->show = array_key_exists($this->show, self::TABS) ? $this->show : 'store';
    }

    public function updatedShow(): void
    {
        $this->show = array_key_exists($this->show, self::TABS) ? $this->show : 'store';
        $this->resetPage();
    }

    public function openSet(?int $id = null): void
    {
        $set = $id !== null ? SterileSet::findOrFail($id) : null;
        $this->setId = $set?->id;
        $this->setForm = ['code' => (string) $set?->code, 'name' => (string) $set?->name, 'contents' => (string) $set?->contents,
            'shelf_days' => (string) ($set?->shelf_days ?? 30), 'is_active' => $set?->is_active ?? true];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cssd-set');
    }

    public function saveSet(): void
    {
        $this->attempt(fn () => SterileSupply::saveSet(Auth::user()->shop_id, $this->setForm, $this->setId ? SterileSet::findOrFail($this->setId) : null),
            'Set saved.', 'cssd-set', 'setForm.');
    }

    public function openLoad(): void
    {
        $this->method = SterilizationMethod::Steam->value;
        $this->machine = '';
        $this->runAt = now(DoseSchedule::TIMEZONE)->format('Y-m-d\TH:i');
        $this->setIds = [];
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cssd-load');
    }

    public function runLoad(): void
    {
        $this->attempt(fn () => SterileSupply::runCycle(Auth::user()->shop_id, SterilizationMethod::from($this->method), $this->machine, $this->runAt,
            array_map('intval', $this->setIds), Auth::user()), 'Load recorded. Check its indicators when it comes out.', 'cssd-load');
    }

    public function openCheck(int $id): void
    {
        $this->cycleId = SterilizationCycle::findOrFail($id)->id;
        $this->result = '';
        $this->note = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cssd-check');
    }

    public function check(): void
    {
        $result = CycleResult::tryFrom($this->result);

        if ($result === null) {
            $this->addError('result', 'Did it pass or fail?');

            return;
        }

        $this->attempt(fn () => SterileSupply::check(SterilizationCycle::findOrFail($this->cycleId), $result, $this->note, Auth::user()),
            $result === CycleResult::Passed ? 'Passed: its packs are on the shelf.' : 'Failed: run those sets again.', 'cssd-check');
    }

    public function openIssue(int $id): void
    {
        $this->packId = SterilePack::findOrFail($id)->id;
        $this->destination = '';
        $this->elsewhere = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'cssd-issue');
    }

    public function issue(): void
    {
        [$kind, $id] = array_pad(explode(':', $this->destination, 2), 2, null);

        $this->attempt(fn () => SterileSupply::issue(SterilePack::findOrFail($this->packId), $kind === 'ward' ? (int) $id : null, $kind === 'ot' ? (int) $id : null,
            $kind === 'other' ? $this->elsewhere : null, Auth::user()), 'Pack sent.', 'cssd-issue');
    }

    public function returned(int $id): void
    {
        $this->attempt(fn () => SterileSupply::returned(SterilePack::findOrFail($id)), 'Back in CSSD: put it through the next load.');
    }

    protected function attempt(callable $action, string $message, ?string $modal = null, string $prefix = ''): void
    {
        $this->resetErrorBag();

        try {
            $action();
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [$prefix.$k => $m])->all());
            collect($e->errors())->only('pack')->flatten()->each(fn ($m) => $this->toastError($m));

            return;
        }

        if ($modal !== null) {
            $this->dispatch('close-modal', name: $modal);
        }

        $this->toastSuccess($message);
    }

    public function with(): array
    {
        $packs = SterilePack::query()->with('set:id,code,name', 'cycle:id,cycle_no,method,run_at');
        $latest = fn ($q) => $q->whereNotExists(fn ($n) => $n->from('sterile_packs as newer')
            ->whereColumn('newer.sterile_set_id', 'sterile_packs.sterile_set_id')->whereColumn('newer.id', '>', 'sterile_packs.id'));

        return [
            'shelf' => $this->show === 'store'
                ? $packs->clone()->whereNull('issued_at')->tap($latest)
                    ->whereHas('cycle', fn ($q) => $q->where('result', CycleResult::Passed->value))->orderBy('sterile_until')->get()
                : collect(),
            'cycles' => $this->show === 'loads'
                ? SterilizationCycle::query()->with('packs.set:id,code', 'user:id,name', 'checker:id,name')
                    ->orderByRaw("result = 'pending' desc")->latest('run_at')->paginate(25)
                : null,
            'out' => $this->show === 'out'
                ? $packs->clone()->with('ward:id,name', 'theatre:id,name', 'issuer:id,name')->whereNotNull('issued_at')->whereNull('returned_at')
                    ->orderBy('issued_at')->get()
                : collect(),
            'sets' => $this->show === 'sets' ? SterileSet::query()->orderByDesc('is_active')->orderBy('code')->get() : collect(),
            'loadable' => SterileSet::query()->where('is_active', true)
                ->whereDoesntHave('packs', fn ($q) => $q->whereNotNull('issued_at')->whereNull('returned_at'))->orderBy('code')->get(['id', 'code', 'name']),
            'wards' => $this->packId ? Ward::query()->orderBy('sort_order')->orderBy('name')->get(['id', 'name']) : collect(),
            'theatres' => $this->packId ? OperationTheatre::query()->where('is_active', true)->orderBy('name')->get(['id', 'name']) : collect(),
            'today' => now(DoseSchedule::TIMEZONE)->startOfDay(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="What was sterilized, by whom and when, and where each pack went.">CSSD</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-center justify-between gap-3">
        <x-ui.segmented wire:model.live="show" name="show" label="Show" :options="$this::TABS" class="w-full sm:w-[28rem]" />
        <div class="flex gap-2">
            @if ($show === 'sets')
                <x-ui.button variant="secondary" wire:click="openSet" data-new-set>Add a set</x-ui.button>
            @endif
            <x-ui.button wire:click="openLoad" data-new-load>Record a load</x-ui.button>
        </div>
    </div>

    @include('livewire.cssd.partials.' . $show)
    @include('livewire.cssd.partials.modals')
</div>
