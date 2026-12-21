<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Courier & Logistics C3: the cash a courier holds for its shippers. What a
 * rider hands in (cod_deposits), what is paid out to a shipper
 * (shipper_payouts, with one line per parcel), and the tax the courier
 * withholds from it at its own rate, off until it sets one.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('courier_settings', function (Blueprint $table) {
            $table->boolean('cod_tax_enabled')->default(false)->after('volumetric_divisor');
            // The courier's own figure: nothing here suggests or checks one.
            $table->decimal('cod_tax_rate', 5, 2)->nullable()->after('cod_tax_enabled');
        });

        Schema::create('cod_deposits', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            // Null: paid at the office by whoever collected the parcel.
            $table->foreignId('courier_rider_id')->nullable()->constrained()->restrictOnDelete();
            $table->date('deposit_date');
            // The COD of the parcels on it, what was counted, and the difference: an advance against the rider.
            $table->decimal('expected', 12, 2);
            $table->decimal('counted', 12, 2);
            $table->decimal('shortage', 12, 2)->default(0);
            $table->string('payment_method', 20)->nullable();
            $table->foreignId('shop_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->string('status', 20)->default('active');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'deposit_date']);
        });

        Schema::create('shipper_payouts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('branch_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('customer_id')->constrained()->restrictOnDelete();
            $table->date('payout_date');
            $table->decimal('cod_total', 12, 2);
            // The rate it was withheld at, kept with the payout; null when none was.
            $table->decimal('tax_rate', 5, 2)->nullable();
            $table->decimal('tax_withheld', 12, 2)->default(0);
            // The courier's charges, then the courier's own sales tax on them if it charges any.
            $table->decimal('charges', 12, 2)->default(0);
            $table->decimal('sales_tax', 12, 2)->default(0);
            $table->decimal('net_amount', 12, 2);
            $table->string('payment_method', 20)->nullable();
            $table->foreignId('shop_account_id')->nullable()->constrained()->nullOnDelete();
            $table->string('reference', 60)->nullable();
            // The bill for the charges, paid out of the COD.
            $table->foreignId('sale_id')->nullable()->constrained()->nullOnDelete();
            $table->string('note', 255)->nullable();
            $table->string('status', 20)->default('active');
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('cancelled_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['shop_id', 'payout_date']);
        });

        Schema::create('shipper_payout_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('shop_id')->constrained()->cascadeOnDelete();
            $table->foreignId('shipper_payout_id')->constrained()->cascadeOnDelete();
            $table->foreignId('consignment_id')->constrained()->cascadeOnDelete();
            $table->decimal('cod_amount', 12, 2)->default(0);
            $table->decimal('tax_withheld', 12, 2)->default(0);
            $table->decimal('charge', 12, 2)->default(0);
            $table->timestamps();
        });

        Schema::table('consignments', function (Blueprint $table) {
            // Its cash reached the office, and then its shipper. Cleared when that deposit or payout is cancelled.
            $table->foreignId('cod_deposit_id')->nullable()->after('charged_on')->constrained()->nullOnDelete();
            $table->foreignId('shipper_payout_id')->nullable()->after('cod_deposit_id')->constrained()->nullOnDelete();
        });

        // A shortage belongs to its deposit: cancelled with it, never on its own.
        Schema::table('employee_advances', fn (Blueprint $table) => $table->foreignId('cod_deposit_id')->nullable()->after('payslip_id')->constrained()->nullOnDelete());

        // Null: withheld from salaries. 'cod': withheld from shippers' COD.
        Schema::table('withholding_payments', fn (Blueprint $table) => $table->string('kind', 20)->nullable()->after('user_id'));
    }

    public function down(): void
    {
        Schema::table('withholding_payments', fn (Blueprint $table) => $table->dropColumn('kind'));
        Schema::table('employee_advances', fn (Blueprint $table) => $table->dropConstrainedForeignId('cod_deposit_id'));
        Schema::table('consignments', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cod_deposit_id');
            $table->dropConstrainedForeignId('shipper_payout_id');
        });

        foreach (['shipper_payout_items', 'shipper_payouts', 'cod_deposits'] as $table) {
            Schema::dropIfExists($table);
        }

        Schema::table('courier_settings', fn (Blueprint $table) => $table->dropColumn(['cod_tax_enabled', 'cod_tax_rate']));
    }
};
