{{-- My Route › Book: one customer's order, priced and saved as the office form does (BooksOrderLines). --}}
<section class="space-y-4" data-route-booking>
    {{-- Where they are as they open this customer, kept with the order they book. --}}
    <x-sales-orders.location wire:key="location-{{ $customer->id }}" />
    <div class="flex items-start justify-between gap-3">
        <div class="min-w-0">
            <h2 class="truncate text-lg font-bold text-ink">{{ $customer->displayName() }}</h2>
            @if ($customer->address)<p class="text-sm text-ink-faint">{{ $customer->address }}</p>@endif
            @if ($customer->phone)<a href="tel:{{ preg_replace('/[^\d+]/', '', $customer->phone) }}" class="text-sm font-semibold text-link">Call {{ $customer->phone }}</a>@endif
        </div>
        <button type="button" wire:click="leaveCustomer" class="shrink-0 text-sm font-semibold text-link">Other customer</button>
    </div>

    <label class="block text-sm font-semibold text-ink">Add an item
        <input type="search" wire:model.live.debounce.300ms="search" placeholder="Search products…" class="mt-1 {{ $field }}" autocomplete="off" data-route-search>
    </label>
    @if ($results->isNotEmpty())
        <ul class="divide-y divide-line overflow-hidden rounded-2xl border border-line bg-surface">
            @foreach ($results as $result)
                <li wire:key="result-{{ $result->id }}">
                    <button type="button" wire:click="add({{ $result->id }})" class="flex w-full items-center justify-between gap-3 px-4 py-3 text-left" data-route-result="{{ $result->id }}">
                        <span class="text-base text-ink">{{ $result->name }}</span><span class="shrink-0 text-xs text-ink-faint">{{ $result->stockLabel() }}</span>
                    </button>
                </li>
            @endforeach
        </ul>
    @endif

    @error('lines')<p class="text-sm font-semibold text-danger" role="alert">{{ $message }}</p>@enderror

    @foreach ($lines as $i => $line)
        @php($pack = $line['packs'][$line['level']] ?? null)
        <article wire:key="line-{{ $i }}-{{ $line['product_id'] }}" class="rounded-2xl border border-line bg-surface p-4" data-route-line>
            <div class="flex items-start justify-between gap-3">
                <p class="min-w-0 text-base font-semibold text-ink">{{ $line['name'] }}</p>
                <button type="button" wire:click="remove({{ $i }})" class="shrink-0 text-sm font-semibold text-danger" aria-label="Remove {{ $line['name'] }}">Remove</button>
            </div>
            @if ($line['packs'] !== [])
                <div class="mt-2 flex flex-wrap gap-2">
                    @foreach (['piece' => ['name' => 'Piece', 'size' => 1]] + $line['packs'] as $level => $option)
                        <button type="button" wire:click="sellAs({{ $i }}, '{{ $level }}')" @class([
                            'rounded-full px-3 py-1 text-xs font-semibold',
                            'bg-primary text-on-primary' => $line['level'] === $level,
                            'bg-surface-sunken text-ink-muted' => $line['level'] !== $level,
                        ])>{{ $option['name'] }}{{ $option['size'] > 1 ? ' of '.$option['size'] : '' }}</button>
                    @endforeach
                </div>
            @endif
            <div class="mt-3 grid grid-cols-2 gap-3">
                <div>
                    <span class="block text-xs text-ink-faint">{{ $pack ? Str::plural($pack['name']) : 'Quantity' }}</span>
                    <div class="mt-1 flex items-center gap-1">
                        <button type="button" wire:click="step({{ $i }}, -1)"
                            class="h-11 w-11 shrink-0 rounded-lg border border-line-strong text-lg font-bold text-ink"
                            aria-label="One fewer">−</button>
                        <input type="number" min="0" step="any" inputmode="decimal" wire:model.live.debounce.400ms="lines.{{ $i }}.quantity"
                            class="h-11 w-full min-w-0 rounded-lg border-line-strong bg-surface text-center text-base text-ink"
                            aria-label="Quantity of {{ $line['name'] }}">
                        <button type="button" wire:click="step({{ $i }}, 1)" class="h-11 w-11 shrink-0 rounded-lg border border-line-strong text-lg font-bold text-ink" aria-label="One more">+</button>
                    </div>
                </div>
                <label class="block text-xs text-ink-faint">{{ $pack ? 'Price per '.mb_strtolower($pack['name']) : 'Price each' }}
                    <input type="number" min="0" step="0.01" inputmode="decimal" wire:model.live.debounce.400ms="lines.{{ $i }}.unit_price" class="mt-1 h-11 {{ $field }} text-right">
                </label>
            </div>
            @error('lines.'.$i.'.quantity')<p class="mt-1 text-xs text-danger">{{ $message }}</p>@enderror
            @error('lines.'.$i.'.unit_price')<p class="mt-1 text-xs text-danger">{{ $message }}</p>@enderror
        </article>
    @endforeach

    @if ($lines !== [])
        <div class="grid grid-cols-2 gap-3">
            <label class="block text-sm font-semibold text-ink">Deliver on
                <input type="date" wire:model="deliveryDate" class="mt-1 {{ $field }}">
            </label>
            <label class="block text-sm font-semibold text-ink">Note
                <input type="text" wire:model="note" maxlength="255" class="mt-1 {{ $field }}">
            </label>
        </div>
        <div class="rounded-2xl bg-surface-sunken px-4 py-3">
            <div class="flex items-baseline justify-between">
                <span class="text-sm text-ink-muted">Order value</span>
                <b class="text-lg tabular-nums text-ink" data-route-total>Rs {{ number_format($total, 2) }}</b>
            </div>
            @if ($credit && $credit['over'])
                <p class="mt-1 text-sm font-semibold text-danger">
                    Over the credit limit: they would owe Rs {{ number_format($credit['after'], 2) }}
                    against Rs {{ number_format($credit['limit'], 2) }}.
                </p>
            @endif
        </div>
        <button type="button" wire:click="book" wire:loading.attr="disabled" class="w-full rounded-lg bg-primary px-3 py-3 text-base font-bold text-on-primary disabled:opacity-50" data-route-book>
            <span wire:loading.remove wire:target="book">Book Order</span><span wire:loading wire:target="book">Booking…</span>
        </button>
    @endif
</section>
