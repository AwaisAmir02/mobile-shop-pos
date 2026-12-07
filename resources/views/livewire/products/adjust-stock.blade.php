<?php

use App\Actions\StockAdjustments;
use App\Enums\WriteOffReason;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Support\BatchExpiry;
use App\Support\Quantity;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

/**
 * Adjust stock on a product's page (stock-adjust permission): set the count
 * or add/take some, with a reason. App\Actions\StockAdjustments does it: a
 * write-off for less, an adjustment batch at a cost for more.
 */
new class extends Component
{
    use Toasts;

    public int $productId;

    public string $mode = 'count';

    public string $count = '';

    public string $change = '';

    public string $reason = 'count_correction';

    public string $note = '';

    public string $cost = '';

    public string $date = '';

    public bool $openOnLoad = false;

    public function mount(int $productId, bool $open = false): void
    {
        $this->productId = $productId;
        $this->openOnLoad = $open && $this->allowed();
        $this->resetForm();
    }

    protected function allowed(): bool
    {
        return Auth::user()->hasAccessTo('stock-adjust');
    }

    protected function product(): Product
    {
        return Product::findOrFail($this->productId);
    }

    /**
     * Round B: with stock kept per branch a count is one branch's (the branch
     * being worked in, Main on "All branches"): less is written off there and
     * more comes in there. Otherwise the shop's whole stock, as before.
     */
    protected function stockHere(Product $product): int|float
    {
        return \App\Support\BranchStock::held($product, \App\Support\BranchStock::sellingPool((int) $product->shop_id));
    }

    protected function branchName(Product $product): ?string
    {
        $pool = \App\Support\BranchStock::sellingPool((int) $product->shop_id);

        return $pool !== null ? \App\Models\Branch::withoutGlobalScopes()->whereKey($pool)->value('name') : null;
    }

    protected function resetForm(): void
    {
        $product = $this->product();
        $this->mode = 'count';
        $this->count = Quantity::plain($this->stockHere($product));
        $this->change = '';
        $this->reason = WriteOffReason::CountCorrection->value;
        $this->note = '';
        $cost = StockAdjustments::defaultCost($product);
        $this->cost = $cost !== null ? number_format($cost, 2, '.', '') : '';
        $this->date = BatchExpiry::today();
        $this->resetErrorBag();
    }

    /** The signed change the form describes, or null when it doesn't read as a number. */
    protected function delta(): int|float|null
    {
        $value = $this->mode === 'count' ? $this->count : $this->change;

        if (! is_numeric($value)) {
            return null;
        }

        return $this->mode === 'count'
            ? Quantity::subtract(Quantity::normalize($value), $this->stockHere($this->product()))
            : Quantity::normalize($value);
    }

    public function open(): void
    {
        abort_unless($this->allowed(), 403);
        $this->resetForm();
        $this->dispatch('open-modal', name: 'adjust-stock-'.$this->productId);
    }

    public function save(): void
    {
        abort_unless($this->allowed(), 403);
        $product = $this->product();
        $delta = $this->delta();

        if ($delta === null) {
            $this->addError($this->mode === 'count' ? 'count' : 'change', 'Enter a number.');

            return;
        }

        if ($this->mode === 'count' && Quantity::compare($this->count, 0) < 0) {
            $this->addError('count', 'Stock can\'t go below zero.');

            return;
        }

        if (Quantity::compare($delta, 0) === 0) {
            $this->addError($this->mode === 'count' ? 'count' : 'change', 'That is the stock it already has.');

            return;
        }

        $reason = WriteOffReason::tryFrom($this->reason) ?? WriteOffReason::CountCorrection;

        $this->resetErrorBag();

        try {
            StockAdjustments::adjust($product, $delta, $reason, $this->note, is_numeric($this->cost) ? (float) $this->cost : null, Auth::id(), $this->date ?: null);
        } catch (\Illuminate\Validation\ValidationException $e) {
            // The write-off and stock-in speak of "quantity"; here that is the count or the change.
            foreach ($e->errors() as $field => $messages) {
                $this->addError(in_array($field, ['quantity', 'change'], true) ? ($this->mode === 'count' ? 'count' : 'change') : $field, $messages[0]);
            }

            return;
        }

        $this->dispatch('close-modal', name: 'adjust-stock-'.$this->productId);
        $this->dispatch('stock-adjusted');
        $branch = $this->branchName($product);
        $this->toastSuccess($product->name.' now has '.$product->unit->amount($this->stockHere($product->fresh())).' in stock'.($branch ? ' at '.$branch : '').'.');
    }

    public function with(): array
    {
        $product = $this->product();
        $delta = $this->delta();
        $up = $delta !== null && Quantity::compare($delta, 0) > 0;

        return [
            'product' => $product,
            'here' => $product->unit->amount($this->stockHere($product)),
            'branchName' => $this->branchName($product),
            'allowed' => $this->allowed(),
            'delta' => $delta,
            'up' => $up,
            'reasons' => $up ? WriteOffReason::forIncrease() : WriteOffReason::offeredTo(Auth::user()->shop),
        ];
    }
}; ?>

<div>
    @if ($allowed)
        <x-ui.button type="button" variant="secondary" size="sm" wire:click="open" data-adjust-stock>Adjust stock</x-ui.button>

        <x-ui.modal name="adjust-stock-{{ $productId }}" max-width="lg" :show="$openOnLoad">
            <form wire:submit="save" class="p-6">
                <h2 class="text-lg font-semibold text-ink">Adjust stock: {{ $product->name }}</h2>
                <p class="mt-1 text-sm text-ink-faint">In stock now{{ $branchName ? ' at '.$branchName : '' }}: {{ $here }}. Less is written off from the batches that would sell next; more comes in as a batch at the cost below. Both are logged with your reason.</p>

                <div class="mt-5 space-y-5">
                    <x-ui.segmented name="mode" label="How" wire:model.live="mode" :options="['count' => 'Set the count', 'change' => 'Add or take away']" />

                    @if ($mode === 'count')
                        <x-ui.field :label="'Count now'.($product->unit->allowsDecimals() ? ' ('.$product->unit->symbol().')' : '')" name="count" for="adjustCount">
                            <x-ui.input wire:model.live.debounce.400ms="count" id="adjustCount" type="number" min="0" :step="$product->unit->inputStep()" />
                        </x-ui.field>
                    @else
                        <x-ui.field label="Change" name="change" for="adjustChange" help="Positive to add, negative to take away, e.g. -2">
                            <x-ui.input wire:model.live.debounce.400ms="change" id="adjustChange" type="number" :step="$product->unit->inputStep()" />
                        </x-ui.field>
                    @endif

                    @if ($delta !== null && \App\Support\Quantity::compare($delta, 0) !== 0)
                        <p class="text-sm font-semibold {{ $up ? 'text-success' : 'text-danger' }}" data-adjust-delta>{{ $up ? '+' : '' }}{{ \App\Support\Quantity::plain($delta) }} {{ $product->unit->symbol() }}</p>
                    @endif

                    <div class="grid grid-cols-1 gap-4 sm:grid-cols-2">
                        <x-ui.field label="Reason" name="reason" for="adjustReason">
                            <x-ui.select wire:model.live="reason" id="adjustReason">
                                @foreach ($reasons as $option)
                                    <option value="{{ $option->value }}">{{ $option->label() }}</option>
                                @endforeach
                            </x-ui.select>
                        </x-ui.field>

                        <x-ui.field label="Date" name="date" for="adjustDate">
                            <x-ui.input wire:model="date" id="adjustDate" type="date" />
                        </x-ui.field>
                    </div>

                    @if ($up)
                        <x-ui.field label="Cost each (Rs)" name="cost" for="adjustCost" help="The newest batch's cost unless you change it">
                            <x-ui.input wire:model="cost" id="adjustCost" type="number" min="0" step="0.01" />
                        </x-ui.field>
                    @endif

                    <x-ui.field label="Note" name="note" for="adjustNote" :help="$reason === 'other' ? 'Required: say what happened' : 'Optional'">
                        <x-ui.input wire:model="note" id="adjustNote" />
                    </x-ui.field>
                </div>

                <div class="mt-6 flex justify-end gap-3">
                    <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'adjust-stock-{{ $productId }}' })">Cancel</x-ui.button>
                    <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save">Save adjustment</x-ui.button>
                </div>
            </form>
        </x-ui.modal>
    @endif
</div>
