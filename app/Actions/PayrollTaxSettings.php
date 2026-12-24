<?php

namespace App\Actions;

use App\Models\Shop;
use Illuminate\Support\Facades\Validator;

/**
 * A shop's payroll tax switches and its own EOBI and social security figures
 * (App\Support\PayrollTax reads them). The rates differ by province and
 * change every year, so the shop enters them; the defaults are the usual
 * shares (EOBI 1% employee, 5% employer; social security 6% employer).
 */
class PayrollTaxSettings
{
    /** @return list<string> */
    public static function columns(): array
    {
        return ['payroll_tax_enabled', 'eobi_enabled', 'eobi_wage_base', 'eobi_employee_percent', 'eobi_employer_percent',
            'social_security_enabled', 'social_security_percent', 'social_security_ceiling'];
    }

    /** @param  array<string, mixed>  $input  keyed by columns() */
    public static function save(Shop $shop, array $input): Shop
    {
        $data = Validator::make($input, [
            'payroll_tax_enabled' => ['boolean'],
            'eobi_enabled' => ['boolean'],
            'eobi_wage_base' => ['nullable', 'required_if_accepted:eobi_enabled', 'numeric', 'min:1', 'max:9999999'],
            'eobi_employee_percent' => ['required', 'numeric', 'min:0', 'max:20'],
            'eobi_employer_percent' => ['required', 'numeric', 'min:0', 'max:20'],
            'social_security_enabled' => ['boolean'],
            'social_security_percent' => ['required', 'numeric', 'min:0', 'max:20'],
            'social_security_ceiling' => ['nullable', 'numeric', 'min:1', 'max:9999999'],
        ], ['eobi_wage_base.required_if_accepted' => 'Enter the wage EOBI is charged on (usually the minimum wage).'], [
            'eobi_wage_base' => 'EOBI wage', 'eobi_employee_percent' => 'employee share', 'eobi_employer_percent' => 'employer share',
            'social_security_percent' => 'social security rate', 'social_security_ceiling' => 'wage ceiling',
        ])->validate();

        foreach (['eobi_wage_base', 'social_security_ceiling'] as $column) {
            $data[$column] = ($data[$column] ?? '') !== '' ? $data[$column] : null;
        }

        $shop->forceFill($data)->save();

        return $shop;
    }
}
