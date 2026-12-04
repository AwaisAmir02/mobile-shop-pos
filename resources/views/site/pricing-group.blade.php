@php
    /** @var \App\Enums\BusinessGroup $group */
    $plans = \App\Models\Plan::availableTo($group);
    $offered = \App\Models\Plan::offeredFeatures($plans);
    $columns = match (true) {
        $plans->count() === 1 => 'mx-auto max-w-md',
        $plans->count() === 2 => 'mx-auto max-w-4xl md:grid-cols-2',
        $plans->count() === 3 => 'lg:grid-cols-3',
        default => 'md:grid-cols-2 xl:grid-cols-4',
    };

    // FeatureKey::Services is the mobile shop's counter services screen; said plainly here so it doesn't read
    // as the Services group's tools. Site copy only: the plan data is unchanged.
    $siteLabel = fn (string $label): string => $label === \App\Enums\FeatureKey::Services->label() ? 'Counter services (mobile shops)' : $label;

    $faqs = \App\Support\SitePricing::groupFaqs($group, $plans);
    $included = [...\App\Support\SitePricing::includedEverywhere(), ...\App\Support\SitePricing::groupTools($group)];

    $offers = $plans->map(fn ($plan) => [
        '@type' => 'Offer',
        'name' => $plan->name,
        'price' => (float) $plan->price,
        'priceCurrency' => 'PKR',
        'url' => route('site.signup', ['plan' => $plan->id, 'group' => $group->slug()]),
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

    $types = collect($group->signupCases())->map->label()->join(', ', ' and ');
@endphp

<x-site.layout :title="'Pricing for '.$group->label().': Plans in PKR'" :description="'HisabOKitab plans and prices in Pakistani rupees for '.lcfirst($group->label()).': '.$types.'. Sales, stock, udhaar and the tools for your kind of business on every plan.'" :schema="$schema" :breadcrumbs="[['Home', route('home')], ['Pricing', route('site.pricing')], [$group->label(), route('site.pricing.group', $group->slug())]]">
    <x-site.page-hero eyebrow="Pricing" :title="'Plans for '.lcfirst($group->label())" :lead="$group->description().' Every plan includes the tools for your kind of business. No hidden charges — ad spend is billed by Meta to your own account.'" />

    <nav class="mx-auto max-w-7xl px-4 pt-10 sm:px-6 lg:px-8" aria-label="Kind of business">
        <ul class="flex flex-wrap justify-center gap-2">
            @foreach (\App\Enums\BusinessGroup::cases() as $other)
                <li>
                    <a href="{{ route('site.pricing.group', $other->slug()) }}" @if ($other === $group) aria-current="page" @endif @class([
                        'inline-flex rounded-full border px-4 py-2 text-sm font-semibold transition',
                        'border-brand-600 bg-brand-600 text-white' => $other === $group,
                        'border-slate-200 bg-white text-slate-700 hover:border-brand-300 hover:text-brand-700' => $other !== $group,
                    ])>{{ $other->label() }}</a>
                </li>
            @endforeach
        </ul>
    </nav>

    <section class="mx-auto max-w-7xl px-4 py-16 sm:px-6 lg:px-8" data-pricing-group="{{ $group->slug() }}">
        @if ($plans->isEmpty())
            <div class="mx-auto max-w-xl rounded-3xl border border-slate-200 bg-white p-10 text-center shadow-sm" data-reveal>
                <h2 class="text-xl font-bold text-slate-900">Plans are being updated</h2>
                <p class="mt-2 text-slate-600">Talk to us and we’ll recommend the right setup for your business.</p>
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
                            @foreach ($plan->pricingLines($offered, $group) as $line)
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
                        <a href="{{ route('site.signup', ['plan' => $plan->id, 'group' => $group->slug()]) }}" @class([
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
            <p class="mt-2 text-sm text-slate-600">Whichever plan you pick, these are part of it, with the tools for {{ lcfirst($group->label()) }} switched on for you. Expiry date tracking is free and already on for kiryana stores, pharmacies and food businesses. Product variants, weighed and measured items, and expiry tracking for any other business are free too — ask us and we’ll switch them on.</p>
            <ul class="mt-6 grid grid-cols-1 gap-x-8 gap-y-3 text-sm text-slate-700 sm:grid-cols-2">
                @foreach ($included as $item)
                    <li class="flex gap-3"><x-site.icon name="check" class="h-5 w-5 shrink-0 text-brand-600" /><span>{{ $item }}</span></li>
                @endforeach
            </ul>
            <p class="mt-6 text-sm text-slate-600">Want the details? <a href="{{ route('site.features') }}" class="font-semibold text-brand-700 hover:text-brand-800">See every feature</a>.</p>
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
        </div>
    </section>

    <div class="pt-24">
        <x-site.cta title="Not sure which plan fits?" lead="Tell us about your business and we’ll recommend the right setup." :pricing-url="route('site.pricing.group', $group->slug())" />
    </div>
</x-site.layout>
