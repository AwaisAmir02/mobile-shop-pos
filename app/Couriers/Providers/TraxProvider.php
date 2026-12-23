<?php

namespace App\Couriers\Providers;

use App\Couriers\BookingRequest;
use App\Couriers\BookingResult;
use App\Couriers\CourierException;
use App\Couriers\CourierProvider;
use App\Couriers\LabelResult;
use App\Couriers\TrackingResult;
use App\Enums\ShipmentStatus;
use App\Models\CourierConnection;
use App\Models\Shipment;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * Trax COD API, also sold as Sonic (sonic.pk, "API Document - SONIC" v2). The
 * shop copies its API key from its own sonic.pk/cod account (Profile). The key
 * goes as the raw Authorization header; every JSON answer carries status 0 when
 * it worked. Parcels go out from one of the account's pickup addresses, read
 * when the shop connects. No status webhook, so tracking is polled.
 */
class TraxProvider implements CourierProvider
{
    public const BASE = 'https://sonic.pk/api/';

    /** Appendix A: Regular. */
    public const SERVICE_TYPE_REGULAR = 1;

    /** Appendix B: the item category; Trax lists the rest in the merchant's portal. */
    public const ITEM_PRODUCT_TYPE = 1;

    /** Appendix D: cash on delivery (a prepaid order is COD with nothing to collect). */
    public const PAYMENT_MODE_COD = 1;

    /** Appendix F: how Trax's own charges are settled. */
    public const CHARGES_MODE = 4;

    /** Appendix C, as the merchant picks it per account. */
    public const SHIPPING_MODES = ['1' => 'Rush', '2' => 'Saver Plus', '3' => 'Swift'];

    public function credentialFields(): array
    {
        return [
            ['key' => 'api_key', 'label' => 'API Key', 'help' => 'From your Trax (sonic.pk) COD account, at the bottom of your Profile.', 'secret' => true],
            ['key' => 'shipping_mode', 'label' => 'Delivery speed', 'help' => 'The Trax service your account books by default.', 'secret' => false,
                'options' => self::SHIPPING_MODES],
        ];
    }

    public function credentialHelp(): string
    {
        return 'You need a Trax (Sonic) COD merchant account. Log in at sonic.pk/cod, open your Profile and copy the API key shown at the bottom. '
            .'Add your pickup address in Trax first; we\'ll ask which one to use.';
    }

    protected function request(CourierConnection $connection): PendingRequest
    {
        return Http::timeout(25)->acceptJson()->withHeaders(['Authorization' => (string) $connection->credential('api_key')]);
    }

    /** @return array<string, mixed> */
    protected function call(CourierConnection $connection, string $method, string $path, array $data = []): array
    {
        try {
            $response = $method === 'GET'
                ? $this->request($connection)->get(self::BASE.$path, $data)
                : $this->request($connection)->asJson()->post(self::BASE.$path, $data);
        } catch (ConnectionException) {
            throw new CourierException('Couldn\'t reach Trax. Try again in a minute.');
        }

        $json = $response->json();

        if ($response->status() === 401 || $response->status() === 403) {
            throw new CourierException('Trax didn\'t accept the API key. Copy it again from your sonic.pk Profile.');
        }

        if (! is_array($json)) {
            throw new CourierException('Trax didn\'t accept the request (HTTP '.$response->status().').');
        }

        if (! $response->successful() || (int) ($json['status'] ?? 1) !== 0) {
            $errors = collect($json['errors'] ?? [])->flatten()->filter()->implode(' ');

            throw new CourierException('Trax said: '.(trim(($json['message'] ?? '').' '.$errors) ?: 'HTTP '.$response->status()));
        }

        return $json;
    }

    public function verify(CourierConnection $connection): array
    {
        $addresses = collect($this->call($connection, 'GET', 'pickup_addresses')['pickup_addresses'] ?? [])
            ->filter(fn ($row) => is_array($row) && isset($row['id']))
            ->map(fn ($row) => [
                'code' => (string) $row['id'],
                'label' => collect([$row['person_of_contact'] ?? null, $row['address'] ?? null, is_array($row['city'] ?? null) ? ($row['city']['name'] ?? null) : ($row['city'] ?? null)])
                    ->filter()->implode(', '),
            ])
            ->values()
            ->all();

        if ($addresses === []) {
            throw new CourierException('Your Trax account has no pickup address yet. Add one in your sonic.pk account, then connect again.');
        }

        return ['pickup_addresses' => $addresses];
    }

    public function cities(CourierConnection $connection): array
    {
        return Cache::remember('couriers:trax:cities', now()->addDay(), function () use ($connection) {
            return collect($this->call($connection, 'GET', 'cities')['cities'] ?? [])
                ->filter(fn ($city) => is_array($city) && isset($city['id'], $city['name']))
                ->mapWithKeys(fn ($city) => [(string) $city['id'] => (string) $city['name']])
                ->sort()
                ->all();
        });
    }

    public function book(CourierConnection $connection, BookingRequest $request): BookingResult
    {
        $pickup = $connection->setting('pickup_address_code') ?? throw new CourierException('Choose your Trax pickup address in Settings › Integrations › Couriers first.');

        $json = $this->call($connection, 'POST', 'shipment/book', [
            'service_type_id' => self::SERVICE_TYPE_REGULAR,
            'pickup_address_id' => (int) $pickup,
            'information_display' => 0,
            'consignee_city_id' => (int) $request->city,
            'consignee_name' => mb_substr($request->consigneeName, 0, 100),
            'consignee_address' => mb_substr($request->consigneeAddress, 0, 190),
            'consignee_phone_number_1' => $request->consigneePhone,
            'consignee_email_address' => $request->consigneeEmail ?: (string) ($connection->shop?->email ?? ''),
            'order_id' => $request->reference,
            'item_product_type_id' => self::ITEM_PRODUCT_TYPE,
            'item_description' => mb_substr($request->description !== '' ? $request->description : 'Parcel', 0, 190),
            'item_quantity' => max(1, $request->pieces),
            'item_insurance' => 0,
            'pickup_date' => now('Asia/Karachi')->toDateString(),
            'special_instructions' => mb_substr($request->instructions !== '' ? $request->instructions : 'n/a', 0, 190),
            'estimated_weight' => max(0.1, round($request->weightGrams / 1000, 2)),
            'shipping_mode_id' => (int) ($connection->credential('shipping_mode') ?? 1),
            'amount' => (int) round($request->codAmount),
            'payment_mode_id' => self::PAYMENT_MODE_COD,
            'charges_mode_id' => self::CHARGES_MODE,
            'open_shipment' => 0,
        ]);

        // The document's own sample spells the key with a space.
        $tracking = trim((string) ($json['tracking_number'] ?? $json['tracking number'] ?? ''));

        if ($tracking === '') {
            throw new CourierException('Trax booked the parcel but sent back no tracking number. Check your Trax portal before booking again.');
        }

        return new BookingResult($tracking, null, $json);
    }

    public function track(CourierConnection $connection, Shipment $shipment): TrackingResult
    {
        $details = $this->call($connection, 'GET', 'shipment/track', ['tracking_number' => $shipment->tracking_number, 'type' => 0])['details'] ?? null;

        if (! is_array($details)) {
            throw new CourierException('Trax has no tracking for '.$shipment->tracking_number.' yet.');
        }

        $events = collect($details['tracking_history'] ?? [])
            ->filter(fn ($row) => is_array($row))
            ->sortBy(fn ($row) => (int) ($row['timestamp'] ?? 0))
            ->map(fn ($row) => [
                'at' => isset($row['timestamp']) ? now()->setTimestamp((int) $row['timestamp'])->toIso8601String() : ($row['date_time'] ?? null),
                'status' => (string) ($row['status'] ?? ''),
                'note' => ($row['status_reason'] ?? null) ?: null,
            ])
            ->values()
            ->all();

        $courierStatus = (string) ($events === [] ? 'Booked' : end($events)['status']);

        return new TrackingResult(self::mapStatus($courierStatus), $courierStatus, $events, $details);
    }

    /** Trax's wording onto ours. Returns are checked before deliveries ("Return - Delivered to Shipper"). */
    public static function mapStatus(string $status): ShipmentStatus
    {
        $s = strtolower($status);

        return match (true) {
            str_contains($s, 'cancel') => ShipmentStatus::Cancelled,
            str_contains($s, 'return') && (str_contains($s, 'delivered') || str_contains($s, 'received by shipper')) => ShipmentStatus::Returned,
            str_contains($s, 'return') => ShipmentStatus::Returning,
            str_contains($s, 'delivered') && ! str_contains($s, 'undelivered') && ! str_contains($s, 'not delivered') => ShipmentStatus::Delivered,
            str_contains($s, 'out for delivery') => ShipmentStatus::OutForDelivery,
            str_contains($s, 'booked'), $s === '' => ShipmentStatus::Booked,
            default => ShipmentStatus::InTransit,
        };
    }

    /** The airway bill as a PDF (type 1; 0 is an image), behind the API key, so we fetch it and serve it. */
    public function label(CourierConnection $connection, Shipment $shipment): LabelResult
    {
        try {
            $response = $this->request($connection)->accept('application/pdf, application/json')
                ->get(self::BASE.'shipment/air_waybill', ['tracking_number' => $shipment->tracking_number, 'type' => 1]);
        } catch (ConnectionException) {
            throw new CourierException('Couldn\'t reach Trax. Try again in a minute.');
        }

        if ($response->successful() && str_starts_with($response->body(), '%PDF')) {
            return new LabelResult(pdf: $response->body());
        }

        throw new CourierException('Trax didn\'t send the airway bill. Print it from your Trax portal.');
    }

    public function cancel(CourierConnection $connection, Shipment $shipment): void
    {
        $this->call($connection, 'POST', 'shipment/cancel', ['tracking_number' => $shipment->tracking_number]);
    }
}
