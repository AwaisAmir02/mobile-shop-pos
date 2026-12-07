<?php

use App\Actions\StockTransfers;
use App\Livewire\Concerns\Toasts;
use App\Models\Product;
use App\Models\StockTransfer;
use App\Support\BranchContext;
use App\Support\BranchStock;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * A new stock transfer, or a draft's changes (Round B, B2): which branch sends,
 * which receives, and how much of each product. Only what the sending branch
 * holds can be added; sending takes it out of that branch's oldest batches.
 */
new #[Layout('layouts.app')] #[Title('Stock Transfer')] class extends Component
{
    use Toasts;

    public ?StockTransfer $transfer = null;

    public string $fromBranchId = '';
    public string $toBranchId = '';
    public string $note = '';
    public string $search = '';

    /** @var list<array{product_id: int, name: string, quantity: string}> */
    public array $lines = [];

    public function mount(?StockTransfer $transfer = null): void
    {
        $shopId = (int) Auth::user()->shop_id;
        abort_unless((bool) Auth::user()->shop?->branch_stock_enabled && BranchContext::current()->hasMultipleBranches($shopId), 404);

        if ($transfer?->exists) {
            abort_unless($transfer->isDraft(), 404);
            $this->transfer = $transfer;
            $this->fromBranchId = (string) $transfer->from_branch_id;
            $this->toBranchId = (string) $transfer->to_branch_id;
            $this->note = (string) $transfer->note;
            $this->lines = $transfer->lines->map(fn ($line) => ['product_id' => (int) $line->product_id, 'name' => $line->product_name, 'quantity' => (string) $line->quantity])->all();

            return;
        }

        $from = BranchContext::current()->restrictedBranchId() ?? BranchContext::current()->recordingBranchIdFor($shopId);
        $this->fromBranchId = (string) $from;
        $this->toBranchId = (string) (BranchContext::current()->branchesFor($shopId)->firstWhere('id', '!=', $from)?->id ?? '');
    }

    public function updatedFromBranchId(): void
    {
        $this->resetErrorBag();
    }

    public function addProduct(int $productId): void
    {
        $product = Product::findOrFail($productId);
        $this->search = '';

        if (collect($this->lines)->contains('product_id', $product->id)) {
            return;
        }

        $this->lines[] = ['product_id' => $product->id, 'name' => $product->name, 'quantity' => '1'];
    }

    public function removeLine(int $index): void
    {
        unset($this->lines[$index]);
        $this->lines = array_values($this->lines);
        $this->resetErrorBag();
    }

    public function save(bool $send = false): void
    {
        $this->validate([
            'fromBranchId' => ['required', 'integer'],
            'toBranchId' => ['required', 'integer'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [], ['fromBranchId' => 'sending branch', 'toBranchId' => 'receiving branch']);

        $transfer = StockTransfers::draft((int) Auth::user()->shop_id, (int) $this->fromBranchId, (int) $this->toBranchId, $this->lines, $this->note, Auth::id(), $this->transfer);

        if ($send) {
            try {
                $transfer = StockTransfers::send($transfer, Auth::id());
            } catch (ValidationException $e) {
                // The draft is saved: the transfer's own page says what stopped it.
                $this->toastError(collect($e->errors())->flatten()->first());
                $this->redirectRoute('stock-transfers.show', $transfer, navigate: true);

                return;
            }
        }

        $this->toastSuccess($transfer->reference().($send ? ' sent. It joins '.$transfer->toBranch?->name.'\'s stock once received there.' : ' saved as a draft. Nothing moves until it is sent.'));
        $this->redirectRoute('stock-transfers.show', $transfer, navigate: true);
    }

    public function with(): array
    {
        $shopId = (int) Auth::user()->shop_id;
        $from = $this->fromBranchId !== '' ? (int) $this->fromBranchId : null;
        $results = $from === null || mb_strlen(trim($this->search)) < 2 ? collect() : BranchStock::whereHeld(Product::query(), $from)
            ->where(fn ($q) => $q->where('name', 'like', '%'.trim($this->search).'%')->orWhere('barcode', trim($this->search)))
            ->orderBy('name')
            ->limit(8)
            ->get();
        $inLines = Product::query()->whereIn('id', collect($this->lines)->pluck('product_id'))->get();

        return [
            'branches' => BranchContext::current()->branchesFor($shopId),
            'restricted' => BranchContext::current()->restrictedBranchId(),
            'results' => $results,
            'held' => $from === null ? [] : BranchStock::heldMap($results->concat($inLines), $from),
            'units' => $inLines->mapWithKeys(fn (Product $product) => [$product->id => $product->unit])->all(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('stock-transfers.index') }}" back-label="Stock Transfers" subtitle="What to send, from which branch to which">{{ $transfer ? 'Change '.$transfer->reference() : 'New Transfer' }}</x-ui.page-header>
    </x-slot>

    <div class="grid grid-cols-1 gap-6 lg:grid-cols-3">
        <div class="lg:col-span-2">
            <x-ui.card title="What is going">
                <x-ui.field label="Find product" for="transferSearch" help="Only what the sending branch has in stock">
                    <x-ui.input wire:model.live.debounce.300ms="search" id="transferSearch" type="search" placeholder="Name or barcode" />
                </x-ui.field>

                @if ($results->isNotEmpty())
                    <ul class="mt-2 divide-y divide-line rounded-xl border border-line" data-transfer-results>
                        @foreach ($results as $product)
                            <li wire:key="result-{{ $product->id }}">
                                <button type="button" wire:click="addProduct({{ $product->id }})" class="flex w-full justify-between gap-3 px-3 py-2 text-left text-sm hover:bg-surface-sunken" data-add-product="{{ $product->id }}">
                                    <span class="font-semibold text-ink">{{ $product->name }}</span>
                                    <span class="text-ink-faint">{{ $product->unit->amount($held[$product->id] ?? 0) }} here</span>
                                </button>
                            </li>
                        @endforeach
                    </ul>
                @elseif (mb_strlen(trim($search)) >= 2)
                    <p class="mt-2 text-sm text-ink-faint">The sending branch has no stock of anything by that name.</p>
                @endif

                @error('lines')<p class="mt-3 text-sm text-danger">{{ $message }}</p>@enderror

                @if ($lines === [])
                    <p class="mt-5 text-sm text-ink-faint">Nothing added yet.</p>
                @else
                    <ul class="mt-5 divide-y divide-line" data-transfer-lines>
                        @foreach ($lines as $index => $line)
                            <li wire:key="line-{{ $line['product_id'] }}" class="flex flex-wrap items-center justify-between gap-3 py-3">
                                <div class="min-w-0">
                                    <p class="text-sm font-semibold text-ink">{{ $line['name'] }}</p>
                                    <p class="text-xs text-ink-faint">{{ isset($units[$line['product_id']]) ? $units[$line['product_id']]->amount($held[$line['product_id']] ?? 0) : 0 }} at the sending branch</p>
                                    @error('lines.'.$index)<p class="mt-1 text-xs text-danger">{{ $message }}</p>@enderror
                                </div>
                                <div class="flex items-center gap-2">
                                    <input type="number" min="0" step="any" wire:model="lines.{{ $index }}.quantity" aria-label="Quantity of {{ $line['name'] }} to send" class="w-24 rounded-lg border-line-strong bg-surface py-1.5 text-right text-sm text-ink focus:border-link focus:ring-link" />
                                    <x-ui.button type="button" size="sm" variant="ghost" wire:click="removeLine({{ $index }})" aria-label="Take {{ $line['name'] }} off">Remove</x-ui.button>
                                </div>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>
        </div>

        <x-ui.card title="Branches">
            <div class="space-y-4">
                @if ($restricted !== null)
                    <div class="text-sm"><span class="text-ink-faint">From</span> <span class="font-semibold text-ink">{{ $branches->firstWhere('id', $restricted)?->name }}</span></div>
                @else
                    <x-ui.field label="From" name="fromBranchId" for="transferFrom">
                        <x-ui.select wire:model.live="fromBranchId" id="transferFrom">
                            @foreach ($branches as $branch)
                                <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                @endif
                <x-ui.field label="To" name="toBranchId" for="transferTo">
                    <x-ui.select wire:model="toBranchId" id="transferTo">
                        <option value="">Choose…</option>
                        @foreach ($branches as $branch)
                            <option value="{{ $branch->id }}">{{ $branch->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Note" name="note" for="transferNote" help="Optional: what it's for, who is taking it">
                    <x-ui.input wire:model="note" id="transferNote" maxlength="500" />
                </x-ui.field>
                @error('transfer')<p class="text-sm text-danger">{{ $message }}</p>@enderror
                <div class="flex flex-col gap-2">
                    <x-ui.button type="button" wire:click="save(true)" class="w-full justify-center" data-save-send>Send Now</x-ui.button>
                    <x-ui.button type="button" variant="secondary" wire:click="save(false)" class="w-full justify-center" data-save-draft>Save as Draft</x-ui.button>
                </div>
                <p class="text-xs text-ink-faint">Sending takes the stock out of the sending branch at once. It joins the other branch when they receive it.</p>
            </div>
        </x-ui.card>
    </div>
</div>
