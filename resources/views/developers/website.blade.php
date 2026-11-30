{{--
    The developer guide's share link (App\Http\Controllers\DeveloperGuideController):
    one page for whoever builds this shop's website, with its connection filled in.
    It never shows the API token or the signing secret; the owner hands those over.
    The full contract is docs/channel-api-v1.md (route developers.store-api).
--}}
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="robots" content="noindex, nofollow">
    <meta name="referrer" content="no-referrer">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>Website developer guide · {{ $shop->invoiceDisplayName() }}</title>
    <link rel="icon" href="{{ asset('favicon.ico') }}" sizes="any">
    @vite(['resources/css/app.css'])
</head>
<body data-app class="bg-page font-sans text-ink antialiased">
    <main class="mx-auto max-w-3xl space-y-8 px-4 py-10" data-website-guide>
        <header>
            <p class="text-sm font-semibold uppercase tracking-[0.08em] text-ink-faint">HisabOKitab · website developer guide</p>
            <h1 class="mt-1 text-3xl font-extrabold text-ink">{{ $shop->invoiceDisplayName() }}</h1>
            <p class="mt-2 text-ink-muted">You're building this shop's website. HisabOKitab is the one place its {{ $isFood ? 'menu, prices and what\'s finished for today' : 'products, prices and stock' }} live: your site reads them and sends orders, and never changes them. Staff accept every order{{ $isFood ? ', and an accepted one goes straight to the kitchen' : '' }}.</p>
            <dl class="mt-4 grid gap-2 rounded-2xl border border-line bg-surface p-4 text-sm sm:grid-cols-2">
                <div><dt class="text-ink-faint">Connection ID</dt><dd><code data-connection-id>{{ $connection->public_id }}</code></dd></div>
                <div><dt class="text-ink-faint">Status</dt><dd>{{ $connection->isLive() ? 'Active' : 'Paused' }}</dd></div>
            </dl>
        </header>

        <section class="space-y-3">
            <h2 class="text-xl font-bold text-ink">Two ways in</h2>
            <ol class="list-decimal space-y-2 pl-5 text-ink-muted">
                <li><strong class="text-ink">No backend (a static site, a page builder):</strong> read the public feed from the browser and send customers to the hosted order page, or put it in an iframe. Nothing secret is on the page.</li>
                <li><strong class="text-ink">Your own backend (PHP, Node, anything):</strong> use the signed API. Read the {{ $isFood ? 'menu' : 'products and stock' }} with the API token, send orders signed with the signing secret, and receive our events. Ask the shop owner for the token and secret; they're never on this page.</li>
            </ol>
        </section>

        <section class="space-y-3" data-guide-feed>
            <h2 class="text-xl font-bold text-ink">1. The public feed</h2>
            @if ($feed)
                <p class="text-ink-muted">Read-only, cached for a minute, callable from any website. No orders, no customers. Each visitor may call it about 60 times a minute.</p>
                <ul class="space-y-1 text-sm">
                    @if ($isFood)<li>Menu: <code class="break-all">{{ $feed['menu'] }}</code></li>@endif
                    <li>Products: <code class="break-all">{{ $feed['catalog'] }}</code></li>
                </ul>
                <pre class="overflow-x-auto rounded-xl border border-line bg-surface p-4 text-xs"><code>{{ $isFood ? "fetch('".$feed['menu']."')
  .then((r) => r.json())
  .then(({ data }) => {
    // data.categories, data.items: id, name, price, available, option_groups[].options[]
    data.items.filter((i) => i.available).forEach((i) => console.log(i.name, i.price));
  });" : "fetch('".$feed['catalog']."')
  .then((r) => r.json())
  .then(({ data }) => {
    // data.products: id, name, price, available, image_url
    data.products.filter((p) => p.available > 0).forEach((p) => console.log(p.name, p.price));
  });" }}</code></pre>
            @else
                <p class="text-ink-muted">The shop hasn't turned the public feed on yet. Ask the owner to turn it on in Settings › Integrations › Online Store.</p>
            @endif
        </section>

        <section class="space-y-3" data-guide-order-page>
            <h2 class="text-xl font-bold text-ink">The hosted order page</h2>
            @if ($orderPage)
                <p class="text-ink-muted">A page we host for this shop: the customer picks {{ $isFood ? 'from the menu' : 'products' }}, gives their name, mobile and address, and pays cash on {{ $isFood ? 'delivery or collection' : 'delivery or pickup' }}. Link to it, or embed it:</p>
                <p class="text-sm"><a href="{{ $orderPage }}" target="_blank" rel="noopener" class="font-semibold text-link break-all">{{ $orderPage }}</a></p>
                <pre class="overflow-x-auto rounded-xl border border-line bg-surface p-4 text-xs"><code>{{ '<iframe src="'.$orderPage.'" style="width:100%;height:900px;border:0" title="Order online"></iframe>' }}</code></pre>
            @else
                <p class="text-ink-muted">The hosted order page is off. The owner can turn it on in Settings › Integrations › Online Store.</p>
            @endif
        </section>

        <section class="space-y-3" data-guide-api>
            <h2 class="text-xl font-bold text-ink">2. The signed API</h2>
            <p class="text-ink-muted">Base address <code class="break-all">{{ $apiBase }}</code>. Send the API token as <code>Authorization: Bearer hok_…</code>. Keep the token and the secret on your server.</p>
            <h3 class="font-semibold text-ink">Read {{ $isFood ? 'the menu' : 'products' }} (PHP)</h3>
            <pre class="overflow-x-auto rounded-xl border border-line bg-surface p-4 text-xs"><code>{{ "\$ch = curl_init('".$apiBase.($isFood ? '/menu' : '/products')."');
curl_setopt_array(\$ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => ['Authorization: Bearer '.getenv('HOK_TOKEN')]]);
\$body = json_decode(curl_exec(\$ch), true);" }}</code></pre>
            <h3 class="font-semibold text-ink">Send an order (PHP)</h3>
            <pre class="overflow-x-auto rounded-xl border border-line bg-surface p-4 text-xs"><code>{{ "\$event = json_encode(['type' => 'order.created', 'data' => [
    'external_order_id' => '1001',
    'placed_at' => date('c'),
    'customer' => ['name' => 'Ayesha', 'phone' => '03001234567', 'address' => 'House 4, Street 9, Lahore'],
    'payment' => ['method' => 'cod'],".($isFood ? "
    'order_type' => 'delivery',
    // menu_item_id and option_ids come from GET /menu; unit_price is the item's price plus its options'.
    'items' => [['menu_item_id' => 12, 'option_ids' => [31], 'name' => 'Zinger burger, Large', 'quantity' => 2, 'unit_price' => 750]]," : "
    'items' => [['product_id' => 4211, 'name' => 'Charger 20W', 'quantity' => 1, 'unit_price' => 2500]],")."
]]);
\$timestamp = (string) time();
\$signature = 'v1='.hash_hmac('sha256', \$timestamp.'.'.\$event, getenv('HOK_SECRET'));
\$ch = curl_init('".$webhookUrl."');
curl_setopt_array(\$ch, [CURLOPT_RETURNTRANSFER => true, CURLOPT_POST => true, CURLOPT_POSTFIELDS => \$event, CURLOPT_HTTPHEADER => [
    'Content-Type: application/json', 'X-HOK-Event-Id: order-1001', 'X-HOK-Timestamp: '.\$timestamp, 'X-HOK-Signature: '.\$signature,
]]);
echo curl_exec(\$ch); // 200: stored and waiting for staff. 422: see error.fields." }}</code></pre>
            <h3 class="font-semibold text-ink">Send an order (Node.js)</h3>
            <pre class="overflow-x-auto rounded-xl border border-line bg-surface p-4 text-xs"><code>{{ "const crypto = require('crypto');
const body = JSON.stringify({ type: 'order.created', data: order });
const timestamp = String(Math.floor(Date.now() / 1000));
const signature = 'v1=' + crypto.createHmac('sha256', process.env.HOK_SECRET).update(timestamp + '.' + body).digest('hex');
await fetch('".$webhookUrl."', { method: 'POST', body, headers: {
  'Content-Type': 'application/json', 'X-HOK-Event-Id': 'order-' + order.external_order_id, 'X-HOK-Timestamp': timestamp, 'X-HOK-Signature': signature,
} });" }}</code></pre>
            <h3 class="font-semibold text-ink">Events we send you</h3>
            <p class="text-ink-muted">Give the owner an https address to receive them. They're signed the same way.{{ $isFood ? ' menu.updated: fetch GET /menu again. menu_item.availability_changed: one item finished for today, or back.' : '' }} order.accepted and order.rejected tell you what staff decided{{ $isFood ? '; order.prepared and order.picked_up follow from the kitchen' : '' }}.</p>
            <p class="text-sm"><a href="{{ route('developers.store-api') }}" target="_blank" rel="noopener" class="font-semibold text-link">The full API reference</a></p>
        </section>

        <section class="space-y-3 rounded-2xl border border-line bg-surface p-4" data-guide-test>
            <h2 class="text-xl font-bold text-ink">Send a test order</h2>
            <p class="text-ink-muted">It waits in the shop's Online Store Orders as a test. It can't be accepted; once staff reject it, your events address gets order.rejected.</p>
            <button type="button" class="rounded-full bg-primary px-5 py-2 text-sm font-semibold text-on-primary disabled:opacity-50" data-send-test>Send a test order</button>
            <p class="text-sm text-ink-muted" data-test-message role="status"></p>
        </section>
    </main>

    <script>
        document.querySelector('[data-send-test]').addEventListener('click', async (e) => {
            e.target.disabled = true;
            const res = await fetch(@json(route('developers.website.test-order', $token)), { method: 'POST', headers: { 'Accept': 'application/json', 'X-CSRF-TOKEN': document.querySelector('meta[name="csrf-token"]').content } }).catch(() => null);
            const body = res ? await res.json().catch(() => null) : null;
            document.querySelector('[data-test-message]').textContent = body?.message ?? (res && res.status === 429 ? 'Too many test orders. Try again in a few minutes.' : 'That didn\'t work. Try again.');
            e.target.disabled = false;
        });
    </script>
</body>
</html>
