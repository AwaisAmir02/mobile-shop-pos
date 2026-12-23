@props(['title', 'route', 'updated', 'lead'])

{{-- A plain legal page (Terms, Privacy): one column of headed sections, with the lawyer's-review note on top. --}}
<x-site.layout :title="$title" :description="$lead" :breadcrumbs="[['Home', route('home')], [$title, route($route)]]">
    <x-site.page-hero eyebrow="Legal" :title="$title" :lead="$lead" />

    <section class="mx-auto max-w-3xl px-4 py-16 sm:px-6 lg:px-8">
        <p class="rounded-xl bg-amber-50 px-4 py-3 text-sm text-amber-900 ring-1 ring-amber-200" data-legal-notice>
            This page is a general statement of how {{ config('app.name') }} works. It is not a substitute for a lawyer's review,
            and it will be updated once one has been done. Last updated {{ $updated }}.
        </p>
        <div class="mt-10 space-y-10 text-base leading-7 text-slate-600 [&_h2]:text-xl [&_h2]:font-bold [&_h2]:text-slate-900 [&_li]:mt-2 [&_p]:mt-3 [&_ul]:mt-3 [&_ul]:list-disc [&_ul]:pl-5">
            {{ $slot }}
        </div>
    </section>
</x-site.layout>
