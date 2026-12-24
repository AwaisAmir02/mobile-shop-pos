<x-site.layout title="Features: POS, Inventory, Udhaar, Payroll & WhatsApp" description="Every HisabOKitab feature: POS and invoices, returns and exchange, inventory with FIFO costing, purchase orders, udhaar, cash and bank balances, payroll, couriers and WhatsApp ordering." :breadcrumbs="[['Home', route('home')], ['Features', route('site.features')]]">
    <x-site.page-hero eyebrow="Features" title="Built around how Pakistani businesses really work" lead="Shop, wholesaler, online seller, salon, gym, workshop, school, restaurant, factory, importer or agency, with one branch or several — from the first scan at the counter to the supplier’s bill, a customer’s return, the month’s payroll and the WhatsApp message that brings a customer back, here’s everything HisabOKitab does." />

    <section>
        <div class="mx-auto max-w-7xl px-4 py-24 sm:px-6 lg:px-8">
            <h2 class="sr-only">All HisabOKitab features</h2>
            {{-- Each card keeps the anchor its section had on the old single page, so /features#whatsapp etc. still land in the right place. --}}
            <div class="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">
                @foreach (\App\Support\SiteFeatures::all() as $slug => $feature)
                    <a id="{{ $feature['anchor'] }}" href="{{ route('site.feature', $slug) }}" class="group flex scroll-mt-24 flex-col rounded-2xl border border-slate-200 bg-white p-6 transition duration-300 hover:-translate-y-1 hover:border-brand-200 hover:shadow-lg hover:shadow-brand-950/5" data-reveal style="--reveal-delay: {{ ($loop->index % 3) * 70 }}ms">
                        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-brand-50 text-brand-600"><x-site.icon :name="$feature['icon']" class="h-5 w-5" /></span>
                        <h3 class="mt-4 font-semibold text-slate-900 group-hover:text-brand-700">{{ $feature['name'] }}@if (! empty($feature['badge']))<span class="ml-1.5 inline-flex rounded-full bg-accent-100 px-2 py-0.5 align-middle text-[10px] font-semibold uppercase tracking-wide text-accent-700">{{ $feature['badge'] }}</span>@endif</h3>
                        <p class="mt-2 flex-1 text-sm leading-6 text-slate-600">{{ $feature['summary'] }}</p>
                        <span class="mt-4 inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700">Learn more <x-site.icon name="arrow-right" class="h-4 w-4 transition group-hover:translate-x-0.5" /></span>
                    </a>
                @endforeach
            </div>
        </div>
    </section>

    {{-- Trade-specific tools live on the Industries pages; #services kept for old links to the counter-services section. --}}
    <section id="services" class="scroll-mt-24 border-t border-slate-100">
        <div class="mx-auto max-w-7xl px-4 py-24 sm:px-6 lg:px-8">
            <x-site.section-heading eyebrow="Tools for your trade" title="Plus the screens your kind of business needs" lead="IMEIs and counter services for mobile shops, trade prices and load sheets for distributors, courier payouts for online sellers, appointments and job cards for service businesses, fee vouchers for schools, kitchen tickets for restaurants and production for factories — switched on for the business you run." />
            {{-- Eight groups: two rows of four (lg:col-span-3 of 12). --}}
            <div class="mt-14 grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-12">
                @php($groups = \App\Support\SiteIndustries::menu())
                @foreach ($groups as $i => $group)
                    {{-- Three across; a last card on its own row sits in the middle. --}}
                    <a href="{{ $group['url'] }}" @class(['group flex flex-col rounded-2xl border border-slate-200 bg-white p-6 transition duration-300 hover:-translate-y-1 hover:border-brand-200 hover:shadow-lg hover:shadow-brand-950/5', 'lg:col-span-4',
                        'lg:col-start-5' => count($groups) % 3 === 1 && $i === count($groups) - 1]) data-reveal style="--reveal-delay: {{ ($i % 4) * 70 }}ms">
                        <span class="flex h-10 w-10 items-center justify-center rounded-xl bg-accent-50 text-accent-600"><x-site.icon :name="$group['icon']" class="h-5 w-5" /></span>
                        <h3 class="mt-4 font-semibold text-slate-900 group-hover:text-brand-700">{{ $group['name'] }}@if ($group['badge'])<span class="ml-1.5 inline-flex rounded-full bg-accent-100 px-2 py-0.5 align-middle text-[10px] font-semibold uppercase tracking-wide text-accent-700">{{ $group['badge'] }}</span>@endif</h3>
                        <p class="mt-2 flex-1 text-sm leading-6 text-slate-600">{{ $group['summary'] }}</p>
                        <span class="mt-4 inline-flex items-center gap-1.5 text-sm font-semibold text-brand-700">See the tools <x-site.icon name="arrow-right" class="h-4 w-4 transition group-hover:translate-x-0.5" /></span>
                    </a>
                @endforeach
            </div>
        </div>
    </section>

    <section id="control" class="scroll-mt-24 bg-slate-50">
        <div class="mx-auto max-w-7xl px-4 py-24 sm:px-6 lg:px-8">
            <x-site.section-heading eyebrow="Control" title="Your shop, your rules" />
            <div class="mt-14 grid grid-cols-1 gap-6 md:grid-cols-3">
                @foreach ([
                    ['users', 'Roles & permissions', 'Choose exactly which screens each staff member can open — and who can edit, cancel or see cost prices.'],
                    ['shield', 'Isolated per shop', 'Every shop’s data is separated at the core. Your records are only ever visible to your team.'],
                    ['store', 'Your brand on everything', 'Your shop name and logo on invoices and posts.'],
                    ['language', 'A guide on every screen', 'Tap “?” on any screen for a short guide in Roman Urdu or English, showing only what applies to you.'],
                    ['chat', 'Help & support tickets', 'Raise a ticket from inside the app, attach a screenshot and follow our reply in the same place.'],
                    ['device', 'Phone, tablet or computer', 'Runs in the browser — nothing to install, and every device sees the same up-to-date records.'],
                ] as $i => [$icon, $title, $text])
                    <div class="rounded-2xl bg-white p-7 shadow-sm ring-1 ring-slate-200" data-reveal style="--reveal-delay: {{ $i * 90 }}ms">
                        <x-site.icon :name="$icon" class="h-7 w-7 text-brand-600" />
                        <h3 class="mt-4 text-lg font-semibold text-slate-900">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-slate-600">{{ $text }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    @if (\App\Support\SiteFeatures::ROADMAP !== [])
        <div class="mx-auto max-w-7xl px-4 pt-24 sm:px-6 lg:px-8">
            <x-site.roadmap />
        </div>
    @endif

    <div class="pt-24">
        <x-site.cta />
    </div>
</x-site.layout>
