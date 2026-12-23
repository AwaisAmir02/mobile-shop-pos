<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Enums\ClinicalStatus;
use App\Models\Admission;
use App\Models\PatientPrescription;
use App\Models\PatientPrescriptionItem;
use App\Models\Sale;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The in-house dispensary gives out a signed prescription from stock: one
 * sale of its stocked medicines on the payer's account, through CreateSale,
 * so the shop's one stock (with expiry, earliest-expiry first) and its
 * receipts and dues are the same as any other sale. An inpatient's medicines
 * go on the admission's running bill unpaid, to settle at discharge. Typed-in
 * medicines (not stocked) are bought outside and aren't on the bill.
 */
class Dispensing
{
    /**
     * @param  array<int|string, mixed>  $quantities  by prescription item id; a missing or 0 quantity isn't given out
     */
    public static function dispense(PatientPrescription $prescription, array $quantities, float $amountPaid, ?string $method, ?int $accountId, User $user): Sale
    {
        if ($prescription->status !== ClinicalStatus::Signed) {
            throw ValidationException::withMessages(['prescription' => 'The doctor signs the prescription before it is given out.']);
        }

        if ($prescription->dispense_sale_id !== null) {
            throw ValidationException::withMessages(['prescription' => 'This prescription was already given out.']);
        }

        return DB::transaction(function () use ($prescription, $quantities, $amountPaid, $method, $accountId, $user) {
            $prescription = PatientPrescription::withoutGlobalScopes()->with('items', 'patient')->lockForUpdate()->findOrFail($prescription->id);
            $lines = [];

            foreach ($prescription->items->filter(fn (PatientPrescriptionItem $i) => $i->product_id !== null) as $item) {
                $quantity = Quantity::normalize($quantities[$item->id] ?? $item->quantity ?? 0);

                if ((float) $quantity <= 0) {
                    continue;
                }

                $lines[] = ['product_id' => $item->product_id, 'quantity' => $quantity, 'discount' => 0];
            }

            if ($lines === []) {
                throw ValidationException::withMessages(['quantities' => 'Give out at least one stocked medicine.']);
            }

            $admission = Admission::withoutGlobalScopes()->where('patient_id', $prescription->patient_id)->open()->first();

            $sale = CreateSale::handle(
                lines: $lines,
                invoiceDiscount: 0,
                customerId: $prescription->patient->customer_id,
                userId: $user->id,
                saleDate: Carbon::now('Asia/Karachi')->toDateString(),
                amountPaid: $admission !== null ? 0.0 : max(0.0, round($amountPaid, 2)),
                shopId: $prescription->shop_id,
                attributes: $admission !== null ? ['admission_id' => $admission->id] : [],
                paymentMethod: $admission !== null ? null : $method,
                shopAccountId: $admission !== null ? null : $accountId,
            );

            $prescription->forceFill(['dispense_sale_id' => $sale->id, 'dispensed_at' => now()])->save();
            AuditTrail::record($prescription, AccessAction::Updated, 'Given out on bill #'.$sale->id, $user);

            return $sale;
        });
    }
}
