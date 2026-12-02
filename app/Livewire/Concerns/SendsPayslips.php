<?php

namespace App\Livewire\Concerns;

use App\Actions\PayslipDelivery;
use App\Models\Payslip;
use Illuminate\Validation\ValidationException;

/**
 * "Email payslip" on the payroll screens (Run Payroll, Payroll History). The
 * WhatsApp choice beside it is a plain wa.me link from
 * PayslipDelivery::whatsappLink(), so it needs nothing here. Uses the
 * screen's Toasts. Only payslips the viewer's branch can see are found.
 */
trait SendsPayslips
{
    public function emailPayslip(int $id): void
    {
        $payslip = Payslip::query()->inBranchOrShared()->with(['employee', 'shop'])->findOrFail($id);

        try {
            $to = PayslipDelivery::email($payslip);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Payslip emailed to '.$to.'.');
    }
}
