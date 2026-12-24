{{-- Settings › Integrations › Tax authorities: the latest bills sent, with what the authority said. --}}
<x-ui.card title="Latest bills sent" description="Each bill with sales tax, as its authority answered. One that couldn't reach the authority is sent again by itself; fix one that wasn't accepted, then send it again." data-fiscal-submissions>
    @if ($submissions->isEmpty())
        <p class="text-sm text-ink-faint">Nothing sent yet.</p>
    @else
        <div class="divide-y divide-line">
            @foreach ($submissions as $submission)
                <div wire:key="fiscal-{{ $submission->id }}" class="flex flex-wrap items-start justify-between gap-3 py-3 first:pt-0 last:pb-0" data-fiscal-row="{{ $submission->status->value }}">
                    <div class="min-w-0 text-sm">
                        <p class="text-ink">
                            <a href="{{ route('sales.show', $submission->sale_id) }}" wire:navigate class="font-semibold text-link hover:underline">{{ $submission->sale?->invoiceNumber() }}</a>
                            · {{ $submission->authority->label() }} {{ strtolower($submission->kind->label()) }}{{ $submission->environment === \App\Enums\FiscalEnvironment::Sandbox ? ' · sandbox' : '' }}
                        </p>
                        @if ($submission->fiscal_number)
                            <p class="font-mono text-ink-muted">{{ $submission->fiscal_number }}</p>
                        @endif
                        @if ($submission->error)
                            <p class="text-ink-faint">{{ $submission->error }}</p>
                        @endif
                    </div>
                    <div class="flex items-center gap-2">
                        <x-ui.badge :variant="$submission->status->variant()">{{ $submission->status->label() }}</x-ui.badge>
                        @if (in_array($submission->status, [\App\Enums\FiscalStatus::Rejected, \App\Enums\FiscalStatus::Pending], true))
                            <x-ui.button size="sm" variant="secondary" wire:click="resend({{ $submission->id }})" wire:loading.attr="disabled" wire:target="resend({{ $submission->id }})">Send again</x-ui.button>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</x-ui.card>
