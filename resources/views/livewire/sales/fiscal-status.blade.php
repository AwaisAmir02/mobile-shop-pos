<?php

use App\Actions\FiscalReporting;
use App\Enums\FiscalEnvironment;
use App\Enums\FiscalStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\FiscalSubmission;
use Illuminate\Support\Facades\Auth;
use Livewire\Volt\Component;

/**
 * On a sale's page: where its report to the tax authority stands
 * (App\Actions\FiscalReporting), and "Send again" for one that is waiting
 * or wasn't accepted.
 */
new class extends Component
{
    use Toasts;

    public int $saleId;

    public function resend(int $id): void
    {
        abort_unless(Auth::user()->is_owner || Auth::user()->hasAccessTo('settings-integrations'), 403);
        $submission = FiscalSubmission::where('sale_id', $this->saleId)->findOrFail($id);
        $submission = FiscalReporting::resend($submission);

        $submission->status === FiscalStatus::Accepted
            ? $this->toastSuccess('Sent. '.$submission->authority->label().' number '.$submission->fiscal_number.'.')
            : $this->toastError($submission->error ?? 'Not sent yet.');
    }

    public function with(): array
    {
        return [
            'submissions' => FiscalSubmission::where('sale_id', $this->saleId)->orderBy('id')->get(),
            'canResend' => Auth::user()->is_owner || Auth::user()->hasAccessTo('settings-integrations'),
        ];
    }
}; ?>

<div>
    @if ($submissions->isNotEmpty())
        <div class="mb-4 space-y-2" data-fiscal-status>
            @foreach ($submissions as $submission)
                <div wire:key="fs-{{ $submission->id }}" class="flex flex-wrap items-start justify-between gap-2 rounded-xl border border-line bg-surface-raised p-3 text-sm">
                    <div class="min-w-0">
                        <p class="font-medium text-ink">{{ $submission->authority->label() }} {{ strtolower($submission->kind->label()) }}{{ $submission->environment === FiscalEnvironment::Sandbox ? ' (sandbox test)' : '' }}
                            @if ($submission->fiscal_number)<span class="font-mono text-ink-muted">{{ $submission->fiscal_number }}</span>@endif
                        </p>
                        @if ($submission->error)
                            <p class="text-ink-faint" data-fiscal-error>{{ $submission->error }}</p>
                        @endif
                    </div>
                    <div class="flex items-center gap-2">
                        <x-ui.badge :variant="$submission->status->variant()">{{ $submission->status->label() }}</x-ui.badge>
                        @if ($canResend && in_array($submission->status, [FiscalStatus::Rejected, FiscalStatus::Pending], true))
                            <x-ui.button size="sm" variant="secondary" wire:click="resend({{ $submission->id }})" wire:loading.attr="disabled">Send again</x-ui.button>
                        @endif
                    </div>
                </div>
            @endforeach
        </div>
    @endif
</div>
