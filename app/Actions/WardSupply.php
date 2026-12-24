<?php

namespace App\Actions;

use App\Enums\AccessAction;
use App\Models\Admission;
use App\Models\MedicationOrder;
use App\Models\MedicationSupply;
use App\Models\Sale;
use App\Models\User;
use App\Support\AuditTrail;
use App\Support\DoseSchedule;
use App\Support\Quantity;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * The dispensary sends a ward its patients' ordered medicines: the doctor's
 * running orders for stocked medicines, supplied from stock (earliest expiry
 * first) as one sale on the admission's running bill, settled at discharge.
 * The nurse then gives the doses from that supply on the MAR, which moves no
 * stock itself. Typed-in medicines (not stocked) are bought outside, as with
 * an OPD prescription.
 */
class WardSupply
{
    /**
     * @param  array<int|string, mixed>  $quantities  by medication order id; a missing or 0 quantity isn't sent
     */
    public static function supply(Admission $admission, array $quantities, User $user): Sale
    {
        if (! $admission->isOpen()) {
            throw ValidationException::withMessages(['admission' => 'This patient has been discharged.']);
        }

        return DB::transaction(function () use ($admission, $quantities, $user) {
            $orders = MedicationOrder::withoutGlobalScopes()->where('admission_id', $admission->id)->active()->whereNotNull('product_id')
                ->whereIn('id', array_map('intval', array_keys($quantities)))->lockForUpdate()->get();
            $lines = [];
            $sent = [];

            foreach ($orders as $order) {
                $quantity = Quantity::normalize($quantities[$order->id] ?? 0);

                if ((float) $quantity <= 0) {
                    continue;
                }

                $lines[] = ['product_id' => $order->product_id, 'quantity' => $quantity, 'discount' => 0];
                $sent[$order->id] = $quantity;
            }

            if ($lines === []) {
                throw ValidationException::withMessages(['quantities' => 'Send at least one ordered medicine.']);
            }

            $sale = CreateSale::handle(
                lines: $lines,
                invoiceDiscount: 0,
                customerId: $admission->customer_id,
                userId: $user->id,
                saleDate: Carbon::now(DoseSchedule::TIMEZONE)->toDateString(),
                amountPaid: 0,
                shopId: $admission->shop_id,
                attributes: ['admission_id' => $admission->id],
            );

            foreach ($orders->whereIn('id', array_keys($sent)) as $order) {
                $supply = new MedicationSupply(['medication_order_id' => $order->id, 'admission_id' => $admission->id, 'product_id' => $order->product_id,
                    'quantity' => $sent[$order->id], 'sale_id' => $sale->id, 'user_id' => $user->id]);
                $supply->shop_id = $admission->shop_id;
                $supply->save();
            }

            AuditTrail::record($admission, AccessAction::Updated, 'Ward supply on bill #'.$sale->id, $user);

            return $sale;
        });
    }

    /** A day's supply to suggest: the doses due in the next 24 hours, or one for a when-needed order. */
    public static function suggested(MedicationOrder $order): int
    {
        if ($order->isWhenNeeded()) {
            return 1;
        }

        return max(1, DoseSchedule::slots($order, now(), now()->addDay())->count());
    }

    /**
     * What has gone to the ward against each order so far.
     *
     * @param  Collection<int, MedicationOrder>  $orders
     * @return Collection<int, float> by order id
     */
    public static function supplied(Collection $orders): Collection
    {
        if ($orders->isEmpty()) {
            return collect();
        }

        return MedicationSupply::withoutGlobalScopes()->standing()->whereIn('medication_order_id', $orders->pluck('id'))
            ->groupBy('medication_order_id')->selectRaw('medication_order_id, SUM(quantity) as total')->pluck('total', 'medication_order_id')
            ->map(fn ($total) => (float) $total);
    }

    /** The bill was cancelled: its stock came back, so its supplies no longer count. */
    public static function billCancelled(Sale $sale): void
    {
        MedicationSupply::withoutGlobalScopes()->where('sale_id', $sale->id)->standing()->update(['cancelled_at' => now()]);
    }
}
