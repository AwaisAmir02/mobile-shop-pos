@php
    // One pricing page (owner, 2026-12-18): pick your kind of business from the dropdown and its own plans
    // show here. /pricing/{group} opens it on that kind; /pricing on the first. Every group's plans are on
    // the page, so switching needs no reload; site.js shows the chosen one and puts its address in the bar.
    /** @var \App\Enums\BusinessGroup|null $group */
    $group ??= null;
    $selected = $group ?? \App\Enums\BusinessGroup::cases()[0];

    // FeatureKey::Services is the mobile shop's counter services screen; said plainly here so it doesn't read
    // as the Salon & Gym or Repair groups' tools. Site copy only: the plan data is unchanged.
    $siteLabel = fn (string $label): string => $label === \App\Enums\FeatureKey::Services->label() ? 'Counter services (mobile shops)' : $label;

    $panels = collect(\App\Enums\BusinessGroup::cases())->map(function (\App\Enums\BusinessGroup $each) {
        $plans = \App\Models\Plan::availableTo($each);

        // Who each plan line is for: the same row audience that writes its "(for manufacturers)" (PlanRow::displayLabel),
        // by row key, as business type values. A line with no audience is for every type of the group. Display only:
        // the "Your business type" picker hides the lines that aren't for the chosen type.
        $audiences = collect(\App\Support\PlanCatalogue::listFor($each))
            ->filter(fn (\App\Support\PlanRow $row) => $row->audience !== [])
            ->mapWithKeys(fn (\App\Support\PlanRow $row) => [$row->key => array_map(fn (\App\Enums\BusinessCategory $type) => $type->value, $row->audience)])
            ->all();

        // The relabelled Services line above reads "(mobile shops)", so it is filtered as theirs too.
        if (in_array(\App\Enums\FeatureKey::Services, $each->planFeatures(), true)) {
            $audiences[\App\Enums\FeatureKey::Services->value] = [\App\Enums\BusinessCategory::MobileElectronics->value];
        }

        return [
            'group' => $each,
            'plans' => $plans,
            'audiences' => $audiences,
            // Only a group with more than one type and some lines for only some of them gets the type picker.
            'typed' => count($each->signupCases()) > 1 && $audiences !== [],
            'faqs' => \App\Support\SitePricing::groupFaqs($each, $plans),
            'columns' => match (true) {
                $plans->count() === 1 => 'mx-auto max-w-md',
                $plans->count() === 2 => 'mx-auto max-w-4xl md:grid-cols-2',
                $plans->count() === 3 => 'lg:grid-cols-3',
                default => 'md:grid-cols-2 xl:grid-cols-4',
            },
        ];
    });

    $current = $panels->firstWhere('group', $selected);
    $faqs = [\App\Support\SitePricing::perTypeFaq(), ...$current['faqs']];

    $offers = $current['plans']->map(fn ($plan) => [
        '@type' => 'Offer',
        'name' => $plan->name,
        'price' => (float) $plan->price,
        'priceCurrency' => 'PKR',
        'url' => route('site.signup', ['plan' => $plan->id, 'group' => $selected->slug()]),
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

    $title = $group === null ? 'POS Software Pricing in Pakistan: Plans in PKR' : 'Pricing for '.$group->label().': Plans in PKR';
    $description = $group === null
        ? 'POS software prices in Pakistani rupees for shops, wholesalers, online sellers, salons and gyms, repair workshops, schools, restaurants and companies: each kind of business has its own plans.'
        : 'HisabOKitab plans and prices in Pakistani rupees for '.$group->inSentence().': '.collect($group->signupCases())->map->label()->join(', ', ' and ').'. Sales, stock, udhaar and the tools for your kind of business.';
    $breadcrumbs = [['Home', route('home')], ['Pricing', route('site.pricing')], ...($group ? [[$group->label(), route('site.pricing.group', $group->slug())]] : [])];
@endphp

<x-site.layout :title="$title" :description="$description" :schema="$schema" :breadcrumbs="$breadcrumbs">
    <x-site.page-hero eyebrow="Pricing" title="Plans made for your kind of business" lead="Choose your kind of business to see its plans. Each plan shows everything that business can use: ticked if it’s included, crossed out if it isn’t. No hidden charges — ad spend is billed by Meta to your own account." />

    <section class="mx-auto max-w-7xl px-4 pt-12 sm:px-6 lg:px-8">
        <div class="mx-auto flex max-w-xl flex-col items-center gap-3 sm:flex-row sm:justify-center">
            <label for="pricing-group" class="text-sm font-semibold text-slate-700 sm:w-40 sm:shrink-0 sm:text-right">Your kind of business</label>
            <div class="relative w-full sm:w-80">
                <select id="pricing-group" data-pricing-picker class="w-full appearance-none rounded-full border border-slate-300 bg-white py-3 pl-5 pr-11 text-sm font-semibold text-slate-900 shadow-sm focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-200">
                    @foreach ($panels as $panel)
                        <option value="{{ $panel['group']->slug() }}" data-url="{{ route('site.pricing.group', $panel['group']->slug()) }}" data-title="Pricing for {{ $panel['group']->label() }}: Plans in PKR | {{ config('branding.name') }}" @selected($panel['group'] === $selected)>{{ $panel['group']->label() }}</option>
                    @endforeach
                </select>
            </div>
        </div>
        {{-- Display only: narrows each plan's list to the chosen type's lines. Shown by site.js, so never without script. --}}
        @foreach ($panels->where('typed', true) as $panel)
            <div data-pricing-type-picker="{{ $panel['group']->slug() }}" hidden>
                <div class="mx-auto mt-3 flex max-w-xl flex-col items-center gap-3 sm:flex-row sm:justify-center">
                    <label for="pricing-type-{{ $panel['group']->slug() }}" class="text-sm font-semibold text-slate-700 sm:w-40 sm:shrink-0 sm:text-right">Your business type</label>
                    <div class="relative w-full sm:w-80">
                        <select id="pricing-type-{{ $panel['group']->slug() }}" data-pricing-type="{{ $panel['group']->slug() }}" class="w-full appearance-none rounded-full border border-slate-300 bg-white py-3 pl-5 pr-11 text-sm font-semibold text-slate-900 shadow-sm focus:border-brand-500 focus:outline-none focus:ring-2 focus:ring-brand-200">
                            <option value="">All types</option>
                            @foreach ($panel['group']->signupCases() as $type)
                                <option value="{{ $type->value }}">{{ $type->label() }}</option>
                            @endforeach
                        </select>
                    </div>
                </div>
            </div>
        @endforeach
        <noscript>
            <ul class="mt-4 flex flex-wrap justify-center gap-2 text-sm">
                @foreach ($panels as $panel)
                    <li><a href="{{ route('site.pricing.group', $panel['group']->slug()) }}" class="font-semibold text-brand-700 underline">{{ $panel['group']->label() }}</a></li>
                @endforeach
            </ul>
        </noscript>
    </section>

    @foreach ($panels as $panel)
        @php($each = $panel['group'])
        <div data-pricing-panel="{{ $each->slug() }}" @if ($each !== $selected) hidden @endif>
            <section class="mx-auto max-w-7xl px-4 py-12 sm:px-6 lg:px-8" data-pricing-group="{{ $each->slug() }}">
                <div class="mx-auto mb-10 max-w-3xl text-center">
                    <p class="text-slate-600">{{ $each->description() }}</p>
                    <ul class="mt-4 flex flex-wrap justify-center gap-2" aria-label="{{ $each->label() }} businesses">
                        @foreach ($each->signupCases() as $type)
                            <li class="rounded-full bg-slate-100 px-3 py-1 text-xs font-medium text-slate-600">{{ $type->label() }}</li>
                        @endforeach
                    </ul>
                </div>

                @if ($panel['plans']->isEmpty())
                    <div class="mx-auto max-w-xl rounded-3xl border border-slate-200 bg-white p-10 text-center shadow-sm">
                        <h2 class="text-xl font-bold text-slate-900">Plans are being updated</h2>
                        <p class="mt-2 text-slate-600">Talk to us and we’ll recommend the right setup for your business.</p>
                        <a href="{{ route('site.contact') }}" class="mt-6 inline-flex items-center gap-2 rounded-full bg-accent-500 px-6 py-3 text-sm font-semibold text-white hover:bg-accent-600">Contact us <x-site.icon name="arrow-right" class="h-4 w-4" /></a>
                    </div>
                @else
                    <div class="grid grid-cols-1 gap-6 lg:items-stretch {{ $panel['columns'] }}">
                        @foreach ($panel['plans'] as $plan)
                            <div @class([
                                'relative flex flex-col rounded-3xl p-8',
                                'bg-gradient-to-b from-brand-700 to-brand-900 text-white shadow-2xl shadow-brand-900/30 lg:-my-4 lg:py-12' => $plan->is_featured,
                                'border border-slate-200 bg-white shadow-sm' => ! $plan->is_featured,
                            ]) data-plan-card="{{ $plan->id }}">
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
                                    @foreach ($plan->pricingLines() as $line)
                                        <li @class(['flex gap-3', 'opacity-50' => ! $line['included']]) @isset($panel['audiences'][$line['key']]) data-audience="{{ implode(' ', $panel['audiences'][$line['key']]) }}" @endisset>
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
                                <a href="{{ route('site.signup', ['plan' => $plan->id, 'group' => $each->slug()]) }}" @class([
                                    'mt-10 inline-flex items-center justify-center gap-2 rounded-full px-6 py-3 text-sm font-semibold transition hover:-translate-y-0.5',
                                    'bg-accent-500 text-white shadow-lg shadow-accent-600/30 hover:bg-accent-600' => $plan->is_featured,
                                    'bg-brand-600 text-white hover:bg-brand-700' => ! $plan->is_featured,
                                ])>Get started <x-site.icon name="arrow-right" class="h-4 w-4" /></a>
                            </div>
                        @endforeach
                    </div>
                @endif
            </section>

            <section class="bg-slate-50">
                <div class="mx-auto max-w-3xl px-4 py-20 sm:px-6">
                    <x-site.section-heading eyebrow="Questions" :title="'About plans for '.$each->inSentence()" />
                    <div class="mt-10 divide-y divide-slate-200 rounded-2xl border border-slate-200 bg-white">
                        @foreach ([\App\Support\SitePricing::perTypeFaq(), ...$panel['faqs']] as [$question, $answer])
                            <details class="group p-6">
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
        </div>
    @endforeach

    <section class="mx-auto max-w-5xl px-4 py-24 sm:px-6 lg:px-8">
        <div class="rounded-3xl border border-slate-200 bg-white p-8 shadow-sm sm:p-10" data-reveal>
            <h2 class="text-xl font-bold text-slate-900">Included in every plan</h2>
            <p class="mt-2 text-sm text-slate-600">Whichever business you run and whichever plan you pick, these are part of it. Expiry date tracking is free and already on for kiryana stores, pharmacies and food businesses. Product variants, weighed and measured items, and expiry tracking for any other business are free too — ask us and we’ll switch them on.</p>
            <ul class="mt-6 grid grid-cols-1 gap-x-8 gap-y-3 text-sm text-slate-700 sm:grid-cols-2">
                @foreach (\App\Support\SitePricing::includedEverywhere() as $item)
                    <li class="flex gap-3"><x-site.icon name="check" class="h-5 w-5 shrink-0 text-brand-600" /><span>{{ $item }}</span></li>
                @endforeach
            </ul>
            <p class="mt-6 text-sm text-slate-600">Want the details? <a href="{{ route('site.features') }}" class="font-semibold text-brand-700 hover:text-brand-800">See every feature</a>.</p>
        </div>
    </section>

    @if (\App\Support\SiteFeatures::ROADMAP !== [])
        <section class="mx-auto max-w-5xl px-4 pb-24 sm:px-6 lg:px-8">
            <x-site.roadmap />
        </section>
    @endif

    <x-site.cta title="Not sure which plan fits?" lead="Tell us about your business and we’ll recommend the right setup." :pricing-url="route('site.pricing.group', $selected->slug())" />
</x-site.layout>
