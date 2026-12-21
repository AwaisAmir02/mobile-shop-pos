<?php

namespace App\Http\Controllers\Shipper;

use App\Actions\ShipperBookings;
use App\Enums\ConsignmentStatus;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Store\StoreApiController;
use App\Models\Consignment;
use App\Models\Customer;
use App\Models\Shop;
use App\Services\ParcelLabelPdfService;
use App\Support\ShipperStanding;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/** The booking API a courier gives its shippers, docs/courier-api-v1.md. Runs inside AuthenticateShipperToken's courier, and only ever for that key's shipper. */
class ShipperApiController extends Controller
{
    protected const PAGE = 100;

    public function me(Request $request): JsonResponse
    {
        $shipper = $this->shipper($request);

        return response()->json(['data' => ['courier' => Shop::find($shipper->shop_id)?->invoiceDisplayName(), 'shipper' => $shipper->business_name ?: $shipper->name, 'cod' => array_map($this->money(...), ShipperStanding::cod($shipper)), 'server_time' => now()->toIso8601String()]]);
    }

    public function cities(Request $request): JsonResponse
    {
        return response()->json(['data' => ShipperBookings::cities($this->shipper($request))->values()]);
    }

    public function quote(Request $request): JsonResponse
    {
        return response()->json(['data' => array_map($this->money(...), ShipperBookings::quote($this->shipper($request), $request->string('city')->value(), $request->input('weight_kg'), $request->input('cod_amount')))]);
    }

    /** Up to 100 at once. Each stands alone: one with a mistake doesn't hold up the rest, and sending the same list again books nothing twice. */
    public function store(Request $request): JsonResponse
    {
        $parcels = $request->input('parcels');

        if (! is_array($parcels) || $parcels === [] || ! array_is_list($parcels)) {
            throw ValidationException::withMessages(['parcels' => 'Send a list of parcels.']);
        }

        if (count($parcels) > ShipperBookings::MAX) {
            throw ValidationException::withMessages(['parcels' => 'Up to '.ShipperBookings::MAX.' parcels in one request.']);
        }

        $shipper = $this->shipper($request);
        $results = [];

        foreach ($parcels as $data) {
            $data = is_array($data) ? $data : [];
            $reference = is_scalar($data['reference'] ?? null) ? (string) $data['reference'] : null;

            try {
                [$parcel, $new] = ShipperBookings::book($shipper, $data);
                $results[] = ['reference' => $reference, 'result' => $new ? 'booked' : 'already_booked', 'parcel' => $this->data($parcel)];
            } catch (ValidationException $e) {
                $results[] = ['reference' => $reference, 'result' => 'refused', 'errors' => self::fields($e)];
            }
        }

        $refused = count(array_filter($results, fn (array $row) => $row['result'] === 'refused'));

        return response()->json(['data' => $results, 'meta' => ['booked' => count($results) - $refused, 'refused' => $refused]], $refused === count($results) ? 422 : 200);
    }

    public function index(Request $request): JsonResponse
    {
        $status = $request->string('status')->value();
        $since = $request->string('updated_since')->value();
        $cursor = $request->string('cursor')->value();
        $errors = array_filter([
            'status' => $status !== '' && ConsignmentStatus::tryFrom($status) === null ? 'Not a status we use.' : null,
            'updated_since' => $since !== '' && strtotime($since) === false ? 'Send an ISO 8601 time.' : null,
            'cursor' => $cursor !== '' && ! ctype_digit($cursor) ? 'Send back next_cursor as we gave it.' : null,
        ]);

        if ($errors !== []) {
            throw ValidationException::withMessages($errors);
        }

        $shipper = $this->shipper($request);
        $rows = Consignment::withoutGlobalScopes()->where('shop_id', $shipper->shop_id)->where('customer_id', $shipper->id)
            ->when($status !== '', fn ($q) => $q->where('status', $status))
            ->when($since !== '', fn ($q) => $q->where('updated_at', '>=', Carbon::parse($since)->utc()))
            ->when($cursor !== '', fn ($q) => $q->where('id', '>', (int) $cursor))
            ->orderBy('id')->limit(self::PAGE + 1)->get();

        return response()->json(['data' => $rows->take(self::PAGE)->map($this->data(...))->values(), 'meta' => ['next_cursor' => $rows->count() > self::PAGE ? (string) $rows[self::PAGE - 1]->id : null]]);
    }

    public function show(Request $request, string $tracking): JsonResponse
    {
        $parcel = $this->parcel($request, $tracking);

        return response()->json(['data' => $this->data($parcel) + ['history' => array_map(fn (array $step) => ['at' => $step['at']->toIso8601String(), 'status' => $step['status']->value, 'label' => $step['label'], 'note' => $step['note']], ShipperStanding::steps($parcel))]]);
    }

    public function label(Request $request, string $tracking, ParcelLabelPdfService $pdf): Response
    {
        $parcel = $this->parcel($request, $tracking);
        $layout = $request->string('layout')->value() === ParcelLabelPdfService::LAYOUT_A4 ? ParcelLabelPdfService::LAYOUT_A4 : ParcelLabelPdfService::LAYOUT_STICKER;

        return response($pdf->output(Shop::findOrFail($parcel->shop_id), collect([$parcel]), $layout), 200, ['Content-Type' => 'application/pdf', 'Content-Disposition' => 'inline; filename="label-'.$parcel->tracking_number.'.pdf"']);
    }

    public function cancel(Request $request, string $tracking): JsonResponse
    {
        return response()->json(['data' => $this->data(ShipperBookings::cancel($this->parcel($request, $tracking)))]);
    }

    /** @return array<string, mixed> */
    protected function data(Consignment $parcel): array
    {
        return [
            'tracking_number' => $parcel->tracking_number, 'reference' => $parcel->reference, 'status' => $parcel->status->value, 'status_label' => ShipperStanding::label($parcel->status),
            'receiver_name' => $parcel->receiver_name, 'receiver_phone' => $parcel->receiver_phone, 'receiver_address' => $parcel->receiver_address, 'city' => $parcel->city_name,
            'cod_amount' => $this->money((float) $parcel->cod_amount), 'weight_kg' => number_format($parcel->weight_grams / 1000, 3, '.', ''), 'pieces' => $parcel->pieces,
            // Before sales tax. A returned parcel is charged return_charge instead.
            'charge' => $this->money($parcel->deliveredCharge()), 'return_charge' => $this->money((float) $parcel->return_charge),
            'received_by' => $parcel->status === ConsignmentStatus::Delivered ? $parcel->received_by : null, 'delivered_at' => $parcel->delivered_at?->toIso8601String(),
            'cod_paid' => $parcel->shipper_payout_id !== null, 'booked_at' => $parcel->created_at->toIso8601String(), 'updated_at' => $parcel->updated_at->toIso8601String(),
        ];
    }

    protected function shipper(Request $request): Customer
    {
        return $request->attributes->get('shipper');
    }

    protected function parcel(Request $request, string $tracking): Consignment
    {
        return ShipperBookings::find($this->shipper($request), $tracking) ?? abort(404);
    }

    protected function money(float $amount): string
    {
        return number_format($amount, 2, '.', '');
    }

    /** Our city_id is the API's city. @return array<string, string> */
    protected static function fields(ValidationException $e): array
    {
        return collect($e->errors())->mapWithKeys(fn (array $messages, string $key) => [$key === 'city_id' ? 'city' : $key => $messages[0]])->all();
    }
}
