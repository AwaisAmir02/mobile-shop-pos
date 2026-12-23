@props(['form'])

{{-- The online admission form's switch and link, on Enquiries for schools (App\Livewire\Concerns\TakesAdmissionEnquiries). --}}
<div {{ $attributes->class(['mb-4 flex flex-wrap items-center justify-between gap-3 rounded-xl border border-line bg-surface px-4 py-3 text-sm']) }} data-admission-form-link>
    <div class="min-w-0">
        <p class="font-semibold text-ink">Online admission form: {{ $form['on'] ? 'on' : 'off' }}</p>
        @if ($form['url'])
            <p class="mt-1 text-ink-muted">Share this link or put it on your website. Each application shows here as a website enquiry, due today.</p>
            <code class="mt-1.5 block break-all rounded-lg bg-surface-sunken px-3 py-1.5 text-ink" data-admission-url>{{ $form['url'] }}</code>
        @else
            <p class="mt-1 text-ink-muted">Parents apply for their child online, and each application lands here for you to follow up and admit.</p>
        @endif
    </div>
    @if ($form['canChange'])
        <div class="flex shrink-0 gap-2">
            @if ($form['url'])
                <x-ui.button size="sm" variant="ghost" wire:click="newAdmissionLink" wire:confirm="Make a new link? The old one stops working.">New link</x-ui.button>
            @endif
            <x-ui.button size="sm" :variant="$form['on'] ? 'secondary' : 'primary'" wire:click="toggleAdmissionForm" data-toggle-admission-form>{{ $form['on'] ? 'Turn off' : 'Turn on' }}</x-ui.button>
        </div>
    @endif
</div>
