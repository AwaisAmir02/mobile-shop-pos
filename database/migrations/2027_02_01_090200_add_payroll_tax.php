<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Payroll tax and contributions, worked out on each payslip and always
 * editable on the draft (App\Support\PayrollTax):
 *
 * - shops: income tax withholding on or off, EOBI with the wage it is
 *   charged on and the two shares, and provincial social security (PESSI,
 *   SESSI...) with its rate and the wage ceiling of who it covers.
 * - employees: who has tax withheld, who is registered with EOBI and who is
 *   covered by social security.
 * - deduction_types.statutory: the shop's own deduction types the app fills
 *   in (income_tax, eobi; StatutoryDeduction), so a recalculation replaces
 *   only those lines.
 * - payslips: the employer's own EOBI and social security, which are not
 *   taken from pay, and how the tax was worked out.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shops', function (Blueprint $table) {
            $table->boolean('payroll_tax_enabled')->default(false);
            $table->boolean('eobi_enabled')->default(false);
            $table->decimal('eobi_wage_base', 10, 2)->nullable();
            $table->decimal('eobi_employee_percent', 4, 2)->default(1);
            $table->decimal('eobi_employer_percent', 4, 2)->default(5);
            $table->boolean('social_security_enabled')->default(false);
            $table->decimal('social_security_percent', 4, 2)->default(6);
            $table->decimal('social_security_ceiling', 10, 2)->nullable();
        });

        Schema::table('employees', function (Blueprint $table) {
            $table->boolean('withhold_income_tax')->default(true);
            $table->boolean('eobi_covered')->default(false);
            $table->boolean('social_security_covered')->default(false);
        });

        Schema::table('deduction_types', fn (Blueprint $table) => $table->string('statutory', 20)->nullable());

        Schema::table('payslips', function (Blueprint $table) {
            $table->decimal('employer_eobi', 10, 2)->nullable();
            $table->decimal('employer_social_security', 10, 2)->nullable();
            $table->json('tax_working')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('payslips', fn (Blueprint $table) => $table->dropColumn(['employer_eobi', 'employer_social_security', 'tax_working']));
        Schema::table('deduction_types', fn (Blueprint $table) => $table->dropColumn('statutory'));
        Schema::table('employees', fn (Blueprint $table) => $table->dropColumn(['withhold_income_tax', 'eobi_covered', 'social_security_covered']));
        Schema::table('shops', fn (Blueprint $table) => $table->dropColumn(['payroll_tax_enabled', 'eobi_enabled', 'eobi_wage_base', 'eobi_employee_percent',
            'eobi_employer_percent', 'social_security_enabled', 'social_security_percent', 'social_security_ceiling']));
    }
};
