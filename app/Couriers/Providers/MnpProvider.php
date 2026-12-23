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
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * M&P Express Logistics merchant COD API ("mycodapi"). The shop's username,
 * password, account number and pickup location ID are issued by M&P with API
 * access. Every call carries username and password; answers come back as a
 * one-row list with isSuccess "true"/"false" and a message.
 *
 * M&P publishes no API document that could be read for this build: only the
 * endpoint names were confirmed. Field names follow the merchant API as it is
 * commonly integrated, and every answer is read leniently (list or object,
 * either key case), so a small difference fails with M&P's own message rather
 * than a wrong booking. Check with couriers:try before a shop relies on it.
 * There is no label endpoint: the airway bill prints from the M&P portal.
 */
class MnpProvider implements CourierProvider
{
    public const BASE = 'https://mnpcourier.com/mycodapi/api/';

    /** Overnight; M&P confirms the services an account may book. */
    public const SERVICE = 'Overnight';

    /** The booking source M&P asks API clients to send. */
    public const INSERT_TYPE = 8;

    public function credentialFields(): array
    {
        return [
            ['key' => 'username', 'label' => 'API Username', 'help' => 'Given to you by M&P with API access.', 'secret' => false],
            ['key' => 'password', 'label' => 'API Password', 'help' => 'Given with the username.', 'secret' => true],
            ['key' => 'account_no', 'label' => 'Account No.', 'help' => 'Your M&P COD account number.', 'secret' => false],
            ['key' => 'location_id', 'label' => 'Pickup Location ID', 'help' => 'The pickup location M&P set up for your account.', 'secret' => false],
        ];
    }

    public function credentialHelp(): string
    {
        return 'You need an M&P COD merchant account with API access: ask your M&P account manager for the API username and password, your account number '
            .'and your pickup location ID. Airway bills print from your M&P portal.';
    }

    /** @return array<string, string> */
    protected function auth(CourierConnection $connection): array
    {
        return ['username' => (string) $connection->credential('username'), 'password' => (string) $connection->credential('password')];
    }

    /** @return array<string, mixed> the first row of M&P's answer */
    protected function call(CourierConnection $connection, string $method, string $path, array $data = []): array
    {
        try {
            /** @var Response $response */
            $response = $method === 'GET'
                ? Http::timeout(25)->acceptJson()->get(self::BASE.$path, $this->auth($connection) + $data)
                : Http::timeout(25)->acceptJson()->asJson()->post(self::BASE.$path, $this->auth($connection) + $data);
        } catch (ConnectionException) {
            throw new CourierException('Couldn\'t reach M&P. Try again in a minute.');
        }

        $json = $response->json();
        $row = is_array($json) && array_is_list($json) ? ($json[0] ?? null) : $json;

        if ($response->status() === 401 || $response->status() === 403) {
            throw new CourierException('M&P didn\'t accept the API username and password.');
        }

        if (! $response->successful() || ! is_array($row)) {
            throw new CourierException('M&P didn\'t accept the request (HTTP '.$response->status().').');
        }

        if (! filter_var(self::value($row, 'isSuccess'), FILTER_VALIDATE_BOOLEAN)) {
            throw new CourierException('M&P said: '.((string) (self::value($row, 'message') ?? '') ?: 'the request was refused.'));
        }

        return $row;
    }

    /** A key in any letter case: M&P's answers mix them. */
    protected static function value(array $row, string ...$keys): mixed
    {
        $lower = array_change_key_case($row, CASE_LOWER);

        foreach ($keys as $key) {
            if (array_key_exists(strtolower($key), $lower)) {
                return $lower[strtolower($key)];
            }
        }

        return null;
    }

    public function verify(CourierConnection $connection): array
    {
        if ($this->fetchCities($connection) === []) {
            throw new CourierException('M&P accepted the account but returned no cities. Check the account with M&P.');
        }

        return [];
    }

    /** @return array<string, string> name => name: M&P books by city name */
    protected function fetchCities(CourierConnection $connection): array
    {
        $row = $this->call($connection, 'GET', 'Branches/Get_Cities', ['AccountNo' => (string) $connection->credential('account_no')]);
        $list = self::value($row, 'City', 'Cities', 'data') ?? [];

        return collect(is_array($list) ? $list : [])
            ->map(fn ($city) => is_array($city) ? self::value($city, 'Name', 'CityName', 'City_Name') : $city)
            ->filter(fn ($name) => is_string($name) && trim($name) !== '')
            ->mapWithKeys(fn ($name) => [trim($name) => ucwords(strtolower(trim($name)))])
            ->sort()
            ->all();
    }

    public function cities(CourierConnection $connection): array
    {
        return Cache::remember('couriers:mnp:cities', now()->addDay(), fn () => $this->fetchCities($connection));
    }

    public function book(CourierConnection $connection, BookingRequest $request): BookingResult
    {
        $row = $this->call($connection, 'POST', 'Booking/InsertBookingData', [
            'consigneeName' => mb_substr($request->consigneeName, 0, 100),
            'consigneeAddress' => mb_substr($request->consigneeAddress, 0, 250),
            'consigneeMobNo' => $request->consigneePhone,
            'consigneeEmail' => $request->consigneeEmail ?? '',
            'destinationCityName' => $request->city,
            'pieces' => max(1, $request->pieces),
            'weight' => max(0.5, round($request->weightGrams / 1000, 2)),
            'codAmount' => (int) round($request->codAmount),
            'custRefNo' => $request->reference,
            'productDetails' => mb_substr($request->description !== '' ? $request->description : 'Parcel', 0, 250),
            'fragile' => 'No',
            'service' => self::SERVICE,
            'remarks' => mb_substr($request->instructions, 0, 250),
            'insuranceValue' => '0',
            'locationID' => (string) $connection->credential('location_id'),
            'AccountNo' => (string) $connection->credential('account_no'),
            'InsertType' => self::INSERT_TYPE,
        ]);

        $tracking = trim((string) (self::value($row, 'orderReferenceId', 'consignmentNo', 'cn', 'ConsignmentNumber') ?? ''));

        if ($tracking === '') {
            throw new CourierException('M&P accepted the booking but sent back no consignment number. Check your M&P portal before booking again.');
        }

        return new BookingResult($tracking, null, $row);
    }

    public function track(CourierConnection $connection, Shipment $shipment): TrackingResult
    {
        $row = $this->call($connection, 'GET', 'Tracking/Consignment_Tracking', ['consignment' => $shipment->tracking_number]);
        $detail = self::value($row, 'tracking_Details', 'TrackingDetails', 'Details') ?? [];
        $detail = is_array($detail) && array_is_list($detail) ? ($detail[0] ?? []) : $detail;

        if (! is_array($detail) || $detail === []) {
            throw new CourierException('M&P has no tracking for '.$shipment->tracking_number.' yet.');
        }

        $steps = self::value($detail, 'Details', 'History', 'Tracking') ?? [];

        $events = collect(is_array($steps) ? $steps : [])
            ->filter(fn ($step) => is_array($step))
            ->map(fn ($step) => [
                'at' => self::value($step, 'DateTime', 'Date', 'StatusDate'),
                'status' => (string) (self::value($step, 'Status', 'Detail') ?? ''),
                'note' => self::value($step, 'Location', 'Reason') ?: null,
            ])
            ->values()
            ->all();

        $courierStatus = (string) (self::value($detail, 'CNStatus', 'Status', 'CurrentStatus') ?? (end($events)['status'] ?? 'Booked'));

        return new TrackingResult(self::mapStatus($courierStatus), $courierStatus, $events, $row);
    }

    /** M&P's wording onto ours. Returns are checked before deliveries. */
    public static function mapStatus(string $status): ShipmentStatus
    {
        $s = strtolower($status);

        return match (true) {
            str_contains($s, 'cancel'), str_contains($s, 'void') => ShipmentStatus::Cancelled,
            str_contains($s, 'return') && (str_contains($s, 'delivered') || str_contains($s, 'shipper')) => ShipmentStatus::Returned,
            str_contains($s, 'return'), str_contains($s, 'rto') => ShipmentStatus::Returning,
            str_contains($s, 'delivered') && ! str_contains($s, 'undelivered') && ! str_contains($s, 'not delivered') => ShipmentStatus::Delivered,
            str_contains($s, 'out for delivery'), str_contains($s, 'on route') => ShipmentStatus::OutForDelivery,
            str_contains($s, 'booked'), $s === 'pending', $s === '' => ShipmentStatus::Booked,
            default => ShipmentStatus::InTransit,
        };
    }

    public function label(CourierConnection $connection, Shipment $shipment): LabelResult
    {
        throw new CourierException('M&P doesn\'t send labels to other software. Print the airway bill for '.$shipment->tracking_number.' from your M&P portal.');
    }

    public function cancel(CourierConnection $connection, Shipment $shipment): void
    {
        $this->call($connection, 'POST', 'Booking/VoidConsignment', ['consignmentNumberList' => [$shipment->tracking_number]]);
    }
}
