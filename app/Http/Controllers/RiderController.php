<?php

namespace App\Http\Controllers;

use App\Actions\ParcelDeliveries;
use App\Actions\Pickups;
use App\Actions\RunSheets;
use App\Enums\ConsignmentStatus;
use App\Models\Consignment;
use App\Models\CourierRider;
use App\Models\Pickup;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

/**
 * What the rider's phone sends (the My Parcels screen, rider.home). Plain
 * posts rather than Livewire actions, so the page can hold one and send it
 * again when the connection comes back; each is safe to receive twice.
 * Only ever this rider's own parcels and pickups: anyone else's is a 404.
 */
class RiderController extends Controller
{
    public function deliver(Request $request, int $parcel): JsonResponse
    {
        $parcel = $this->parcel($parcel);
        $request->validate(['photo' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp', 'max:6144']], ['photo.*' => 'This photo can\'t be used. Take it again.']);
        ParcelDeliveries::deliver($parcel, $request->string('received_by')->value(), $request->file('photo'), $request->string('code')->value(), $request->user()->id, byRider: true);

        return $this->done('Delivered.');
    }

    public function fail(Request $request, int $parcel): JsonResponse
    {
        ParcelDeliveries::fail($this->parcel($parcel), $request->string('reason')->value(), $request->string('note')->value(), $request->user()->id);

        return $this->done('Saved. Bring it back to the office, or try again later today.');
    }

    public function handBack(Request $request, int $parcel): JsonResponse
    {
        ParcelDeliveries::handBack($this->parcel($parcel), $request->string('received_by')->value(), $request->user()->id);

        return $this->done('Handed back.');
    }

    /** Couldn't deliver it earlier, trying once more on the same run. */
    public function tryAgain(Request $request, int $parcel): JsonResponse
    {
        $parcel = $this->parcel($parcel);

        if ($parcel->run_sheet_id === null) {
            if ($parcel->status !== ConsignmentStatus::Attempted || RunSheets::openFor($this->rider()) === null) {
                throw ValidationException::withMessages(['parcel' => 'This parcel is back at the office. Ask them to give it to you again.']);
            }

            RunSheets::dispatch($this->rider(), [$parcel->id], $request->user()->id);
        }

        return $this->done('It\'s on your list again.');
    }

    public function sendCode(int $parcel): JsonResponse
    {
        ParcelDeliveries::resendCode($this->parcel($parcel));

        return $this->done('Code sent.');
    }

    public function collect(Request $request, int $pickup): JsonResponse
    {
        $pickup = Pickup::query()->where('courier_rider_id', $this->rider()->id)->findOrFail($pickup);
        Pickups::collect($pickup, $request->input('count'), array_values(array_filter((array) $request->input('parcels', []), 'is_scalar')), $request->user()->id);

        return $this->done('Collected.');
    }

    protected function rider(): CourierRider
    {
        return CourierRider::forUser(auth()->user()) ?? abort(404);
    }

    protected function parcel(int $id): Consignment
    {
        return Consignment::query()->where('courier_rider_id', $this->rider()->id)->findOrFail($id);
    }

    protected function done(string $message): JsonResponse
    {
        return response()->json(['message' => $message]);
    }
}
