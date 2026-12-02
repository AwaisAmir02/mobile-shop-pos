{{--
    The hosted order page (App\Http\Controllers\WebsiteOrderController), built
    on the table QR page (table-order/show). No login, and it may sit in another
    site's frame. The cart lives in this browser (localStorage) until it is sent;
    prices shown here are only a guide: the server prices every line again.
    Cash on delivery (or on collection): the shop calls to confirm.
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <title>Order online · {{ $shop->invoiceDisplayName() }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    @vite(['resources/css/app.css'])
</head>
<body data-app class="bg-page font-sans text-ink antialiased">
    <main class="mx-auto max-w-xl px-4 pb-40 pt-6" data-website-order>
        <x-shop.logo :shop="$shop" />
        <p class="text-sm font-semibold uppercase tracking-[0.08em] text-ink-faint">Order online</p>
        <h1 class="mt-1 text-2xl font-extrabold text-ink">{{ $shop->invoiceDisplayName() }}</h1>
        <p class="mt-1 text-sm text-ink-muted">Choose what you'd like, then send your order. You pay cash {{ in_array('delivery', $orderTypes, true) ? 'on delivery' : 'when you collect' }}. The shop calls you to confirm the total, including any delivery charge{{ $isFood ? ' or tax' : '' }}.</p>

        @if ($items === [])
            <div class="mt-4 rounded-xl border border-warning/20 bg-warning-soft px-4 py-3 text-sm font-medium text-warning" data-nothing>Nothing is available to order right now. Please try again later.</div>
        @endif

        @foreach (collect($items)->groupBy('category') as $category => $group)
            <h2 class="mt-6 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">{{ $category }}</h2>
            <ul class="mt-2 divide-y divide-line rounded-2xl border border-line bg-surface">
                @foreach ($group as $item)
                    <li class="flex items-center justify-between gap-3 px-4 py-3">
                        <div>
                            <p class="font-semibold text-ink">{{ $item['name'] }}</p>
                            <p class="text-sm text-ink-muted">Rs {{ number_format($item['price'], 0) }}</p>
                            @if ($item['note'])
                                <p class="text-xs text-ink-faint">Allergen note from the shop: {{ $item['note'] }}</p>
                            @endif
                        </div>
                        <button type="button" class="rounded-full bg-primary px-4 py-1.5 text-sm font-semibold text-on-primary" data-add="{{ $item['kind'] }}-{{ $item['id'] }}">Add</button>
                    </li>
                @endforeach
            </ul>
        @endforeach

        @if ($items !== [])
            <form class="mt-8 space-y-3 rounded-2xl border border-line bg-surface p-4" data-details>
                <h2 class="text-base font-bold text-ink">Your details</h2>
                @if (count($orderTypes) > 1)
                    <div class="flex gap-4 text-sm text-ink" role="radiogroup" aria-label="Delivery or takeaway">
                        @foreach ($orderTypes as $type)
                            <label class="flex items-center gap-2"><input type="radio" name="order_type" value="{{ $type }}" @checked($loop->first)> {{ $type === 'delivery' ? 'Delivery' : ($isFood ? 'Takeaway' : 'Pick up from the shop') }}</label>
                        @endforeach
                    </div>
                @else
                    <input type="hidden" name="order_type" value="{{ $orderTypes[0] ?? 'delivery' }}">
                @endif
                <label class="block text-sm text-ink-muted">Your name<input name="name" required maxlength="120" autocomplete="name" class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"></label>
                <label class="block text-sm text-ink-muted">Mobile number<input name="phone" required inputmode="tel" maxlength="20" autocomplete="tel" placeholder="0300 1234567" class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"></label>
                <label class="block text-sm text-ink-muted" data-address>Delivery address<textarea name="address" maxlength="300" rows="2" autocomplete="street-address" class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"></textarea></label>
                <label class="block text-sm text-ink-muted">A note for the shop (optional)<input name="note" maxlength="300" class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"></label>
                {{-- Left empty by people; a bot fills it. --}}
                <div class="absolute -left-[9999px]" aria-hidden="true"><label>Company<input name="company" tabindex="-1" autocomplete="off"></label></div>
            </form>
        @endif

        <x-shop.public-footer :shop="$shop" />
    </main>

    @if ($items !== [])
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
                <p class="mt-2 text-sm text-danger" data-options-error></p>
                <div class="mt-4 flex justify-end gap-2">
                    <button type="button" class="rounded-full border border-line px-4 py-1.5 text-sm" data-options-cancel>Cancel</button>
                    <button type="button" class="rounded-full bg-primary px-4 py-1.5 text-sm font-semibold text-on-primary" data-options-add>Add</button>
                </div>
            </div>
        </div>

        <script>
            (() => {
                const items = @json($items);
                const key = 'hok-web-{{ $key }}';
                const byKey = Object.fromEntries(items.map((m) => [m.kind + '-' + m.id, m]));
                let cart = JSON.parse(localStorage.getItem(key) || '[]');
                let picking = null;
                const $ = (s) => document.querySelector(s);
                const form = $('[data-details]');
                const money = (n) => 'Rs ' + Math.round(n).toLocaleString();
                const linePrice = (l) => { const m = byKey[l.key]; if (!m) return 0; let p = m.price; m.groups.forEach((g) => g.options.forEach((o) => { if (l.option_ids.includes(o.id)) p += o.price; })); return p * l.quantity; };
                const type = () => (form.querySelector('[name="order_type"]:checked') || form.querySelector('[name="order_type"]')).value;
                const showAddress = () => { $('[data-address]').style.display = type() === 'delivery' ? '' : 'none'; };
                const render = () => {
                    cart = cart.filter((l) => byKey[l.key]);
                    localStorage.setItem(key, JSON.stringify(cart));
                    const count = cart.reduce((n, l) => n + l.quantity, 0);
                    $('[data-cart-count]').textContent = count + (count === 1 ? ' item' : ' items');
                    $('[data-cart-total]').textContent = count ? money(cart.reduce((n, l) => n + linePrice(l), 0)) : '';
                    $('[data-send]').disabled = count === 0;
                };
                const add = (item, optionIds) => {
                    const k = item.kind + '-' + item.id;
                    const same = cart.find((l) => l.key === k && JSON.stringify(l.option_ids) === JSON.stringify(optionIds));
                    if (same) { if (same.quantity < item.max) same.quantity++; } else { cart.push({ key: k, quantity: 1, option_ids: optionIds }); }
                    render();
                };
                document.querySelectorAll('[data-add]').forEach((b) => b.addEventListener('click', () => {
                    const item = byKey[b.dataset.add];
                    if (!item.groups.length) return add(item, []);
                    picking = item;
                    $('[data-options-title]').textContent = item.name;
                    $('[data-options-error]').textContent = '';
                    const body = $('[data-options-body]');
                    body.textContent = '';
                    item.groups.forEach((g) => {
                        const set = document.createElement('fieldset');
                        const legend = document.createElement('legend');
                        legend.className = 'text-sm font-semibold text-ink';
                        legend.textContent = g.name + (g.min ? ' (choose ' + (g.max === 1 ? 'one' : 'at least ' + g.min) + ')' : ' (optional)');
                        set.appendChild(legend);
                        g.options.forEach((o) => {
                            const label = document.createElement('label');
                            label.className = 'mt-1 flex items-center gap-2 text-sm text-ink-muted';
                            const input = document.createElement('input');
                            input.type = g.max === 1 ? 'radio' : 'checkbox';
                            input.name = 'g' + g.id;
                            input.value = o.id;
                            label.append(input, ' ' + o.name + (o.price ? ' +Rs ' + o.price : ''));
                            set.appendChild(label);
                        });
                        body.appendChild(set);
                    });
                    $('[data-options-sheet]').classList.replace('hidden', 'flex');
                }));
                $('[data-options-cancel]').addEventListener('click', () => $('[data-options-sheet]').classList.replace('flex', 'hidden'));
                $('[data-options-add]').addEventListener('click', () => {
                    const ids = [];
                    for (const g of picking.groups) {
                        const chosen = [...document.querySelectorAll('[name="g' + g.id + '"]:checked')].map((i) => Number(i.value));
                        if (chosen.length < g.min || (g.max > 0 && chosen.length > g.max)) { $('[data-options-error]').textContent = 'Choose your ' + g.name.toLowerCase() + '.'; return; }
                        ids.push(...chosen);
                    }
                    add(picking, ids.sort((a, b) => a - b));
                    $('[data-options-sheet]').classList.replace('flex', 'hidden');
                });
                form.querySelectorAll('[name="order_type"]').forEach((r) => r.addEventListener('change', showAddress));
                $('[data-cart-clear]').addEventListener('click', () => { cart = []; render(); });
                $('[data-send]').addEventListener('click', async () => {
                    $('[data-send]').disabled = true;
                    const field = (n) => (form.querySelector('[name="' + n + '"]') || {}).value || '';
                    const payload = {
                        name: field('name'), phone: field('phone'), address: field('address'), note: field('note'), company: field('company'), order_type: type(),
                        issued: {{ $issued }}, signature: @json($signature),
                        items: cart.map((l) => { const m = byKey[l.key]; return m.kind === 'menu' ? { menu_item_id: m.id, quantity: l.quantity, option_ids: l.option_ids } : { product_id: m.id, quantity: l.quantity }; }),
                    };
                    const res = await fetch(@json(route('website-order.order', $key)), { method: 'POST', headers: { 'Content-Type': 'application/json', 'Accept': 'application/json' }, body: JSON.stringify(payload) }).catch(() => null);
                    const body = res ? await res.json().catch(() => null) : null;
                    $('[data-message]').textContent = body ? body.message + (body.reference ? ' Your reference: ' + body.reference + '.' : '') : 'Something went wrong. Please call the shop.';
                    if (body && body.ok) { cart = []; }
                    render();
                });
                showAddress();
                render();
            })();
        </script>
    @endif
</body>
</html>
