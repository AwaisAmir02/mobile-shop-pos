@use('App\Enums\SalesOrderStatus')
@use('App\Support\FieldRep')

{{-- My Route › Deliveries: the stops on this person's vans in visiting order. Delivered is a plain post held and sent
     again by the page when the connection drops (window.riderStep, RepDeliveryController); a photo or a signature is required. --}}
@forelse ($sheets as $sheet)
    <section class="space-y-3" wire:key="sheet-{{ $sheet->id }}" data-route-sheet="{{ $sheet->id }}">
        <h2 class="text-sm font-bold text-ink">{{ $sheet->number() }} · {{ $sheet->load_date->format('d M') }}{{ $sheet->vehicle ? ' · '.$sheet->vehicle : '' }}</h2>
        @foreach ($stops[$sheet->id] as $order)
            @php($open = FieldRep::isWaiting($order))
            <article wire:key="stop-{{ $order->id }}-{{ $order->status->value }}" class="rounded-2xl border border-line bg-surface p-4 shadow-soft"
                x-data="{ open: null }" data-route-stop="{{ $order->id }}">
                <div class="flex items-start justify-between gap-3">
                    <div class="min-w-0">
                        <p class="text-xs font-semibold text-ink-faint">{{ $order->number() }}</p>
                        <h3 class="text-base font-bold text-ink">{{ $order->customer?->displayName() }}</h3>
                        @if ($order->customer?->address)<p class="text-sm text-ink-muted">{{ $order->customer->address }}</p>@endif
                    </div>
                    @if ($open)
                        <p class="shrink-0 text-right"><span class="block text-xs text-ink-faint">Order</span><b
                            class="tabular-nums text-ink">Rs {{ number_format((float) $order->estimated_total) }}</b></p>
                    @else
                        <x-ui.badge :variant="$order->status === SalesOrderStatus::Delivered ? 'success' : 'neutral'">{{ $order->statusLabel() }}</x-ui.badge>
                    @endif
                </div>
                @if ($order->customer?->phone)
                    <a href="tel:{{ preg_replace('/[^\d+]/', '', $order->customer->phone) }}" class="mt-2 inline-block text-sm font-semibold text-link">Call {{ $order->customer->phone }}</a>
                @endif

                @if ($open)
                    <div class="mt-4 grid grid-cols-2 gap-2" x-show="open === null">
                        <button type="button" x-on:click="open = 'yes'" class="rounded-lg bg-primary px-3 py-3 text-sm font-bold text-on-primary" data-stop-delivered>Delivered</button>
                        <button type="button" x-on:click="open = 'no'" class="rounded-lg border border-line-strong px-3 py-3 text-sm font-bold text-ink">Not Delivered</button>
                    </div>

                    <div x-show="open === 'no'" x-cloak class="mt-4 space-y-3">
                        <p class="text-sm text-ink">It comes back on the van and stays booked for another day.</p>
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" x-on:click="open = null" class="rounded-lg border border-line-strong px-3 py-3 text-sm font-bold text-ink">Back</button>
                            <button type="button" wire:click="bringBack({{ $order->id }})" class="rounded-lg bg-primary px-3 py-3 text-sm font-bold text-on-primary"
                                data-stop-bring-back>Bring it back</button>
                        </div>
                    </div>

                    <form x-show="open === 'yes'" x-cloak class="mt-4 space-y-3"
                        x-data="{ ...riderStep('{{ route('my-route.deliver', $order) }}'), signature: '' }"
                        x-on:signed="signature = $event.detail"
                        x-on:submit.prevent="send({ ...Object.fromEntries(new FormData($el)), signature })">
                        <ul class="divide-y divide-line rounded-lg border border-line">
                            @foreach ($order->lines as $line)
                                <li class="flex items-center justify-between gap-3 px-3 py-2 text-sm">
                                    <span class="min-w-0">
                                        <span class="font-semibold text-ink">{{ $line->product_name }}</span>
                                        <span class="text-ink-faint">ordered {{ $line->quantityLabel() }}</span>
                                    </span>
                                    <input type="number" name="delivered[{{ $line->id }}]" value="{{ 0 + $line->quantity }}" min="0" step="any"
                                        inputmode="decimal" class="w-20 rounded-lg border-line-strong bg-surface py-1.5 text-right text-sm text-ink"
                                        aria-label="Delivered quantity of {{ $line->product_name }}">
                                </li>
                            @endforeach
                        </ul>
                        <div class="grid grid-cols-2 gap-3">
                            <label class="block text-sm font-semibold text-ink">Money taken (Rs)<input type="number" name="collected" min="0"
                                step="0.01" inputmode="decimal" class="mt-1 {{ $field }}" placeholder="0"></label>
                            <label class="block text-sm font-semibold text-ink">Into
                                <select name="paid_from" class="mt-1 {{ $field }}">
                                    <option value="cash">Cash</option>
                                    @foreach ($accounts as $account)<option value="{{ $account->id }}">{{ $account->name }}</option>@endforeach
                                </select>
                            </label>
                        </div>
                        <label class="block text-sm font-semibold text-ink">Who took it?<input type="text" name="received_by" maxlength="120" class="mt-1 {{ $field }}" autocomplete="off"></label>
                        <div>
                            <label class="block cursor-pointer rounded-lg border border-dashed border-line-strong px-3 py-3 text-center text-sm font-semibold text-link">
                                <span x-text="photo ? 'Take the photo again' : 'Take a photo'">Take a photo</span>
                                <input type="file" accept="image/*" capture="environment" class="sr-only" x-on:change="pick($event)">
                            </label>
                            <img x-show="preview" x-bind:src="preview" alt="The photo you took" class="mt-2 max-h-48 rounded-lg">
                        </div>
                        <x-ui.signature-pad />
                        <p class="text-xs text-ink-faint">A photo or the customer's signature is needed.</p>
                        <p x-show="error" x-text="error" class="text-sm font-semibold text-danger" role="alert"></p>
                        <p x-show="waiting" class="text-sm font-semibold text-ink" role="status">No connection. Keep this page open: it's sent as soon as you're back online.</p>
                        <div class="grid grid-cols-2 gap-2">
                            <button type="button" x-on:click="open = null" x-bind:disabled="busy"
                                class="rounded-lg border border-line-strong px-3 py-3 text-sm font-bold text-ink disabled:opacity-50">Back</button>
                            <button type="submit" x-bind:disabled="busy || (! photo && signature === '')"
                                class="rounded-lg bg-primary px-3 py-3 text-sm font-bold text-on-primary disabled:opacity-50" data-stop-save><span
                                x-text="busy ? 'Saving…' : 'Save'">Save</span></button>
                        </div>
                    </form>
                @endif
            </article>
        @endforeach
    </section>
@empty
    <p class="rounded-2xl border border-line bg-surface p-4 text-sm text-ink-muted">No van is out with you. Load sheets name their salesman; yours show here once they are made.</p>
@endforelse
