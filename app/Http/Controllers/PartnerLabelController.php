<?php

namespace App\Http\Controllers;

use App\Couriers\CourierException;
use App\Models\Consignment;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/** The partner courier's own label for a parcel handed on to them (ParcelForwards): a link they gave, or a PDF fetched with the courier's own account. */
class PartnerLabelController extends Controller
{
    public function __invoke(Consignment $parcel): RedirectResponse|Response
    {
        $forward = $parcel->forward ?? abort(404);
        $back = fn (string $message) => redirect()->route('parcels.show', $parcel)->with('label_error', $message);

        if ($forward->connection === null || ! $forward->connection->isActive()) {
            return $back($forward->courier->label().' isn\'t connected any more.');
        }

        try {
            $label = $forward->courier->provider()->label($forward->connection, $forward->asShipment());
        } catch (CourierException $e) {
            return $back($e->getMessage());
        }

        if ($label->url !== null) {
            return redirect()->away($label->url);
        }

        return response($label->pdf, 200, [
            'Content-Type' => 'application/pdf',
            'Content-Disposition' => 'inline; filename="label-'.preg_replace('/[^A-Za-z0-9-]/', '', $forward->tracking_number).'.pdf"',
        ]);
    }
}
