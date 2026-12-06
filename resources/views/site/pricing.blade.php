@php
    // Business type first (owner decision D6, 2026-12-02): each card leads to that type's own pricing page.
    $groups = collect(\App\Enums\BusinessGroup::cases())->map(fn (\App\Enums\BusinessGroup $group) => [
        'group' => $group,
        'cheapest' => \App\Support\SitePricing::cheapestPlan($group),
    ]);

    $faqs = [\App\Support\SitePricing::perTypeFaq(), ...\App\Support\SitePricing::commonFaqs()];

    $schema = [
        [
            '@type' => 'FAQPage',
            'mainEntity' => collect($faqs)->map(fn ($faq) => ['@type' => 'Question', 'name' => $faq[0], 'acceptedAnswer' => ['@type' => 'Answer', 'text' => $faq[1]]])->all(),
        ],
    ];
@endphp

<x-site.layout title="POS Software Pricing in Pakistan: Plans in PKR" description="POS software prices in Pakistani rupees for shops, wholesalers, online sellers, service businesses, schools and restaurants: sales, stock, udhaar, returns and store credit on every plan." :schema="$schema" :breadcrumbs="[['Home', route('home')], ['Pricing', route('site.pricing')]]">
    <x-site.page-hero eyebrow="Pricing" title="Simple plans that grow with your business" lead="Choose your kind of business to see its plans. Every plan includes the tools your business needs. No hidden charges — ad spend is billed by Meta to your own account." />

    <section class="mx-auto max-w-7xl px-4 py-20 sm:px-6 lg:px-8">
        <h2 class="text-center text-xl font-bold text-slate-900">What kind of business are you?</h2>
        {{-- Seven groups: four across, then three (lg:col-span-3, then 4, of 12). --}}
        <div class="mt-8 grid grid-cols-1 gap-6 md:grid-cols-2 lg:grid-cols-12">
            @foreach ($groups as $i => ['group' => $group, 'cheapest' => $cheapest])
                <a href="{{ route('site.pricing.group', $group->slug()) }}" @class(['group flex flex-col rounded-3xl border border-slate-200 bg-white p-8 shadow-sm transition hover:-translate-y-1 hover:border-brand-200 hover:shadow-xl hover:shadow-brand-950/5', 'lg:col-span-3' => $i < 4, 'lg:col-span-4' => $i >= 4]) data-pricing-card="{{ $group->slug() }}" data-reveal style="--reveal-delay: {{ ($i < 4 ? $i : $i - 4) * 100 }}ms">
                    <h3 class="text-lg font-bold text-slate-900 group-hover:text-brand-700">{{ $group->label() }}</h3>
                    <p class="mt-2 flex-1 text-sm leading-6 text-slate-600">{{ $group->description() }}</p>
                    <ul class="mt-4 flex flex-wrap gap-2" aria-label="{{ $group->label() }} businesses">
                        @foreach ($group->signupCases() as $type)
                            <li class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-600">{{ $type->label() }}</li>
                        @endforeach
                    </ul>
                    <p class="mt-6 flex items-center justify-between gap-3 text-sm font-semibold text-brand-700">
                        <span>
                            @if ($cheapest)
                                From <span class="tabular-nums">{{ $cheapest->priceLabel() }}</span> / {{ $cheapest->intervalLabel() }}
                            @else
                                Talk to us
                            @endif
                        </span>
                        <span class="inline-flex items-center gap-1">See plans <x-site.icon name="arrow-right" class="h-4 w-4 transition group-hover:translate-x-0.5" /></span>
                    </p>
                </a>
            @endforeach
        </div>
    </section>

    <section class="mx-auto max-w-5xl px-4 pb-24 sm:px-6 lg:px-8">
        <div class="rounded-3xl border border-slate-200 bg-white p-8 shadow-sm sm:p-10" data-reveal>
            <h2 class="text-xl font-bold text-slate-900">Included in every plan</h2>
            <p class="mt-2 text-sm text-slate-600">Whichever business you run and whichever plan you pick, these are part of it, with the tools for your kind of business switched on for you.</p>
            <ul class="mt-6 grid grid-cols-1 gap-x-8 gap-y-3 text-sm text-slate-700 sm:grid-cols-2">
                @foreach (\App\Support\SitePricing::includedEverywhere() as $item)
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
