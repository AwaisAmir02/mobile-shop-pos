@php
    $plans = \App\Models\Plan::active()->ordered()->get();
    $offered = \App\Models\Plan::offeredFeatures($plans);
    $columns = match (true) {
        $plans->count() === 1 => 'mx-auto max-w-md',
        $plans->count() === 2 => 'mx-auto max-w-4xl md:grid-cols-2',
        $plans->count() === 3 => 'lg:grid-cols-3',
        default => 'md:grid-cols-2 xl:grid-cols-4',
    };

    // Which active plans include purchase orders and payroll, said from the plan data so the answer can't go stale.
    $planIncludes = function (\App\Enums\FeatureKey $feature) use ($plans): string {
        $names = $plans->filter(fn ($plan) => $plan->includes($feature))->pluck('name');
        $what = ucfirst($feature === \App\Enums\FeatureKey::PurchaseOrders ? 'purchase orders are' : 'payroll is');

        return match (true) {
            $names->count() === $plans->count() => $what.' included in every plan.',
            $names->isEmpty() => $what.' a monthly add-on on every plan.',
            default => $what.' included in '.$names->join(', ', ' and ').'.',
        };
    };
    $inEveryPlan = $plans->every(fn ($plan) => $plan->includes(\App\Enums\FeatureKey::PurchaseOrders) && $plan->includes(\App\Enums\FeatureKey::Payroll));
    $addonsAnswer = $plans->isEmpty() ? '' : $planIncludes(\App\Enums\FeatureKey::PurchaseOrders).' '.$planIncludes(\App\Enums\FeatureKey::Payroll).($inEveryPlan
        ? ' Extra branches and product packs are available as add-ons from Billing inside the app.'
        : ' On a plan without one, add it as a monthly add-on from Billing inside the app, along with extra branches and product packs.');

    // FeatureKey::Services is the mobile shop's counter services screen; said plainly here so a salon, gym or
    // wholesaler doesn't read "Services module" as "not for me". Site copy only: the plan data is unchanged.
    $siteLabel = fn (string $label): string => $label === \App\Enums\FeatureKey::Services->label() ? 'Counter services (mobile shops)' : $label;

    $faqs = [
        ['Do I need to install anything?', 'No. HisabOKitab runs in your browser on a phone, tablet or computer. Log in and start selling.'],
        ['Who pays for Meta ads?', 'Ads are billed by Meta directly to your own ad account. HisabOKitab never charges you for ad spend, and you confirm the maximum spend before any ad goes live.'],
        ['Can I run more than one branch?', 'Yes. Each plan includes a set number of branches, and you can add more with a monthly or yearly branch add-on. Products, customers and stock are shared by every branch; each branch records its own sales, stock-ins, udhaar and expenses, and you see them side by side.'],
        ['Can I keep using WhatsApp Business on my phone?', 'Yes. Your number stays usable in the WhatsApp Business app while HisabOKitab handles chatbot orders and messages.'],
        ['Do returns, store credit and promotions cost extra?', 'No. Returns with credit notes, store credit, exchanges, promotions and pack selling are part of every plan, along with the tools for your kind of business: warranty, instalments and buybacks for mobile shops, the prescription register for pharmacies, trade prices, credit limits and cheques for wholesalers, courier payouts and returns for online sellers, appointments, job cards and memberships for service businesses, fee vouchers, exams and timetables for schools, and tables, kitchen tickets and recipes for restaurants.'],
        ['Is there a separate plan for wholesalers, online sellers, salons, schools or restaurants?', 'No. Choose the plan that fits your size; the tools for your kind of business come with it. Tell us what you do when you sign up and we switch on the right screens.'],
        ...($addonsAnswer !== '' ? [['Do purchase orders and payroll cost extra?', $addonsAnswer]] : []),
        ['Is my shop’s data private?', 'Yes. Every shop’s records are isolated from every other shop, and staff only see the screens you allow.'],
    ];

    $everyPlan = [
        'Sales, invoices & receipts',
        'Returns with credit notes, refunds or store credit',
        'One-step exchanges',
        'Promotions with start and end dates',
        'Inventory with FIFO batch costing',
        'Cartons, packs & pieces',
        'Udhaar & customer ledger',
        'Vendors & party ledger statements',
        'Cash & Balances: cash, JazzCash, Easypaisa & bank',
        'Expenses',
        'Gross profit & reports with Excel / PDF export',
        'Stock write-offs',
        'Staff roles & permissions',
        'Repairs, SIM, loads, bills & NADRA for mobile shops',
        'Warranty, instalments, buybacks & trade-in for mobile shops',
        'Prescription & controlled-drug register for pharmacies',
        'Trade prices, credit limits & dues aging for wholesalers',
        'Cheques & PDC, purchase returns & bonus stock for wholesalers',
        'Sales orders, load sheets, routes & trade schemes for distributors',
        'Delivery charges, courier payouts & RTO returns for online sellers',
        'Daraz order & payout imports for online sellers',
        'Appointments, staff commission & memberships for salons, spas & gyms',
        'Job cards with estimates for repair workshops',
        'Staff attendance by PIN or QR badge for service businesses',
        'Fee vouchers, defaulters & attendance for schools & academies',
        'Exams, report cards, timetables & transport for schools',
        'Batches & teacher fee share for academies',
        'Tables, kitchen tickets, recipes & your own tax rates for restaurants',
        'Table QR ordering & bookings for restaurants',
        'Production & cake orders for bakeries, per-head quotes for caterers',
        'Guide on every screen in Roman Urdu & English',
        'Help & support tickets',
    ];

    $offers = $plans->map(fn ($plan) => [
        '@type' => 'Offer',
        'name' => $plan->name,
        'price' => (float) $plan->price,
        'priceCurrency' => 'PKR',
        'url' => route('site.signup', ['plan' => $plan->id]),
        'availability' => 'https://schema.org/InStock',
    ])->values()->all();

    $schema = [
        [
            '@type' => 'FAQPage',
            'mainEntity' => collect($faqs)->map(fn ($faq) => ['@type' => 'Question', 'name' => $faq[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq[1]]])->all(),
        ],
    ];
    if ($offers !== []) {
        $schema[] = [
            '@type' => 'SoftwareApplication',
            'name' => config('branding.name'),
            'url' => url('/'),
            'applicationCategory' => 'BusinessApplication',
            'operatingSystem' => 'Web browser (Android, iOS, Windows, macOS)',
            'publisher' => ['@id' => url('/').'#organization'],
            'offers' => $offers,
        ];
    }
@endphp

<x-site.layout title="POS Software Pricing in Pakistan: Plans in PKR" description="POS software prices in Pakistani rupees: sales, stock, udhaar, returns and store credit on every plan, plus WhatsApp ordering, courier booking, social posting and Meta ads." :schema="$schema" :breadcrumbs="[['Home', route('home')], ['Pricing', route('site.pricing')]]">
    <x-site.page-hero eyebrow="Pricing" title="Simple plans that grow with your business" lead="Start with the counter. Add WhatsApp ordering, marketing, branches and add-ons when you’re ready. No hidden charges — ad spend is billed by Meta to your own account." />

    <section class="mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:px-8">
        @if ($plans->isEmpty())
            <div class="mx-auto max-w-xl rounded-3xl border border-slate-200 bg-white p-10 text-center shadow-sm" data-reveal>
                <h2 class="text-xl font-bold text-slate-900">Plans are being updated</h2>
                <p class="mt-2 text-slate-600">Talk to us and we’ll recommend the right setup for your shop.</p>
                <a href="{{ route('site.contact') }}" class="mt-6 inline-flex items-center gap-2 rounded-full bg-accent-500 px-6 py-3 text-sm font-semibold text-white hover:bg-accent-600">Contact us <x-site.icon name="arrow-right" class="h-4 w-4" /></a>
            </div>
        @else
            <div class="grid grid-cols-1 gap-6 lg:items-stretch {{ $columns }}">
                @foreach ($plans as $i => $plan)
                    <div @class([
                        'relative flex flex-col rounded-3xl p-8',
                        'bg-gradient-to-b from-brand-700 to-brand-900 text-white shadow-2xl shadow-brand-900/30 lg:-my-4 lg:py-12' => $plan->is_featured,
                        'border border-slate-200 bg-white shadow-sm' => ! $plan->is_featured,
                    ]) data-reveal style="--reveal-delay: {{ $i * 100 }}ms">
                        @if ($plan->is_featured)
                            <span class="absolute -top-3 left-1/2 -translate-x-1/2 rounded-full bg-accent-500 px-3 py-1 text-xs font-semibold text-white shadow">Most popular</span>
                        @endif
                        <h2 @class(['text-xl font-bold', 'text-slate-900' => ! $plan->is_featured])>{{ $plan->name }}</h2>
                        @if ($plan->tagline)
                            <p @class(['mt-1 text-sm', 'text-brand-100' => $plan->is_featured, 'text-slate-500' => ! $plan->is_featured])>{{ $plan->tagline }}</p>
                        @endif
                        <p class="mt-6 flex items-baseline gap-1.5">
                            <span @class(['text-4xl font-extrabold tracking-tight tabular-nums', 'text-slate-900' => ! $plan->is_featured])>{{ $plan->priceLabel() }}</span>
                            <span @class(['text-sm', 'text-brand-100' => $plan->is_featured, 'text-slate-500' => ! $plan->is_featured])>/ {{ $plan->intervalLabel() }}</span>
                        </p>
                        <ul class="mt-8 flex-1 space-y-3 text-sm">
                            @foreach ($plan->pricingLines($offered) as $line)
                                <li @class(['flex gap-3', 'opacity-50' => ! $line['included']])>
                                    @if ($line['included'])
                                        <x-site.icon name="check" @class(['h-5 w-5 shrink-0', 'text-accent-300' => $plan->is_featured, 'text-brand-600' => ! $plan->is_featured]) />
                                        <span>
                                            {{ $siteLabel($line['label']) }}
                                            @if ($line['detail'])
                                                <span @class(['block text-xs', 'text-brand-100' => $plan->is_featured, 'text-slate-500' => ! $plan->is_featured])>{{ $line['detail'] }}</span>
                                            @endif
                                        </span>
                                    @else
                                        <x-site.icon name="close" class="h-5 w-5 shrink-0" />
                                        <span class="line-through decoration-1"><span class="sr-only">Not included: </span>{{ $siteLabel($line['label']) }}</span>
                                    @endif
                                </li>
                            @endforeach
                        </ul>
                        <a href="{{ route('site.signup', ['plan' => $plan->id]) }}" @class([
                            'mt-10 inline-flex items-center justify-center gap-2 rounded-full px-6 py-3 text-sm font-semibold transition hover:-translate-y-0.5',
                            'bg-accent-500 text-white shadow-lg shadow-accent-600/30 hover:bg-accent-600' => $plan->is_featured,
                            'bg-brand-600 text-white hover:bg-brand-700' => ! $plan->is_featured,
                        ])>Get started <x-site.icon name="arrow-right" class="h-4 w-4" /></a>
                    </div>
                @endforeach
            </div>
        @endif
    </section>

    <section class="mx-auto max-w-5xl px-4 pb-24 sm:px-6 lg:px-8">
        <div class="rounded-3xl border border-slate-200 bg-white p-8 shadow-sm sm:p-10" data-reveal>
            <h2 class="text-xl font-bold text-slate-900">Included in every plan</h2>
            <p class="mt-2 text-sm text-slate-600">Whichever plan you pick, these are part of it, with the tools for your kind of business switched on for you. Expiry date tracking is free and already on for kiryana stores and pharmacies. Product variants, weighed and measured items, and expiry tracking for any other shop are free too — ask us and we’ll switch them on.</p>
            <ul class="mt-6 grid grid-cols-1 gap-x-8 gap-y-3 text-sm text-slate-700 sm:grid-cols-2">
                @foreach ($everyPlan as $item)
                    <li class="flex gap-3"><x-site.icon name="check" class="h-5 w-5 shrink-0 text-brand-600" /><span>{{ $item }}</span></li>
                @endforeach
            </ul>
            <p class="mt-6 text-sm text-slate-600">Want the details? <a href="{{ route('site.features') }}" class="font-semibold text-brand-700 hover:text-brand-800">See every feature</a>.</p>
        </div>
    </section>

    <section class="mx-auto max-w-5xl px-4 pb-24 sm:px-6 lg:px-8">
        <x-site.roadmap />
    </section>

    <section class="bg-slate-50">
        <div class="mx-auto max-w-3xl px-4 py-24 sm:px-6">
            <x-site.section-heading eyebrow="Questions" title="Frequently asked" />
            <div class="mt-12 divide-y divide-slate-200 rounded-2xl border border-slate-200 bg-white">
                @foreach ($faqs as [$question, $answer])
                    <details class="group p-6" data-reveal>
                        <summary class="flex cursor-pointer list-none items-center justify-between gap-4 font-semibold text-slate-900 [&::-webkit-details-marker]:hidden">
                            {{ $question }}
                            <span class="flex h-7 w-7 shrink-0 items-center justify-center rounded-full bg-slate-100 text-slate-500 transition group-open:rotate-45 group-open:bg-brand-600 group-open:text-white" aria-hidden="true">+</span>
                        </summary>
                        <p class="mt-3 leading-7 text-slate-600">{{ $answer }}</p>
                    </details>
                @endforeach
            </div>
        </div>
    </section>

    <div class="pt-24">
        <x-site.cta title="Not sure which plan fits?" lead="Tell us about your business and we’ll recommend the right setup." />
    </div>
</x-site.layout>
