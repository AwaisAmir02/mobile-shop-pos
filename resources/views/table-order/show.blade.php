{{--
    The guest ordering page behind a table's QR code (Food group P2,
    App\Http\Controllers\TableOrderController). No login. The cart lives in this
    browser (localStorage) until it is sent; nothing is stored for a cart never sent.
    Pay later: the bill comes from staff as for any order.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>{{ $table->name }} · {{ $shop->invoiceDisplayName() }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    @vite(['resources/css/app.css'])
</head>
<body data-app class="bg-page font-sans text-ink antialiased">
    <main class="mx-auto max-w-xl px-4 pb-32 pt-6" data-table-order>
        <x-shop.logo :shop="$shop" />
        <p class="text-sm font-semibold uppercase tracking-[0.08em] text-ink-faint">{{ $shop->invoiceDisplayName() }}</p>
        <h1 class="mt-1 text-2xl font-extrabold text-ink">Table {{ $table->name }}</h1>

        @if (! $open)
            <div class="mt-4 rounded-xl border border-warning/20 bg-warning-soft px-4 py-3 text-sm font-medium text-warning" data-not-open>Ordering opens when staff seat you at this table. Please ask a waiter.</div>
        @else
            <p class="mt-1 text-sm text-ink-faint">Choose what you'd like and send it. {{ $needsApproval ? 'A waiter confirms it before it goes to the kitchen.' : 'It goes straight to the kitchen.' }} You pay at the end, as usual.</p>
        @endif

        @foreach ($categories as $category => $items)
            <h2 class="mt-6 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">{{ $category }}</h2>
            <ul class="mt-2 divide-y divide-line rounded-2xl border border-line bg-surface">
                @foreach ($items as $item)
                    <li class="flex items-center justify-between gap-3 px-4 py-3">
                        <div>
                            <p class="font-semibold text-ink">{{ $item->name }}</p>
                            <p class="text-sm text-ink-muted">Rs {{ number_format((float) $item->price, 0) }}</p>
                            @if ($item->allergen_note)
                                <p class="text-xs text-ink-faint">Allergen note from the restaurant: {{ $item->allergen_note }}</p>
                            @endif
                        </div>
                        @if ($open)
                            <button type="button" class="rounded-full bg-primary px-4 py-1.5 text-sm font-semibold text-on-primary" data-add="{{ $item->id }}">Add</button>
                        @endif
                    </li>
                @endforeach
            </ul>
        @endforeach

        <x-shop.public-footer :shop="$shop" />
    </main>

    @if ($open)
        <div class="fixed inset-x-0 bottom-0 border-t border-line bg-surface px-4 py-3 shadow-soft" data-cart>
            <div class="mx-auto flex max-w-xl items-center justify-between gap-3">
                <div class="min-w-0 text-sm"><span class="font-bold text-ink" data-cart-count>0 items</span> <span class="text-ink-muted" data-cart-total></span>
                    <button type="button" class="ml-2 text-xs text-link" data-cart-clear>Clear</button></div>
                <button type="button" class="rounded-full bg-primary px-5 py-2 text-sm font-semibold text-on-primary disabled:opacity-50" data-send disabled>Send order</button>
            </div>
            <p class="mx-auto mt-1 max-w-xl text-sm" data-message role="status"></p>
        </div>

        <div class="fixed inset-0 hidden items-end justify-center bg-ink/40 sm:items-center" data-options-sheet>
            <div class="w-full max-w-md rounded-t-2xl bg-surface p-5 sm:rounded-2xl">
                <h3 class="text-lg font-bold text-ink" data-options-title></h3>
                <div class="mt-3 space-y-3" data-options-body></div>
                <input type="text" maxlength="150" placeholder="A note for the kitchen (optional)" class="mt-3 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink" data-options-note>
                <p class="mt-2 text-sm text-danger" data-options-error></p>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" class="rounded-full border border-line px-4 py-1.5 text-sm" data-options-cancel>Cancel</button>
                    <button type="button" class="rounded-full bg-primary px-4 py-1.5 text-sm font-semibold text-on-primary" data-options-add>Add</button>
                </div>
            </div>
        </div>

        <script>
            (() => {
                const menu = @json($menuJson);
                const key = 'hok-table-{{ $token }}';
                const byId = Object.fromEntries(menu.map((m) => [m.id, m]));
                let cart = JSON.parse(localStorage.getItem(key) || '[]');
                let picking = null;
                const $ = (s) => document.querySelector(s);
                const money = (n) => 'Rs ' + Math.round(n).toLocaleString();
                const linePrice = (l) => { const m = byId[l.menu_item_id]; if (!m) return 0; let p = m.price; m.groups.forEach((g) => g.options.forEach((o) => { if (l.option_ids.includes(o.id)) p += o.price; })); return p * l.quantity; };
                const render = () => {
                    cart = cart.filter((l) => byId[l.menu_item_id]);
                    localStorage.setItem(key, JSON.stringify(cart));
                    const count = cart.reduce((n, l) => n + l.quantity, 0);
                    $('[data-cart-count]').textContent = count + (count === 1 ? ' item' : ' items');
                    $('[data-cart-total]').textContent = count ? money(cart.reduce((n, l) => n + linePrice(l), 0)) : '';
                    $('[data-send]').disabled = count === 0;
                };
                const add = (item, optionIds, note) => {
                    const same = cart.find((l) => l.menu_item_id === item.id && JSON.stringify(l.option_ids) === JSON.stringify(optionIds) && (l.note || '') === note);
                    same ? same.quantity++ : cart.push({ menu_item_id: item.id, quantity: 1, option_ids: optionIds, note });
                    render();
                };
                document.querySelectorAll('[data-add]').forEach((b) => b.addEventListener('click', () => {
                    const item = byId[b.dataset.add];
                    if (!item.groups.length) return add(item, [], '');
                    picking = item;
                    $('[data-options-title]').textContent = item.name;
                    $('[data-options-error]').textContent = '';
                    $('[data-options-note]').value = '';
                    $('[data-options-body]').innerHTML = item.groups.map((g) => '<fieldset><legend class="text-sm font-semibold text-ink">' + g.name + (g.min ? ' (choose ' + (g.max === 1 ? 'one' : 'at least ' + g.min) + ')' : ' (optional)') + '</legend>' +
                        g.options.map((o) => '<label class="mt-1 flex items-center gap-2 text-sm text-ink-muted"><input type="' + (g.max === 1 ? 'radio' : 'checkbox') + '" name="g' + g.id + '" value="' + o.id + '"> ' + o.name + (o.price ? ' +Rs ' + o.price : '') + '</label>').join('') + '</fieldset>').join('');
                    $('[data-options-sheet]').classList.replace('hidden', 'flex');
                }));
                $('[data-options-cancel]').addEventListener('click', () => $('[data-options-sheet]').classList.replace('flex', 'hidden'));
                $('[data-options-add]').addEventListener('click', () => {
                    const ids = [];
                    for (const g of picking.groups) {
                        const chosen = [...document.querySelectorAll('[name="g' + g.id + '"]:checked')].map((i) => Number(i.value));
                        if (chosen.length < g.min || chosen.length > g.max) { $('[data-options-error]').textContent = 'Choose your ' + g.name.toLowerCase() + '.'; return; }
                        ids.push(...chosen);
                    }
                    add(picking, ids.sort((a, b) => a - b), $('[data-options-note]').value.trim());
                    $('[data-options-sheet]').classList.replace('flex', 'hidden');
                });
                $('[data-cart-clear]').addEventListener('click', () => { cart = []; render(); });
                $('[data-send]').addEventListener('click', async () => {
                    $('[data-send]').disabled = true;
                    const res = await fetch(@json(route('table-order.order', $token)), { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content }, body: JSON.stringify({ items: cart }) });
                    const body = await res.json().catch(() => ({ message: 'Something went wrong. Please ask a waiter.' }));
                    $('[data-message]').textContent = body.message;
                    if (body.ok) { cart = []; }
                    render();
                });
                render();
            })();
        </script>
    @endif
</body>
</html>
