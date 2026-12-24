<?php

namespace App\Actions;

use App\Models\BloodIssue;
use App\Models\LabOrder;
use App\Models\PatientPrescription;
use App\Models\Sale;
use App\Models\TheatreBooking;
use App\Models\Visit;

/**
 * What a cancelled bill gives back at a clinic or hospital: the visit, the
 * tests and the operation it billed can be billed again, and a prescription
 * it gave out can be given out again (the stock comes back with the sale),
 * as can a ward supply.
 * The clinical records themselves are untouched.
 */
class HealthBilling
{
    public static function billCancelled(Sale $sale): void
    {
        Visit::withoutGlobalScopes()->where('sale_id', $sale->id)->update(['sale_id' => null]);
        LabOrder::withoutGlobalScopes()->where('sale_id', $sale->id)->update(['sale_id' => null]);
        TheatreBooking::withoutGlobalScopes()->where('sale_id', $sale->id)->update(['sale_id' => null]);
        PatientPrescription::withoutGlobalScopes()->where('dispense_sale_id', $sale->id)->update(['dispense_sale_id' => null, 'dispensed_at' => null]);
        WardSupply::billCancelled($sale);
        BloodIssue::withoutGlobalScopes()->where('sale_id', $sale->id)->update(['sale_id' => null]);
    }
}
