<x-ui.card title="Tax and Contributions" class="mb-6">
    <form wire:submit="saveTax" class="space-y-5">
        <div class="space-y-2">
            <x-ui.checkbox wire:model.live="tax.payroll_tax_enabled" label="Withhold income tax on salaries (FBR salary slabs)" />
            <p class="ps-6 text-sm text-ink-faint">
                Each new payslip gets an "Income tax withheld" line, worked out over the tax year (July to June). Slabs loaded: tax year
                {{ implode(', ', $taxYears) }}. Turn it off for anyone it doesn't apply to on their employee record.
            </p>
        </div>

        <div class="space-y-3">
            <x-ui.checkbox wire:model.live="tax.eobi_enabled" label="EOBI" />
            @if ($tax['eobi_enabled'])
                <div class="grid grid-cols-1 gap-4 ps-6 sm:grid-cols-3">
                    <x-ui.field label="Wage EOBI is charged on" name="eobi_wage_base" for="eobiBase" help="Usually the minimum wage">
                        <x-ui.input wire:model="tax.eobi_wage_base" id="eobiBase" type="number" min="1" step="1" />
                    </x-ui.field>
                    <x-ui.field label="From pay (%)" name="eobi_employee_percent" for="eobiEmployee">
                        <x-ui.input wire:model="tax.eobi_employee_percent" id="eobiEmployee" type="number" min="0" max="20" step="0.01" />
                    </x-ui.field>
                    <x-ui.field label="From you (%)" name="eobi_employer_percent" for="eobiEmployer">
                        <x-ui.input wire:model="tax.eobi_employer_percent" id="eobiEmployer" type="number" min="0" max="20" step="0.01" />
                    </x-ui.field>
                </div>
            @endif
        </div>

        <div class="space-y-3">
            <x-ui.checkbox wire:model.live="tax.social_security_enabled" label="Social security (PESSI, SESSI...)" />
            @if ($tax['social_security_enabled'])
                <div class="grid grid-cols-1 gap-4 ps-6 sm:grid-cols-3">
                    <x-ui.field label="From you (% of pay)" name="social_security_percent" for="ssPercent">
                        <x-ui.input wire:model="tax.social_security_percent" id="ssPercent" type="number" min="0" max="20" step="0.01" />
                    </x-ui.field>
                    <x-ui.field label="Covers pay up to" name="social_security_ceiling" for="ssCeiling" help="Your province's limit. Blank: no limit">
                        <x-ui.input wire:model="tax.social_security_ceiling" id="ssCeiling" type="number" min="1" step="1" />
                    </x-ui.field>
                </div>
            @endif
        </div>

        <p class="text-sm text-ink-faint">
            Mark who is registered with EOBI and social security on each employee. Your own shares show on the payslip but are not added to Expenses:
            pay them to EOBI and the social security institution as you do now. Nothing is filed with FBR or any institution.
        </p>

        <x-ui.button type="submit" wire:loading.attr="disabled" wire:target="saveTax">Save</x-ui.button>
    </form>
</x-ui.card>
