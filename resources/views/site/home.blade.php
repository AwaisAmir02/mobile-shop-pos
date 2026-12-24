@php
    $faqs = [
        ['What is HisabOKitab?', 'HisabOKitab is POS, inventory and accounts software made in Pakistan. It records your sales, stock, udhaar, cash and expenses in one place, and adds WhatsApp ordering, Facebook and Instagram posting and Meta ads on the plans that include them.'],
        ['Which businesses is it for?', 'Ten kinds of business. Shops: mobile and electronics shops, pharmacies and medical stores, kiryana and general stores, clothing and shoe shops, and any other counter. Wholesale: wholesalers, traders and distributors. Online sellers on Facebook, Instagram, WhatsApp and Daraz, and small online brands. Salons and barbers, spas, gyms and personal trainers. Repair workshops for cars, bikes, ACs and appliances. Schools, colleges and academies. Restaurants, cafés and fast food, home kitchens, bakeries and sweet shops, and caterers. Companies: manufacturers, importers and trading houses, and agencies and software houses. Courier companies and courier networks. Clinics and hospitals. Screens like job cards, load sheets, fee vouchers or kitchen tickets only appear for the businesses that need them.'],
        ['Can a wholesaler or distributor use it?', 'Yes. Wholesalers, traders and distributors get trade prices per customer, credit limits, payment terms with a dues aging report, a cheque and PDC register, purchase returns and bonus stock — and distributors also get sales orders, load sheets, routes and trade schemes with claims.'],
        ['Does it work for salons, gyms and workshops?', 'Yes. Salons, spas, gyms and trainers get appointments and a walk-in queue, a service menu billed with products, staff commission that flows into payroll, memberships and packages, staff attendance and WhatsApp reminders, and gyms can check members in with a fingerprint device or a QR card. Repair workshops get job cards with estimates, parts from stock, advances and technician commission.'],
        ['Can a school or academy use it?', 'Yes. Schools, colleges and academies issue a month’s fee vouchers per family in one action, follow up defaulters, mark attendance with WhatsApp alerts to parents, and run exams with report cards. Schools and colleges also get timetables and transport routes; academies get batches with a teacher’s share of the fees.'],
        ['Does it work for restaurants and bakeries?', 'Yes. Restaurants get tables, kitchen tickets by station, table QR ordering, bookings and split bills; home '
            .'kitchens get delivery orders and riders; bakeries get production from recipes and cake orders; caterers get per-head quotes and deposits. Service charge and '
            .'tax use your own rates, and once you connect PRA, SRB or KPRA, each taxed bill is sent to them.'],
        ['Can a courier company use it?', 'Yes, from a local COD delivery company to a network with branches and franchises. Book parcels one by one or from a file, print barcode labels, hand riders their run sheet, take a photo and the receiver’s name at the door, and settle each shipper’s COD less your charges. A network also gets bags and trips between cities, each branch’s own cash, franchise accounts and a login for its shippers. It’s new, so we’ll set up your first branch and parcels with you.'],
        ['Can a factory, importer or agency use it?', 'Yes. Manufacturers record production from a bill of materials, with labour and overhead per unit and rejects, and a '
            .'run is stopped when materials are short. Every company sends quotations and proforma invoices, bills with sales tax at its own rates and both NTNs on the '
            .'invoice, and records tax a client withheld. Factories also run work orders and job work; importers follow each shipment, spread landed cost into the goods '
            .'and buy in foreign currency; agencies bill projects by milestone and monthly retainers that invoice themselves, and log hours to see each project’s profit. '
            .'Once you connect FBR or your province’s tax authority, each taxed bill is sent to them.'],
        ['Does it send my bills to FBR, PRA, SRB or KPRA?', 'Yes, once you enter the credentials they give you in Settings. Each taxed bill is then sent '
            .'as you make it, with their invoice number and QR code printed on it. You register with the authority yourself. For FBR, the token comes from '
            .'PRAL or another licensed integrator you appoint: FBR’s rules (Sales Tax General Order 46/2026) don’t let a software company like us request '
            .'or hold one for you. Until you connect, tax uses your own rates and nothing is sent. You still file your returns the way you do now.'],
        ['Can customers return or exchange items?', 'Yes, on every plan. Take items back against the original invoice with a credit note PDF, refund in cash or as store credit, or exchange for another item in one step. You can also run promotions with start and end dates that apply at the counter automatically.'],
        ['Do I need to install anything?', 'No. HisabOKitab runs in your browser on a phone, tablet or computer. Log in and start selling.'],
        ['Is it available in Urdu?', 'Every screen has a guide in Roman Urdu and English, and the WhatsApp chatbot replies to customers in Urdu or English, whichever they write in.'],
        ['Can it handle more than one branch?', 'Yes. Branches share one catalog and one customer list, while each branch records its own sales, stock-ins, udhaar and expenses, and owners see every branch side by side. Stock is one shared pool until you switch on stock per branch: then each branch sells what it holds, and stock moves between branches on transfers.'],
        ['Is my business data private?', 'Yes. Every business’s records are kept separate from every other, and staff only see the screens you allow.'],
    ];

    // Every plan some kind of business can sign up to: each group sells only its own.
    $plans = collect(\App\Enums\BusinessGroup::cases())->flatMap(fn ($group) => \App\Models\Plan::availableTo($group))->unique('id')->values();
    $software = [
        '@type' => 'SoftwareApplication',
        'name' => config('branding.name'),
        'url' => url('/'),
        'applicationCategory' => 'BusinessApplication',
        'applicationSubCategory' => 'Point of sale and inventory management',
        'operatingSystem' => 'Web browser (Android, iOS, Windows, macOS)',
        'inLanguage' => ['en', 'ur'],
        'description' => 'Business management software for Pakistan: POS, inventory and accounts for shops, pharmacies, kiryana stores, mobile shops, clothing and shoe shops, wholesalers and distributors, online and Daraz sellers, salons, gyms and workshops, schools and academies, and restaurants, bakeries and caterers.',
        'publisher' => ['@id' => url('/').'#organization'],
        // Every feature page, then the shop-type features that live inside those pages.
        'featureList' => [
            ...collect(\App\Support\SiteFeatures::all())->pluck('name')->all(),
            'Sales returns with credit notes', 'Store credit', 'One-step exchange', 'Scheduled promotions', 'Carton, pack and piece selling',
            'IMEI validation', 'Warranty check', 'Instalment sales', 'Used-phone buyback and trade-in',
            'Salt and generic name search with substitutes', 'DRAP registration numbers', 'Batch numbers', 'Prescription and controlled-drug register',
            'Size-by-colour stock grid', 'Barcode label printing', 'Customer ledger link', 'JazzCash customer payments', 'Courier booking with Leopards, PostEx, TCS, Trax and M&P',
            'Wholesale and trade price lists', 'Customer credit limits', 'Dues aging report', 'Cheque and PDC register', 'Purchase returns with debit notes', 'Contra settlement',
            'Sales orders and load sheets', 'Delivery routes and bookers', 'Trade schemes and claims',
            'Delivery charges', 'Courier COD payout reconciliation', 'RTO parcel returns', 'Daraz order and payout imports', 'Shopify and WooCommerce stock sync', 'Order payment links',
            'Appointment booking', 'Walk-in queue', 'Staff commission', 'Memberships and packages', 'Gift vouchers', 'Job cards', 'Fingerprint and QR check-in', 'Staff attendance', 'WhatsApp appointment and renewal reminders',
            'School fee vouchers by family', 'Fee defaulters list', 'Student attendance with WhatsApp absence alerts', 'Exams and report cards', 'Class timetables', 'School transport routes', 'Academy batches and teacher fee share', 'Student ID cards and certificates',
            'Restaurant tables and kitchen order tickets', 'Kitchen display', 'Menu with add-ons and deals', 'Recipe food costing', 'Split bills and tips', 'Table QR ordering', 'Table reservations', 'Bakery production and cake orders', 'Catering quotes per head', 'Kitchen printer agent for Windows', 'Hosted online order page',
        ],
    ];
    if ($plans->isNotEmpty()) {
        $software['offers'] = [
            '@type' => 'AggregateOffer',
            'priceCurrency' => 'PKR',
            'lowPrice' => (float) $plans->min('price'),
            'highPrice' => (float) $plans->max('price'),
            'offerCount' => $plans->count(),
            'url' => route('site.pricing'),
        ];
    }
    $schema = [
        $software,
        [
            '@type' => 'FAQPage',
            'mainEntity' => collect($faqs)->map(fn ($faq) => ['@type' => 'Question', 'name' => $faq[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq[1]]])->all(),
        ],
    ];
@endphp

<x-site.layout :schema="$schema" description="Business software in Pakistan for shops, wholesalers, online sellers, salons, gyms, workshops, schools, restaurants, factories and agencies: sales, stock, udhaar, cash and WhatsApp orders.">
    <section class="relative overflow-hidden">
        <div class="pointer-events-none absolute inset-0 -z-10" aria-hidden="true">
            <div class="absolute inset-0 bg-[linear-gradient(to_right,#e2e8f0_1px,transparent_1px),linear-gradient(to_bottom,#e2e8f0_1px,transparent_1px)] bg-[size:44px_44px] [mask-image:radial-gradient(ellipse_70%_60%_at_50%_0%,#000_60%,transparent_100%)] opacity-60"></div>
            <div class="site-drift absolute -left-32 -top-24 h-[28rem] w-[28rem] rounded-full bg-brand-400/25 blur-3xl"></div>
            <div class="site-drift absolute -right-24 top-40 h-[24rem] w-[24rem] rounded-full bg-accent-400/20 blur-3xl [animation-delay:-9s]"></div>
        </div>

        <div class="mx-auto grid grid-cols-1 max-w-7xl items-center gap-14 px-4 pb-20 pt-14 sm:px-6 sm:pt-20 lg:grid-cols-12 lg:gap-8 lg:px-8 lg:pb-28 lg:pt-24">
            <div class="lg:col-span-6">
                <p class="inline-flex items-center gap-2 rounded-full border border-brand-100 bg-white/80 px-3 py-1 text-xs font-semibold text-brand-700 shadow-sm" data-reveal>
                    <span class="flex h-5 w-5 items-center justify-center rounded-full bg-accent-500 text-white"><x-site.icon name="sparkles" class="h-3 w-3" /></span>
                    POS &amp; business software for Pakistan
                </p>
                <h1 class="mt-6 text-4xl font-extrabold leading-[1.08] tracking-tight text-slate-900 sm:text-5xl lg:text-6xl" data-reveal style="--reveal-delay: 80ms">
                    Sales, stock, cash and WhatsApp orders —
                    <span class="bg-gradient-to-r from-brand-600 via-brand-500 to-accent-500 bg-clip-text text-transparent">your whole business on one screen.</span>
                </h1>
                <p class="mt-6 max-w-xl text-lg leading-8 text-slate-600" data-reveal style="--reveal-delay: 160ms">
                    From a single counter to a business with branches, suppliers and staff on payroll — HisabOKitab runs your sales, stock, udhaar and cash, then takes orders on WhatsApp, posts to Facebook and Instagram, and runs your Meta ads from the same dashboard. <span class="font-semibold text-slate-800">Hisab ab hua asaan.</span>
                </p>
                <div class="mt-9 flex flex-col gap-3 sm:flex-row" data-reveal style="--reveal-delay: 240ms">
                    <a href="{{ route('site.pricing') }}" class="group inline-flex items-center justify-center gap-2 rounded-full bg-accent-500 px-7 py-3.5 text-base font-semibold text-white shadow-lg shadow-accent-500/30 transition hover:-translate-y-0.5 hover:bg-accent-600">
                        Get started <x-site.icon name="arrow-right" class="h-5 w-5 transition group-hover:translate-x-0.5" />
                    </a>
                    <a href="{{ route('site.features') }}" class="inline-flex items-center justify-center gap-2 rounded-full border border-slate-200 bg-white px-7 py-3.5 text-base font-semibold text-slate-800 shadow-sm transition hover:border-brand-200 hover:text-brand-700">
                        See every feature
                    </a>
                </div>
                <ul class="mt-10 flex flex-wrap gap-x-6 gap-y-3 text-sm text-slate-600" data-reveal style="--reveal-delay: 320ms">
                    @foreach (['Guide on every screen in Roman Urdu & English', 'Works on phone, tablet & PC', 'Each business’s data kept separate'] as $point)
                        <li class="flex items-center gap-2"><span class="flex h-5 w-5 items-center justify-center rounded-full bg-emerald-100 text-emerald-700"><x-site.icon name="check" class="h-3 w-3" /></span>{{ $point }}</li>
                    @endforeach
                </ul>
            </div>

            <div class="relative lg:col-span-6" data-reveal="zoom" style="--reveal-delay: 200ms">
                <x-site.browser url="hisabokitab.com/dashboard" label="HisabOKitab dashboard showing today's sales, outstanding dues, repairs and a WhatsApp order" class="lg:ml-6">
                    <x-site.mockup.dashboard />
                </x-site.browser>

                <div class="site-float absolute -bottom-8 -left-2 hidden w-64 rounded-2xl border border-slate-200 bg-white p-4 shadow-xl shadow-brand-950/10 sm:block lg:-left-10" aria-hidden="true">
                    <div class="flex items-center justify-between">
                        <p class="text-xs font-semibold text-slate-900">Payment reminder sent</p>
                        <span class="rounded-full bg-emerald-50 px-2 py-0.5 text-[10px] font-semibold text-emerald-700">WhatsApp</span>
                    </div>
                    <p class="mt-1 text-[11px] text-slate-500">Bilal Ahmed · 3 items due</p>
                    <div class="mt-3 flex items-end justify-between">
                        <p class="text-lg font-extrabold tabular-nums text-slate-900">Rs 11,350</p>
                        <p class="text-[10px] text-slate-400">Udhaar · 2 sales</p>
                    </div>
                </div>

                <div class="site-float-slow absolute -right-2 -top-6 hidden rounded-2xl border border-slate-200 bg-white p-3 shadow-xl shadow-brand-950/10 md:block lg:-right-6" aria-hidden="true">
                    <div class="flex items-center gap-3">
                        <span class="relative flex h-9 w-9 items-center justify-center rounded-xl bg-emerald-500 text-white">
                            <x-site.icon name="chat" class="h-5 w-5" />
                            <span class="absolute -right-0.5 -top-0.5 flex h-3 w-3"><span class="absolute inline-flex h-full w-full animate-ping rounded-full bg-accent-400 opacity-75"></span><span class="relative inline-flex h-3 w-3 rounded-full bg-accent-500"></span></span>
                        </span>
                        <div>
                            <p class="text-xs font-semibold text-slate-900">New WhatsApp order</p>
                            <p class="text-[11px] text-slate-500">#1042 · Rs 2,400</p>
                        </div>
                    </div>
                </div>
            </div>
        </div>
    </section>

    <section class="border-y border-slate-200 bg-slate-50/70" aria-label="Modules included">
        <div class="relative overflow-hidden py-5 [mask-image:linear-gradient(to_right,transparent,#000_10%,#000_90%,transparent)]">
            <div class="site-marquee flex w-max gap-3">
                @php($modules = ['Sales & invoices', 'Barcode scanning', 'Returns & credit notes', 'Exchange', 'Store credit', 'Promotions', 'Stock In', 'FIFO batch costing', 'Expiry tracking', 'Batch numbers', 'Variants', 'Cartons, packs & pieces', 'Purchase orders', 'Vendor invoices', 'Vendors', 'Udhaar ledger', 'JazzCash payments', 'Cash & balances', 'Expenses', 'Payroll', 'Party ledger', 'Gross profit', 'Reports', 'Multi-branch', 'WhatsApp orders', 'Courier booking', 'Social posting', 'Meta ads', 'Staff roles', 'Salt search', 'Prescription register', 'IMEI check', 'Warranty', 'Instalments', 'Buybacks & trade-in', 'Repairs', 'SIM sales', 'Balance loads', 'Wallet loads', 'Bills & NADRA', 'Trade prices', 'Credit limits', 'Dues aging', 'Cheques & PDC', 'Load sheets', 'Delivery routes', 'Trade schemes', 'Delivery charges', 'Courier payouts', 'RTO returns', 'Daraz imports', 'Shopify & WooCommerce', 'Appointments', 'Job cards', 'Memberships', 'Staff commission', 'Fingerprint check-in', 'Staff attendance', 'Stock transfers', 'Sales tax', 'Fee vouchers', 'Report cards', 'Kitchen tickets', 'Recipes', 'Quotations', 'Work orders', 'Landed cost', 'Timesheets'])
                {{-- Listed twice for the seamless loop; the second copy is hidden from screen readers. --}}
                @foreach (array_merge($modules, $modules) as $i => $module)
                    <span class="whitespace-nowrap rounded-full border border-slate-200 bg-white px-4 py-1.5 text-sm font-medium text-slate-600" @if ($i >= count($modules)) aria-hidden="true" @endif>{{ $module }}</span>
                @endforeach
            </div>
        </div>
    </section>

    <section class="mx-auto max-w-7xl px-4 py-24 sm:px-6 lg:px-8 lg:py-32">
        <x-site.section-heading eyebrow="Everything in one place" title="Everything your business does in a day, in one place" lead="Not just a till. Sales, stock, purchasing, udhaar, cash, expenses and payroll — kept the way Pakistani businesses actually work, whatever you sell." />

        <div class="mt-16 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                ['pos', 'cart', 'Sales & invoices', 'Fast checkout with barcode scanning, partial payments and branded PDF invoices with a QR code.'],
                ['stock', 'box', 'Inventory & FIFO costing', 'Stock by batch and vendor, with expiry dates, sizes and colours, and every unit costed from the batch it came from.'],
                ['purchase-orders', 'receipt', 'Purchase orders', 'Order from vendors, receive goods against the order and check each vendor bill before you pay it.'],
                ['udhaar', 'wallet', 'Udhaar ledger', 'Every rupee a customer owes, itemised by where it came from, with WhatsApp reminders.'],
                ['cash-balances', 'calculator', 'Cash & balances', 'Cash in hand and every JazzCash, Easypaisa and bank account, with the day’s money in and out.'],
                ['reports', 'chart', 'Reports & profit', 'Gross profit, sales, dues and expenses by day, month or year, exportable to Excel and PDF.'],
                ['payroll', 'users', 'Payroll', 'Salaries, advances and deductions, monthly payslips — and paid salaries land in your expenses.'],
                ['returns-exchange', 'layers', 'Returns & exchange', 'Returns with credit notes, store credit and one-step exchanges — with stock and dues correcting themselves.'],
            ] as $i => [$slug, $icon, $title, $text])
                <a href="{{ route('site.feature', $slug) }}" class="group rounded-2xl border border-slate-200 bg-white p-6 transition duration-300 hover:-translate-y-1 hover:border-brand-200 hover:shadow-xl hover:shadow-brand-950/5" data-reveal style="--reveal-delay: {{ ($i % 4) * 80 }}ms">
                    <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-brand-50 text-brand-600 transition group-hover:bg-brand-600 group-hover:text-white"><x-site.icon :name="$icon" /></span>
                    <h3 class="mt-5 text-base font-semibold text-slate-900 group-hover:text-brand-700">{{ $title }}</h3>
                    <p class="mt-2 text-sm leading-6 text-slate-600">{{ $text }}</p>
                </a>
            @endforeach
        </div>
    </section>

    <section class="bg-slate-50 py-24 lg:py-28">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <x-site.section-heading eyebrow="Who it’s for" title="Made for the way you do business" lead="One app, set up for your kind of business — shops, wholesale, online selling, services, schools, food or companies, from a single counter to several branches." />
            {{-- Driven by SiteIndustries, so a new business type shows up here, in the menu and in the footer together. --}}
            {{-- Three across (lg:col-span-4 of 12); a last card on its own row sits in the middle. --}}
            @php($groups = \App\Support\SiteIndustries::menu())
            <div class="mt-14 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-12">
                @foreach ($groups as $i => $group)
                    <div @class(['flex flex-col rounded-2xl border border-slate-200 bg-white p-6 transition duration-300 hover:-translate-y-1 hover:border-brand-200 hover:shadow-xl hover:shadow-brand-950/5', 'lg:col-span-4',
                        'lg:col-start-5' => count($groups) % 3 === 1 && $i === count($groups) - 1]) data-reveal style="--reveal-delay: {{ ($i % 3) * 80 }}ms">
                        <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-accent-50 text-accent-600"><x-site.icon :name="$group['icon']" /></span>
                        <h3 class="mt-5 text-base font-semibold text-slate-900"><a href="{{ $group['url'] }}" class="hover:text-brand-700">{{ $group['name'] }}</a>@if ($group['badge'])<span class="ml-1.5 inline-flex rounded-full bg-accent-100 px-2 py-0.5 align-middle text-[10px] font-semibold uppercase tracking-wide text-accent-700">{{ $group['badge'] }}</span>@endif</h3>
                        <p class="mt-2 flex-1 text-sm leading-6 text-slate-600">{{ $group['summary'] }}</p>
                        <ul class="mt-5 flex flex-wrap gap-2" aria-label="{{ $group['name'] }} businesses">
                            @foreach ($group['items'] as $industry)
                                <li><a href="{{ $industry['url'] }}" class="inline-flex rounded-full bg-slate-50 px-3 py-1 text-xs font-medium text-slate-700 ring-1 ring-slate-200 transition hover:bg-brand-50 hover:text-brand-700 hover:ring-brand-200">{{ $industry['short'] }}</a></li>
                            @endforeach
                        </ul>
                    </div>
                @endforeach
            </div>
            <div class="mt-10 text-center" data-reveal>
                <a href="{{ route('site.industries') }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700 hover:text-brand-800">See every industry <x-site.icon name="arrow-right" class="h-4 w-4" /></a>
            </div>
        </div>
    </section>

    <section class="mx-auto max-w-7xl px-4 py-24 sm:px-6 lg:px-8 lg:py-28">
        <x-site.section-heading eyebrow="Multi-branch" title="One account for every location you run" lead="Open another shop, a warehouse or an office in a new city without starting over. Products, customers and suppliers stay shared, each branch records its own work, and you see every branch side by side — with stock in one pool, or held by each branch and moved on transfers once you switch it on." />
        <div class="mt-14 grid grid-cols-1 gap-5 md:grid-cols-3">
            @foreach ([
                ['store', 'Shops with more than one location', 'A second shop across town keeps its own sales, udhaar and expenses from the same products — and, with stock per branch on, sells only what’s on its own shelves.'],
                ['box', 'Online sellers with a warehouse', 'Run your warehouse as its own branch, with its stock-ins and sales recorded separately. With stock per branch on, online and WhatsApp orders sell from your main branch’s shelves.'],
                ['chart', 'Companies with several offices', 'Tie staff to their office, compare every branch side by side, and keep one balance per customer across all of them.'],
            ] as $i => [$icon, $title, $text])
                <div class="rounded-2xl border border-slate-200 bg-white p-6" data-reveal style="--reveal-delay: {{ $i * 80 }}ms">
                    <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-brand-50 text-brand-600"><x-site.icon :name="$icon" /></span>
                    <h3 class="mt-5 text-base font-semibold text-slate-900">{{ $title }}</h3>
                    <p class="mt-2 text-sm leading-6 text-slate-600">{{ $text }}</p>
                </div>
            @endforeach
        </div>
        <div class="mt-10 text-center" data-reveal>
            <a href="{{ route('site.feature', 'multi-branch') }}" class="inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700 hover:text-brand-800">See how multi-branch works <x-site.icon name="arrow-right" class="h-4 w-4" /></a>
        </div>
    </section>

    <section class="relative overflow-hidden bg-brand-950 py-24 lg:py-32">
        <div class="pointer-events-none absolute inset-0" aria-hidden="true">
            <div class="site-drift absolute -right-40 top-0 h-[30rem] w-[30rem] rounded-full bg-emerald-500/20 blur-3xl"></div>
            <div class="site-drift absolute -left-40 bottom-0 h-[26rem] w-[26rem] rounded-full bg-brand-500/30 blur-3xl [animation-delay:-7s]"></div>
        </div>

        <div class="relative mx-auto grid grid-cols-1 max-w-7xl items-center gap-16 px-4 sm:px-6 lg:grid-cols-2 lg:px-8">
            <div>
                <x-site.section-heading align="left" :dark="true" eyebrow="WhatsApp commerce" title="Sell on WhatsApp while you serve the counter" lead="Your own WhatsApp chatbot shows customers what’s in stock, takes the order, and drops it into HisabOKitab for you to accept — in Urdu or English, whichever they write in." />

                <ul class="mt-10 grid grid-cols-1 gap-5 sm:grid-cols-2">
                    @foreach ([
                        ['chat', 'Chatbot ordering', 'Browse, add to cart and confirm — accepted orders become real sales with stock deducted.'],
                        ['bell', 'Order updates', 'Packed, ready for pickup, out for delivery — customers get a message at each step.'],
                        ['wallet', 'Payment reminders', 'A polite reminder listing exactly what is due and where it came from.'],
                        ['star', 'Restock alerts & reviews', '“Notify me” when an item is back, and a review request after delivery.'],
                    ] as $i => [$icon, $title, $text])
                        <li class="rounded-2xl border border-white/10 bg-white/5 p-5 backdrop-blur" data-reveal style="--reveal-delay: {{ $i * 90 }}ms">
                            <x-site.icon :name="$icon" class="h-6 w-6 text-emerald-300" />
                            <h3 class="mt-3 font-semibold text-white">{{ $title }}</h3>
                            <p class="mt-1.5 text-sm leading-6 text-brand-100/80">{{ $text }}</p>
                        </li>
                    @endforeach
                </ul>
            </div>

            <div class="flex justify-center" data-reveal="right">
                <div class="relative">
                    <div class="absolute -inset-8 rounded-full bg-emerald-400/10 blur-2xl" aria-hidden="true"></div>
                    <x-site.phone label="WhatsApp chat where a customer orders from the shop's chatbot" class="relative">
                        <x-site.mockup.chat />
                    </x-site.phone>
                </div>
            </div>
        </div>
    </section>

    <section class="mx-auto max-w-7xl px-4 py-24 sm:px-6 lg:px-8 lg:py-32">
        <div class="grid grid-cols-1 items-center gap-16 lg:grid-cols-2">
            <div class="order-2 lg:order-1" data-reveal="left">
                <x-site.browser url="hisabokitab.com/marketing/ads" label="Meta ad campaign showing spend, WhatsApp chats, orders and sales from the ad, running on Facebook, Instagram and WhatsApp Status">
                    <x-site.mockup.ads />
                </x-site.browser>
            </div>
            <div class="order-1 lg:order-2">
                <x-site.section-heading align="left" eyebrow="Social & ads" title="Post, promote and advertise — without leaving your shop software" lead="Turn any product into a ready-made post for your Facebook Page and Instagram, feed or Stories. Then boost it with a Meta ad that brings customers straight into your WhatsApp." />
                <ul class="mt-8 space-y-4">
                    @foreach ([
                        'Facebook & Instagram posts and Stories, scheduled from your product list',
                        'Ads that open a WhatsApp chat — on Facebook, Instagram and WhatsApp Status',
                        'See which ad brought which order, and what every rupee of ad spend returned',
                        'A hard spend cap you confirm before anything goes live',
                        'Share-to-WhatsApp kit, QR posters and happy-customer review posts',
                    ] as $i => $point)
                        <li class="flex gap-3 text-slate-700" data-reveal style="--reveal-delay: {{ $i * 70 }}ms">
                            <span class="mt-0.5 flex h-6 w-6 shrink-0 items-center justify-center rounded-full bg-accent-100 text-accent-600"><x-site.icon name="check" class="h-3.5 w-3.5" /></span>
                            {{ $point }}
                        </li>
                    @endforeach
                </ul>
            </div>
        </div>
    </section>

    <section class="bg-gradient-to-b from-slate-50 to-white py-24 lg:py-32">
        <div class="mx-auto max-w-7xl px-4 sm:px-6 lg:px-8">
            <x-site.section-heading eyebrow="Numbers you can trust" title="Know your real profit, and exactly who owes you what" lead="Most shops guess their margins and keep udhaar in a register. HisabOKitab does the arithmetic for you — and shows its working." />

            <div class="mt-16 grid grid-cols-1 gap-8 lg:grid-cols-2">
                <div data-reveal="left">
                    <x-site.browser url="hisabokitab.com/sales" label="Sale screen with batch costs and FIFO profit">
                        <x-site.mockup.pos />
                    </x-site.browser>
                    <h3 class="mt-6 text-lg font-semibold text-slate-900">FIFO batch costing on every sale</h3>
                    <p class="mt-2 text-slate-600">Bought the same item at three different prices? Each sale is costed at the true price of the batch it came from, oldest stock first, or closest to expiry first if you track expiry dates, so the profit you see is the profit you made.</p>
                </div>
                <div data-reveal="right">
                    <x-site.browser url="hisabokitab.com/udhaar" label="Customer udhaar ledger listing each due by its source">
                        <x-site.mockup.udhaar />
                    </x-site.browser>
                    <h3 class="mt-6 text-lg font-semibold text-slate-900">Udhaar that explains itself</h3>
                    <p class="mt-2 text-slate-600">Cash udhaar and unpaid sales roll into one total — itemised, so there’s never an argument about what’s owed.</p>
                </div>
            </div>
        </div>
    </section>

    <section class="mx-auto max-w-7xl px-4 py-24 sm:px-6 lg:px-8 lg:py-28">
        <div class="grid grid-cols-1 gap-6 md:grid-cols-2 lg:grid-cols-4">
            @foreach ([
                ['shield', 'Your data stays yours', 'Every business gets its own isolated records, staff, settings and invoice branding — nothing is ever mixed between accounts.'],
                    ['users', 'Staff roles & permissions', 'Decide who can sell, who can edit or cancel, and who can see cost prices — screen by screen.'],
                ['language', 'Help in your language', 'A guide on every screen in Roman Urdu and English, and a WhatsApp assistant that answers customers in the language they write in.'],
                ['chat', 'Support from a real person', 'Raise a support ticket from inside the app, attach a screenshot and follow the reply in the same place.'],
            ] as $i => [$icon, $title, $text])
                <div class="rounded-2xl bg-gradient-to-br from-brand-600 to-brand-800 p-7 text-white shadow-xl shadow-brand-900/20" data-reveal style="--reveal-delay: {{ $i * 100 }}ms">
                    <x-site.icon :name="$icon" class="h-7 w-7 text-accent-300" />
                    <h3 class="mt-4 text-lg font-semibold">{{ $title }}</h3>
                    <p class="mt-2 text-sm leading-6 text-brand-100">{{ $text }}</p>
                </div>
            @endforeach
        </div>

        @if (\App\Support\SiteFeatures::ROADMAP !== [])
            <div class="mt-10">
                <x-site.roadmap />
            </div>
        @endif

        <div class="mt-6 flex flex-col items-start gap-4 rounded-2xl border border-dashed border-slate-300 p-6 sm:flex-row sm:items-center sm:justify-between" data-reveal>
            <div>
                <p class="font-semibold text-slate-900">More ad channels</p>
                <p class="mt-1 text-sm text-slate-600">More ad channels are on the way, managed from the same dashboard.</p>
            </div>
            <div class="flex flex-wrap gap-2">
                @foreach (['Google Ads', 'YouTube Ads', 'LinkedIn Ads'] as $channel)
                    <span class="inline-flex items-center gap-2 rounded-full bg-slate-100 px-3 py-1.5 text-sm font-medium text-slate-700">{{ $channel }} <span class="rounded-full bg-accent-100 px-2 py-0.5 text-[10px] font-semibold uppercase tracking-wide text-accent-700">Coming soon</span></span>
                @endforeach
            </div>
        </div>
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
            <p class="mt-8 text-center text-sm text-slate-600" data-reveal>More questions about plans? <a href="{{ route('site.pricing') }}" class="font-semibold text-brand-700 hover:text-brand-800">See pricing</a> or <a href="{{ route('site.contact') }}" class="font-semibold text-brand-700 hover:text-brand-800">talk to us</a>.</p>
        </div>
    </section>

    <div class="pt-24">
        <x-site.cta />
    </div>
</x-site.layout>
