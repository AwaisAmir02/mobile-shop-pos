<?php

namespace App\Livewire\Concerns;

use App\Actions\Visits;
use App\Enums\LabOrderStatus;
use App\Models\Appointment;
use App\Models\LabOrder;
use App\Models\Patient;
use App\Models\ServiceItem;
use App\Models\Visit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The front desk's "Bill" on the OPD board: the consultation at the doctor's
 * fee, procedures picked from the service menu, and the visit's tests not
 * billed yet, on the payer's account (Visits::bill). A token billed without
 * the doctor having opened a record gets an empty visit, so every billed
 * consultation has one. The ER bills its arrivals' visits the same way
 * (openVisitBill). Needs PicksPaymentMethod and Toasts.
 */
trait BillsVisits
{
    public ?int $billingVisitId = null;

    /** @var list<string> service item ids */
    public array $procedureIds = [];

    public string $billDiscount = '';

    public string $billPaid = '';

    public function openBill(int $appointmentId): void
    {
        $appointment = Appointment::findOrFail($appointmentId);
        abort_if($appointment->patient_id === null, 404);
        $visit = Visit::query()->where('appointment_id', $appointment->id)->first()
            ?? Visits::start(Patient::findOrFail($appointment->patient_id), $appointment->employee_id, $appointment, Auth::user());

        $this->openVisitBill($visit);
    }

    protected function openVisitBill(Visit $visit): void
    {
        $this->billingVisitId = $visit->id;
        $this->procedureIds = [];
        $this->billDiscount = '';
        $this->paymentMethod = 'cash';
        $this->billPaid = (string) $this->billTotal();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'bill-visit');
    }

    public function updatedProcedureIds(): void
    {
        $this->billPaid = (string) max(0, $this->billTotal() - (float) $this->billDiscount);
    }

    public function bill(): void
    {
        $this->validate(['billDiscount' => ['nullable', 'numeric', 'min:0'], 'billPaid' => ['nullable', 'numeric', 'min:0']]);
        [$method, $account] = $this->chosenPaymentMethod();

        try {
            $sale = Visits::bill(Visit::findOrFail($this->billingVisitId), array_map(fn ($id) => ['service_item_id' => (int) $id], $this->procedureIds),
                (float) $this->billDiscount, (float) $this->billPaid, $method, $account, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->dispatch('close-modal', name: 'bill-visit');
        $this->toastSuccess('Billed, '.$sale->invoiceNumber().'.');
    }

    /** What the bill comes to before a discount. */
    protected function billTotal(): float
    {
        $visit = $this->billingVisitId ? Visit::find($this->billingVisitId) : null;

        if ($visit === null) {
            return 0.0;
        }

        $fee = Visits::fee($visit);
        $procedures = (float) ServiceItem::query()->whereIn('id', array_map('intval', $this->procedureIds))->sum('price');
        $labs = (float) LabOrder::query()->where('visit_id', $visit->id)->whereNull('sale_id')->where('status', '!=', LabOrderStatus::Cancelled->value)->sum('price');

        return round($fee + $procedures + $labs, 2);
    }

    /** @return array<string, mixed> */
    protected function billViewData(): array
    {
        return [
            'billTotal' => $this->billingVisitId ? $this->billTotal() : 0.0,
            'billOnAdmission' => $this->billingVisitId ? Visits::admissionFor(Visit::findOrFail($this->billingVisitId))?->admission_no : null,
            'procedures' => ServiceItem::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'price']),
            'billLabs' => $this->billingVisitId
                ? LabOrder::query()->where('visit_id', $this->billingVisitId)->whereNull('sale_id')->where('status', '!=', LabOrderStatus::Cancelled->value)->get(['id', 'test_name', 'price'])
                : collect(),
            'paymentAccounts' => $this->paymentAccounts(),
        ];
    }
}
