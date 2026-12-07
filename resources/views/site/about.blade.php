<x-site.layout title="About Us: Business Software Made in Pakistan" description="Business software made in Karachi for Pakistani shops, wholesalers, online sellers, services, schools, restaurants, factories and agencies: the counter, the ledger and WhatsApp in one app." :breadcrumbs="[['Home', route('home')], ['About', route('site.about')]]">
    <x-site.page-hero eyebrow="About us" title="Made for the businesses that keep Pakistan running" lead="The kiryana on the corner, the pharmacy down the street, the distributor’s van on its route, the seller packing orders from home and the salon booked out on a Saturday — they all juggle stock, udhaar, staff and customers on WhatsApp. HisabOKitab was built to keep up with all of it." />

    <section class="mx-auto max-w-7xl px-4 py-24 sm:px-6 lg:px-8">
        <div class="grid grid-cols-1 gap-16 lg:grid-cols-2 lg:items-center">
            <div class="space-y-6 text-lg leading-8 text-slate-600" data-reveal="left">
                <h2 class="text-3xl font-extrabold tracking-tight text-slate-900 sm:text-4xl">Hisab ab hua asaan.</h2>
                <p>Too many shopkeepers still close the day with a calculator, a register and a stack of WhatsApp chats. Profit is a guess, udhaar lives in someone’s memory, and online customers wait for a reply.</p>
                <p>We built HisabOKitab so that every sale, every rupee of udhaar and every WhatsApp order lands in one place — with the real cost behind it and a clear record of who owes what.</p>
                <p>As our shops grew, so did the app: purchase orders and vendor invoices, payroll, a live view of cash and bank balances, and branches that share one catalog while keeping their own records — and, when you switch it on, their own stock, moved between them on transfers.</p>
                <p>Every trade got the tools it asked for: IMEI checks, warranty and buybacks for mobile shops, salt search and a prescription register for pharmacies, packs and udhaar links for kiryana stores, sizes and exchanges for clothing and shoe shops — and returns, store credit and promotions for all of them.</p>
                <p>Then came the businesses beyond the counter: trade prices, credit limits, cheques, load sheets and schemes for wholesalers and distributors; courier payouts, returns and Daraz imports for online sellers; and appointments, job cards, memberships and staff commission for workshops, salons, spas, gyms and trainers.</p>
                <p>Schools and kitchens followed: family fee vouchers, attendance, exams and timetables for schools, colleges and academies; and tables, kitchen tickets, recipes, bookings and catering quotes for restaurants, home kitchens, bakeries and caterers.</p>
                <p>Then companies: production, work orders and job work for manufacturers; import shipments, landed cost and foreign-currency purchases for importers and trading houses; and milestone and retainer billing for agencies and software houses, with timesheets and project profit — and quotations and sales tax invoices for all three.</p>
                <p>Then we went further: the same dashboard posts to Facebook and Instagram and runs Meta ads that bring new customers straight into your WhatsApp.</p>
            </div>
            <div class="grid grid-cols-2 gap-4" data-reveal="right">
                @foreach ([[(string) count(\App\Enums\BusinessGroup::signupValues()), 'kinds of business in '.count(\App\Enums\BusinessGroup::cases()).' groups, one app'], ['2', 'languages on WhatsApp'], ['1', 'screen for counter & online'], ['100%', 'per-shop data isolation']] as $i => [$value, $label])
                    <div @class(['rounded-2xl p-6', 'bg-brand-600 text-white' => $i === 0 || $i === 3, 'bg-slate-50 ring-1 ring-slate-200' => $i === 1 || $i === 2])>
                        <p class="text-4xl font-extrabold tracking-tight">{{ $value }}</p>
                        <p @class(['mt-2 text-sm', 'text-brand-100' => $i === 0 || $i === 3, 'text-slate-600' => $i === 1 || $i === 2])>{{ $label }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    <section class="bg-slate-50">
        <div class="mx-auto max-w-7xl px-4 py-24 sm:px-6 lg:px-8">
            <x-site.section-heading eyebrow="What we believe" title="Software should earn its place on the counter" />
            <div class="mt-14 grid grid-cols-1 gap-6 md:grid-cols-3">
                @foreach ([
                    ['calculator', 'Numbers you can trust', 'If the profit or the udhaar is wrong, nothing else matters. Accuracy comes first in everything we build.'],
                    ['bolt', 'Fast at the counter', 'A customer is waiting. Every screen is designed to get the sale done in as few taps as possible.'],
                    ['heart', 'Built with shopkeepers', 'Features come from real shops — their routines, their customers and the way they actually talk.'],
                ] as $i => [$icon, $title, $text])
                    <div class="rounded-2xl bg-white p-7 shadow-sm ring-1 ring-slate-200" data-reveal style="--reveal-delay: {{ $i * 90 }}ms">
                        <span class="flex h-11 w-11 items-center justify-center rounded-xl bg-accent-50 text-accent-600"><x-site.icon :name="$icon" /></span>
                        <h3 class="mt-5 text-lg font-semibold text-slate-900">{{ $title }}</h3>
                        <p class="mt-2 text-sm leading-6 text-slate-600">{{ $text }}</p>
                    </div>
                @endforeach
            </div>
        </div>
    </section>

    <div class="pt-24">
        <x-site.cta />
    </div>
</x-site.layout>
