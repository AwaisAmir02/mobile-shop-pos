<?php

use App\Actions\FeeChallans;
use App\Actions\FeeVouchers;
use App\Enums\FeeChargeKind;
use App\Livewire\Concerns\Toasts;
use App\Models\FeeCharge;
use App\Models\FeeVoucher;
use App\Models\SalePayment;
use App\Models\Student;
use App\Services\FeeVoucherPdfService;
use App\Support\ClassScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One fee voucher: its lines child by child, what was paid on it, and the
 * changes a school makes after issuing one. A bill can't be edited, so:
 * with nothing paid yet, a fine or concession reissues the voucher at once
 * (FeeVouchers::reissue); once money is on it, the change waits for the
 * family's next voucher.
 */
new #[Layout('layouts.app')] #[Title('Fee Voucher')] class extends Component
{
    use Toasts;

    public FeeVoucher $voucher;

    public string $adjustKind = 'fine';
    public string $adjustAmount = '';
    public string $adjustReason = '';
    public string $adjustStudent = '';
    public string $cancelReason = '';

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    public function mount(FeeVoucher $voucher): void
    {
        $sections = ClassScope::sectionIdsFor(Auth::user());
        abort_unless($sections === null || Student::query()->where('customer_id', $voucher->customer_id)->whereIn('class_section_id', $sections)->exists(), 404);
        $this->voucher = $voucher;
    }

    protected function canSetup(): bool
    {
        return Auth::user()->hasAccessTo('fee-setup') && ! ClassScope::limited(Auth::user());
    }

    public function openAdjust(string $kind): void
    {
        abort_unless($this->canSetup(), 403);
        $this->adjustKind = FeeChargeKind::from($kind)->value;
        $this->reset(['adjustAmount', 'adjustReason', 'adjustStudent']);
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'adjust-form');
    }

    public function adjust(): void
    {
        abort_unless($this->canSetup(), 403);
        $kind = FeeChargeKind::from($this->adjustKind);
        $reason = trim($this->adjustReason) !== '' ? $this->adjustReason : $kind->label().': '.$this->voucher->number();

        try {
            $result = FeeVouchers::addCharge($this->voucher->family()->firstOrFail(), $kind, (float) $this->adjustAmount, $reason, $this->adjustStudent !== '' ? (int) $this->adjustStudent : null, null, Auth::id(), $this->voucher);
        } catch (ValidationException $e) {
            $this->setErrorBag(collect($e->errors())->mapWithKeys(fn ($m, $k) => [match ($k) { 'chargeAmount' => 'adjustAmount', 'chargeDescription' => 'adjustReason', default => $k } => $m])->all());

            return;
        }

        $this->dispatch('close-modal', name: 'adjust-form');

        if ($result['voucher'] !== null) {
            $this->toastSuccess('Reissued as '.$result['voucher']->number().'.');
            $this->redirectRoute('fee-vouchers.show', $result['voucher'], navigate: true);

            return;
        }

        $this->toastSuccess('Money is already paid on this voucher, so it goes on the family\'s next one.');
    }

    public function reissue(): void
    {
        abort_unless($this->canSetup(), 403);

        try {
            $new = FeeVouchers::reissue($this->voucher, Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        if ($new === null) {
            $this->toastSuccess('Cancelled. Nothing is left to bill for the month.');
            $this->voucher->refresh();

            return;
        }

        $this->toastSuccess('Reissued as '.$new->number().'.');
        $this->redirectRoute('fee-vouchers.show', $new, navigate: true);
    }

    public function cancel(): void
    {
        abort_unless($this->canSetup(), 403);

        try {
            FeeVouchers::cancel($this->voucher, $this->cancelReason, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        } catch (\RuntimeException $e) {
            $this->toastError($e->getMessage());

            return;
        }

        $this->dispatch('close-modal', name: 'cancel-voucher');
        $this->voucher->refresh();
        $this->toastSuccess('Cancelled. Its fees can be billed again; any fine or charge on it waits for the next voucher.');
    }

    public function download(FeeVoucherPdfService $pdf): StreamedResponse
    {
        return $pdf->download($this->voucher);
    }

    public function with(): array
    {
        $this->voucher->load(['sale' => fn ($q) => $q->withoutGlobalScopes()->withSum('payments', 'amount')->withSum('returns', 'due_reduction'), 'family', 'replaces']);
        $items = $this->voucher->items()->withoutGlobalScopes()->get();
        $students = Student::query()->with('section.schoolClass')->whereIn('id', $items->pluck('student_id')->filter()->unique())->get()->keyBy('id');

        return [
            'challan' => $this->voucher->isCancelled() ? $this->voucher->challan_no : FeeChallans::numberFor($this->voucher),
            'groups' => $items->groupBy(fn ($item) => $item->student_id ?? 0)->map(fn ($lines, $id) => ['student' => $students->get($id), 'lines' => $lines]),
            'payments' => SalePayment::query()->where('sale_id', $this->voucher->sale_id)->where('amount', '!=', 0)->orderBy('id')->get(),
            'replacedBy' => FeeVoucher::query()->where('replaces_voucher_id', $this->voucher->id)->first(),
            'children' => Student::query()->where('customer_id', $this->voucher->customer_id)->where('status', \App\Enums\StudentStatus::Active->value)->orderBy('name')->get(),
            'canSetup' => $this->canSetup(),
            'canReissue' => FeeVouchers::canReissue($this->voucher),
            'onIt' => FeeCharge::query()->where('sale_id', $this->voucher->sale_id)->get(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('fee-vouchers.index', ['month' => $voucher->period->format('Y-m')]) }}" back-label="Fee Vouchers" subtitle="{{ $voucher->periodLabel() }} · {{ $voucher->family?->name }}">
            {{ $voucher->number() }}
            <x-slot name="actions">
                @if (auth()->user()->hasAccessTo('fee-vouchers') || auth()->user()->hasAccessTo('fee-setup'))
                    <x-ui.button href="{{ route('families.show', $voucher->customer_id) }}" wire:navigate>Family · Collect</x-ui.button>
                @endif
            </x-slot>
        </x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
        <x-ui.button variant="secondary" wire:click="download">Print</x-ui.button>
    </div>


    @if ($voucher->isCancelled())
        <x-ui.alert variant="warning" class="mb-4">Cancelled{{ $replacedBy ? ', reissued as ' : '.' }}@if ($replacedBy)<a href="{{ route('fee-vouchers.show', $replacedBy) }}" class="font-semibold underline" wire:navigate>{{ $replacedBy->number() }}</a>.@endif</x-ui.alert>
    @endif
    @if ($voucher->replaces)
        <p class="mb-4 text-sm text-ink-faint">Replaces {{ $voucher->replaces->number() }}.</p>
    @endif

    <div class="grid gap-4 lg:grid-cols-3">
        <x-ui.card :padding="false" class="lg:col-span-2">
            <div class="flex flex-wrap items-center justify-between gap-2 border-b border-line px-5 py-3">
                <span class="text-sm text-ink-muted">Issued {{ $voucher->issued_on->format('d M Y') }} · due <strong class="text-ink">{{ $voucher->due_on->format('d M Y') }}</strong>
                    @if ($challan)<span class="block" data-challan-no>Challan no. <strong class="text-ink tabular-nums">{{ $challan }}</strong></span>@endif</span>
                <x-ui.badge :variant="$voucher->statusVariant()">{{ $voucher->statusLabel() }}</x-ui.badge>
            </div>
            <table class="w-full text-sm" data-voucher-lines>
                @foreach ($groups as $group)
                    <tr><td colspan="3" class="px-5 pb-1 pt-3 font-semibold text-ink">{{ $group['student'] ? $group['student']->name.' · '.$group['student']->classLabel() : 'Family charges' }}</td></tr>
                    @foreach ($group['lines'] as $line)
                        <tr class="border-b border-line/60">
                            <td class="px-5 py-1.5 text-ink-muted">{{ $line->product_name }}</td>
                            <td class="py-1.5 text-right text-xs text-success">{{ (float) $line->discount_amount > 0 ? '− Rs '.number_format((float) $line->discount_amount, 0) : '' }}</td>
                            <td class="px-5 py-1.5 text-right tabular-nums">Rs {{ number_format((float) $line->line_total, 0) }}</td>
                        </tr>
                    @endforeach
                @endforeach
                @if ((float) $voucher->sale->discount_amount > 0)
                    <tr><td class="px-5 py-1.5 text-ink-muted" colspan="2">Concession</td><td class="px-5 py-1.5 text-right tabular-nums text-success">− Rs {{ number_format((float) $voucher->sale->discount_amount, 0) }}</td></tr>
                @endif
                <tr class="font-bold"><td class="px-5 py-3" colspan="2">Total</td><td class="px-5 py-3 text-right tabular-nums">Rs {{ number_format($voucher->total(), 0) }}</td></tr>
            </table>
        </x-ui.card>

        <div class="space-y-4">
            <x-ui.card>
                <p class="text-sm text-ink-faint">Still owed on this voucher</p>
                <p class="mt-1 text-display-sm font-extrabold tabular-nums" data-voucher-due>Rs {{ number_format($voucher->amountDue(), 0) }}</p>
                @foreach ($payments as $payment)
                    <p class="mt-1 flex justify-between text-sm text-ink-muted"><span>{{ $payment->payment_date->format('d M Y') }}</span><span class="tabular-nums">Rs {{ number_format((float) $payment->amount, 0) }}</span></p>
                @endforeach
            </x-ui.card>

            @if ($canSetup && ! $voucher->isCancelled())
                <x-ui.card>
                    <h2 class="text-sm font-bold text-ink">Change it</h2>
                    <p class="mt-1 text-xs text-ink-faint">{{ $canReissue ? 'Nothing is paid yet, so a change reissues this voucher at once.' : 'Money is paid on it, so a change goes on the family\'s next voucher.' }}</p>
                    <div class="mt-3 flex flex-wrap gap-2">
                        <x-ui.button size="sm" variant="secondary" wire:click="openAdjust('fine')" data-adjust="fine">Fine</x-ui.button>
                        <x-ui.button size="sm" variant="secondary" wire:click="openAdjust('concession')" data-adjust="concession">Concession</x-ui.button>
                        @if ($canReissue)
                            <x-ui.button size="sm" variant="secondary" wire:click="reissue" wire:confirm="Reissue with the current fees and anything waiting for the family?" data-reissue>Reissue</x-ui.button>
                        @endif
                        @if ($canReissue)
                            <x-ui.button size="sm" variant="ghost" x-on:click="$dispatch('open-modal', { name: 'cancel-voucher' })">Cancel</x-ui.button>
                        @endif
                    </div>
                </x-ui.card>
            @endif

            @if ($onIt->isNotEmpty())
                <x-ui.card>
                    <h2 class="text-sm font-bold text-ink">Added to this voucher</h2>
                    @foreach ($onIt as $charge)
                        <p class="mt-1 flex justify-between text-sm"><span>{{ $charge->description }}</span><span class="tabular-nums">{{ $charge->kind->reduces() ? '− ' : '' }}Rs {{ number_format((float) $charge->amount, 0) }}</span></p>
                    @endforeach
                </x-ui.card>
            @endif
        </div>
    </div>

    <x-ui.modal name="adjust-form" max-width="sm">
        <form wire:submit="adjust" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">{{ \App\Enums\FeeChargeKind::from($adjustKind)->label() }}</h2>
            <x-ui.field label="Amount (Rs)" name="adjustAmount" for="adjustAmount"><x-ui.input wire:model="adjustAmount" id="adjustAmount" type="number" step="1" min="1" /></x-ui.field>
            <x-ui.field label="For" name="adjustStudent" for="adjustStudent">
                <x-ui.select wire:model="adjustStudent" id="adjustStudent"><option value="">The family</option>@foreach ($children as $child)<option value="{{ $child->id }}">{{ $child->name }}</option>@endforeach</x-ui.select>
            </x-ui.field>
            <x-ui.field label="Reason" name="adjustReason" for="adjustReason" help="Shown on the voucher"><x-ui.input wire:model="adjustReason" id="adjustReason" /></x-ui.field>
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'adjust-form' })">Cancel</x-ui.button><x-ui.button type="submit">Apply</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="cancel-voucher" max-width="sm">
        <form wire:submit="cancel" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Cancel {{ $voucher->number() }}?</h2>
            <p class="text-sm text-ink-muted">Nothing is paid on it. Its fees can be billed again on a new voucher, and any fine or charge on it waits for the next one.</p>
            <x-ui.field label="Reason" name="cancelReason" for="cancelReason"><x-ui.input wire:model="cancelReason" id="cancelReason" /></x-ui.field>
            <x-ui.error :messages="$errors->get('cancelReason')" />
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'cancel-voucher' })">Back</x-ui.button><x-ui.button type="submit" variant="danger">Cancel voucher</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
