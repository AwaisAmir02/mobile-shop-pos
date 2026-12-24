    <x-ui.modal name="payslip-form" max-width="2xl">
        <form wire:submit="saveEdit" class="p-6">
            @if ($editing)
                <h2 class="text-lg font-semibold text-ink">{{ $editing->employee_name }}: {{ $editing->period->format('F Y') }}</h2>

                <div class="mt-5 grid grid-cols-1 gap-4 sm:grid-cols-3">
                    <x-ui.field :label="$editing->salary_type->rateLabel()" name="editRate" for="editRate">
                        <x-ui.input wire:model.live.debounce.400ms="editRate" id="editRate" type="number" min="0" step="0.01" />
                    </x-ui.field>
                    @if ($editing->salary_type === \App\Enums\SalaryType::Daily)
                        <x-ui.field label="Days Worked" name="editDays" for="editDays">
                            <x-ui.input wire:model.live.debounce.400ms="editDays" id="editDays" type="number" min="0" max="31" step="0.5" />
                        </x-ui.field>
                    @endif
                    <x-ui.field label="Advance Recovery" name="editAdvance" for="editAdvance" :help="'Owes Rs '.number_format($editBalance ?? 0, 2)">
                        <x-ui.input wire:model.live.debounce.400ms="editAdvance" id="editAdvance" type="number" min="0" step="0.01" />
                    </x-ui.field>
                </div>

                <div class="mt-5 space-y-3">
                    @foreach ($editLines as $key => $line)
                        <div class="grid grid-cols-[minmax(0,1fr)_8rem_auto] items-start gap-2" wire:key="edit-line-{{ $key }}">
                            @if ($line['kind'] === 'earning')
                                <x-ui.input wire:model="editLines.{{ $key }}.label" placeholder="Extra earning, like Bonus or Commission" aria-label="Earning name" />
                            @else
                                <x-ui.select wire:model.live="editLines.{{ $key }}.deduction_type_id" aria-label="Deduction type">
                                    <option value="">Choose a deduction</option>
                                    @foreach ($deductionTypes as $type)
                                        <option value="{{ $type->id }}">{{ $type->name }}</option>
                                    @endforeach
                                </x-ui.select>
                            @endif
                            <x-ui.input wire:model.live.debounce.400ms="editLines.{{ $key }}.amount" type="number" min="0" step="0.01" aria-label="Amount"
                                wire:key="edit-line-amount-{{ $key }}-{{ $line['deduction_type_id'] }}" />
                            <x-ui.button type="button" size="sm" variant="ghost" wire:click="removeLine({{ $key }})">Remove</x-ui.button>
                        </div>
                    @endforeach
                </div>

                <div class="mt-3 flex flex-wrap gap-2">
                    @if ($taxOn)
                        <x-ui.button type="button" size="sm" variant="secondary" wire:click="workOutTax" wire:target="workOutTax" wire:loading.attr="disabled">
                            Work out tax &amp; EOBI
                        </x-ui.button>
                    @endif
                    <x-ui.button type="button" size="sm" variant="secondary" wire:click="addLine('earning')">Add Earning</x-ui.button>
                    <x-ui.button type="button" size="sm" variant="secondary" wire:click="addLine('deduction')" :disabled="$deductionTypes->isEmpty()">Add Deduction</x-ui.button>
                    @if ($deductionTypes->isEmpty())
                        <a href="{{ route('payroll.deduction-types') }}" wire:navigate class="self-center text-sm font-medium text-link hover:underline">Set up deduction types →</a>
                    @endif
                </div>

                <x-ui.error :messages="$errors->get('payslip')" class="mt-3" />

                @php($working = $taxWorking ?: ($editing->tax_working ?? []))
                @if ($taxOn && ($working || $editing->employer_eobi || $editing->employer_social_security))
                    <div class="mt-4 rounded-lg border border-line px-4 py-3 text-sm text-ink-muted">
                        <p class="font-medium text-ink">How the tax was worked out</p>
                        <ul class="mt-1 list-disc space-y-0.5 ps-5">
                            @foreach ($working as $note)
                                <li>{{ $note }}</li>
                            @endforeach
                        </ul>
                        <p class="mt-2 text-xs text-ink-faint">
                            A suggestion from the slabs in the app: change any line above if your tax adviser says otherwise. Your own EOBI and social security
                            (not taken from pay) are worked out again when you save.
                        </p>
                    </div>
                @endif

                <dl class="mt-5 space-y-1 rounded-lg bg-surface-sunken px-4 py-3 text-sm">
                    <div class="flex justify-between"><dt class="text-ink-faint">Earnings</dt><dd>Rs {{ number_format($editPreview['gross'], 2) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-ink-faint">Deductions</dt><dd>Rs {{ number_format($editPreview['deductions'], 2) }}</dd></div>
                    <div class="flex justify-between"><dt class="text-ink-faint">Advance recovery</dt><dd>Rs {{ number_format((float) $editAdvance, 2) }}</dd></div>
                    <div class="flex justify-between font-semibold text-ink"><dt>Net pay</dt><dd>Rs {{ number_format($editPreview['net'], 2) }}</dd></div>
                </dl>

                <div class="mt-6 flex justify-end gap-3">
                    <x-ui.button type="button" variant="secondary" wire:click="closeEdit">Cancel</x-ui.button>
                    <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="saveEdit">Save Draft</x-ui.button>
                </div>
            @endif
        </form>
    </x-ui.modal>
