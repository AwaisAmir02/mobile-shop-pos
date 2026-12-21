<?php

namespace App\Couriers\Providers;

use App\Actions\ShipperAccess;
use App\Actions\ShipperBookings;
use App\Couriers\BookingRequest;
use App\Couriers\BookingResult;
use App\Couriers\CourierException;
use App\Couriers\CourierProvider;
use App\Couriers\LabelResult;
use App\Couriers\TrackingResult;
use App\Models\Consignment;
use App\Models\CourierConnection;
use App\Models\Customer;
use App\Models\Shipment;
use App\Models\Shop;
use App\Services\ParcelLabelPdfService;
use App\Support\ApiShopContext;
use App\Support\ShipperStanding;
use Illuminate\Validation\ValidationException;

/**
 * A courier company that itself runs on HisabOKitab (Courier Network N3),
 * booked by an online seller here as it would book Leopards. The seller
 * connects with the API key that courier gave it, the same key an outside
 * system would use. Both businesses are in this app, so nothing goes over
 * the network: each call does what the API does, inside the courier's shop.
 */
class NetworkCourierProvider implements CourierProvider
{
    public function credentialFields(): array
    {
        return [['key' => 'token', 'label' => 'API key', 'help' => 'Starts with '.ShipperAccess::TOKEN_PREFIX.'. Your courier gives you one, or you make it yourself in their shipper portal.', 'secret' => true]];
    }

    public function credentialHelp(): string
    {
        return 'For a courier company that uses HisabOKitab. Ask them for an API key, or make one in their shipper portal under Account.';
    }

    public function verify(CourierConnection $connection): array
    {
        return $this->with($connection, function (Customer $shipper, Shop $courier) use ($connection) {
            // Its own shop: the parcel would be both sides of the same books.
            if ($courier->id === ($connection->shop_id ?? auth()->user()?->shop_id)) {
                throw new CourierException('This key is for your own business. Use the one your courier gave you.');
            }

            return ['courier_name' => $courier->invoiceDisplayName()];
        });
    }

    public function cities(CourierConnection $connection): array
    {
        return $this->with($connection, fn (Customer $shipper) => ShipperBookings::cities($shipper)->mapWithKeys(fn (string $name) => [$name => $name])->all());
    }

    public function book(CourierConnection $connection, BookingRequest $request): BookingResult
    {
        return $this->with($connection, function (Customer $shipper) use ($request) {
            // One booking of a sale at a time: cancelled and booked again gets a new parcel, since cancelling frees its reference.
            [$parcel, $new] = ShipperBookings::book($shipper, [
                'reference' => $request->reference, 'receiver_name' => $request->consigneeName, 'receiver_phone' => $request->consigneePhone, 'receiver_address' => $request->consigneeAddress,
                'city' => $request->city, 'cod_amount' => $request->codAmount, 'weight_kg' => $request->weightGrams / 1000, 'pieces' => $request->pieces,
                'contents' => mb_substr($request->description, 0, 255), 'special_instructions' => $request->instructions,
            ]);

            if (! $new) {
                throw new CourierException('The courier already has parcel '.$parcel->tracking_number.' for '.$request->reference.'. Cancel it with them before booking it again.');
            }

            return new BookingResult($parcel->tracking_number, null, ['tracking_number' => $parcel->tracking_number]);
        });
    }

    public function track(CourierConnection $connection, Shipment $shipment): TrackingResult
    {
        return $this->with($connection, function (Customer $shipper) use ($shipment) {
            $parcel = $this->parcel($shipper, $shipment);
            $events = array_map(fn (array $step) => ['at' => $step['at']->toIso8601String(), 'status' => $step['label'], 'note' => $step['note']], ShipperStanding::steps($parcel));

            return new TrackingResult(ShipperStanding::shipmentStatus($parcel->status), ShipperStanding::label($parcel->status), $events);
        });
    }

    public function label(CourierConnection $connection, Shipment $shipment): LabelResult
    {
        return $this->with($connection, fn (Customer $shipper, Shop $courier) => new LabelResult(pdf: app(ParcelLabelPdfService::class)->output($courier, collect([$this->parcel($shipper, $shipment)]), ParcelLabelPdfService::LAYOUT_STICKER)));
    }

    public function cancel(CourierConnection $connection, Shipment $shipment): void
    {
        $this->with($connection, fn (Customer $shipper) => ShipperBookings::cancel($this->parcel($shipper, $shipment)));
    }

    protected function parcel(Customer $shipper, Shipment $shipment): Consignment
    {
        return ShipperBookings::find($shipper, (string) $shipment->tracking_number) ?? throw new CourierException('The courier has no parcel with this number.');
    }

    /** Runs in the courier's shop as the shipper the key belongs to. Its refusals become messages the seller can act on. */
    protected function with(CourierConnection $connection, callable $callback): mixed
    {
        $token = ShipperAccess::byToken((string) $connection->credential('token'));

        if ($token === null) {
            throw new CourierException('This key doesn\'t work: it may have been turned off. Ask your courier for a new one.');
        }

        return ApiShopContext::current()->run($token->shop_id, function () use ($token, $callback) {
            try {
                return $callback($token->customer, Shop::findOrFail($token->shop_id));
            } catch (ValidationException $e) {
                throw new CourierException('The courier said: '.collect($e->errors())->flatten()->first());
            }
        });
    }
}
