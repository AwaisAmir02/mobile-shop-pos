<?php

namespace App\Actions;

use App\Enums\SaleLineKind;
use App\Enums\TheatreStatus;
use App\Models\Admission;
use App\Models\Employee;
use App\Models\OperationTheatre;
use App\Models\Patient;
use App\Models\Sale;
use App\Models\ServiceItem;
use App\Models\TheatreBooking;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Operation theatre bookings: a theatre, a surgeon (and an anaesthetist)
 * for a time, refused when either the theatre or one of the doctors is
 * already booked then. The procedure is usually a fixed-price package from
 * the service menu ("Packages"); once done it goes on the admission's
 * running bill, or on the payer account for a day case.
 */
class TheatreBookings
{
    /**
     * @param  array{theatre_id: int, surgeon_id: int, anaesthetist_id?: ?int, service_item_id?: ?int, procedure_name?: ?string, price?: mixed,
     *     starts_at: string, duration_minutes?: mixed}  $fields  starts_at in Pakistan time
     */
    public static function book(Patient $patient, array $fields, ?Admission $admission, User $user): TheatreBooking
    {
        return DB::transaction(function () use ($patient, $fields, $admission, $user) {
            $shopId = $patient->shop_id;
            $theatre = OperationTheatre::withoutGlobalScopes()->where('shop_id', $shopId)->where('is_active', true)->find((int) ($fields['theatre_id'] ?? 0));

            if ($theatre === null) {
                throw ValidationException::withMessages(['theatreId' => 'Choose one of your theatres.']);
            }

            $surgeon = (int) ($fields['surgeon_id'] ?? 0);
            $anaesthetist = ! empty($fields['anaesthetist_id']) ? (int) $fields['anaesthetist_id'] : null;
            $staff = Employee::withoutGlobalScopes()->where('shop_id', $shopId)->whereIn('id', array_filter([$surgeon, $anaesthetist]))->pluck('id')->all();

            if (! in_array($surgeon, $staff, true) || ($anaesthetist !== null && ! in_array($anaesthetist, $staff, true))) {
                throw ValidationException::withMessages(['surgeonId' => 'Choose the surgeon (and anaesthetist) from your staff.']);
            }

            $package = ! empty($fields['service_item_id']) ? ServiceItem::withoutGlobalScopes()->where('shop_id', $shopId)->find((int) $fields['service_item_id']) : null;
            $name = trim((string) ($fields['procedure_name'] ?? '')) ?: $package?->name;

            if ($name === null || $name === '') {
                throw ValidationException::withMessages(['procedureName' => 'Choose the package or type the procedure.']);
            }

            $start = Carbon::parse($fields['starts_at'], 'Asia/Karachi')->utc();
            $minutes = max(15, min(1440, (int) ($fields['duration_minutes'] ?? 60)));
            self::assertFree($shopId, $theatre->id, array_filter([$surgeon, $anaesthetist]), $start, $minutes, null);

            $booking = new TheatreBooking([
                'operation_theatre_id' => $theatre->id,
                'patient_id' => $patient->id,
                'admission_id' => $admission?->id,
                'employee_id' => $surgeon,
                'anaesthetist_id' => $anaesthetist,
                'service_item_id' => $package?->id,
                'procedure_name' => mb_substr($name, 0, 150),
                'price' => round(isset($fields['price']) && $fields['price'] !== '' ? (float) $fields['price'] : (float) ($package?->price ?? 0), 2),
                'starts_at' => $start,
                'duration_minutes' => $minutes,
                'user_id' => $user->id,
            ]);
            $booking->shop_id = $shopId;
            $booking->save();

            return $booking;
        });
    }

    public static function move(TheatreBooking $booking, TheatreStatus $status): TheatreBooking
    {
        $allowed = match ($booking->status) {
            TheatreStatus::Booked => [TheatreStatus::InProgress, TheatreStatus::Cancelled],
            TheatreStatus::InProgress => [TheatreStatus::Done, TheatreStatus::Cancelled],
            TheatreStatus::Done, TheatreStatus::Cancelled => [],
        };

        if (! in_array($status, $allowed, true)) {
            throw ValidationException::withMessages(['status' => 'A '.strtolower($booking->status->label()).' operation can\'t be marked '.strtolower($status->label()).'.']);
        }

        $booking->forceFill(['status' => $status])->save();

        return $booking;
    }

    /** A done operation's charge: on the open admission's running bill, else on the payer account. */
    public static function bill(TheatreBooking $booking, User $user): Sale
    {
        if ($booking->status !== TheatreStatus::Done || $booking->sale_id !== null) {
            throw ValidationException::withMessages(['booking' => 'Only a done operation not billed yet can be billed.']);
        }

        return DB::transaction(function () use ($booking, $user) {
            $line = [
                'kind' => $booking->service_item_id ? SaleLineKind::Service->value : SaleLineKind::Custom->value,
                'service_item_id' => $booking->service_item_id,
                'name' => $booking->procedure_name,
                'unit_price' => (string) (float) $booking->price,
                'quantity' => 1,
                'performed_by' => (string) $booking->employee_id,
            ];
            $admission = $booking->admission_id ? Admission::withoutGlobalScopes()->find($booking->admission_id) : null;
            $admission ??= Admission::withoutGlobalScopes()->where('patient_id', $booking->patient_id)->open()->first();

            $sale = $admission !== null && $admission->isOpen()
                ? Admissions::charge($admission, [$line], $user)
                : CreateSale::handle(lines: [], invoiceDiscount: 0, customerId: $booking->patient->customer_id, userId: $user->id,
                    saleDate: Carbon::now('Asia/Karachi')->toDateString(), amountPaid: 0, shopId: $booking->shop_id, services: [$line]);

            $booking->forceFill(['sale_id' => $sale->id])->save();

            return $sale;
        });
    }

    /** @param  list<int>  $doctors */
    protected static function assertFree(int $shopId, int $theatreId, array $doctors, Carbon $start, int $minutes, ?int $ignoreId): void
    {
        $end = $start->copy()->addMinutes($minutes);

        $clash = TheatreBooking::withoutGlobalScopes()->with('theatre')
            ->where('shop_id', $shopId)
            ->whereIn('status', TheatreStatus::holdingValues())
            ->when($ignoreId, fn ($q) => $q->whereKeyNot($ignoreId))
            ->where(fn ($q) => $q->where('operation_theatre_id', $theatreId)->orWhereIn('employee_id', $doctors)->orWhereIn('anaesthetist_id', $doctors))
            ->where('starts_at', '<', $end)
            ->get()
            ->first(fn (TheatreBooking $b) => $b->endsAt()->gt($start));

        if ($clash !== null) {
            $at = $clash->starts_at->copy()->timezone('Asia/Karachi')->format('d M g:i A');
            $what = $clash->operation_theatre_id === $theatreId ? $clash->theatre?->name.' is booked' : 'That doctor is in theatre';

            throw ValidationException::withMessages(['startsAt' => $what.' at '.$at.' ('.$clash->duration_minutes.' min).']);
        }
    }
}
