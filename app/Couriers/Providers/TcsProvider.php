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
use DateTimeInterface;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * TCS e-commerce API (TCS "API User Guide" v1.0, envio.tcscourier.com/COD-API-UserManual.pdf).
 * A shop becomes a TCS client first; TCS then issues its client id and secret
 * (for the bearer token) and its API username and password (for the access
 * token every call also carries in its body). UAT runs on devconnect, live on
 * ociconnect, and TCS only opens live access after a passed UAT.
 *
 * Bookings go out from one of the account's cost centres (its pickup
 * addresses), read when the shop connects. The guide documents its GET calls
 * with a JSON body; they are sent here as query parameters. No status
 * webhook, so tracking is polled (couriers:refresh).
 */
class TcsProvider implements CourierProvider
{
    public const LIVE = 'https://ociconnect.tcscourier.com/';

    public const UAT = 'https://devconnect.tcscourier.com/';

    /** Overnight, the guide's own example; TCS confirms the codes an account may use. */
    public const SERVICE_CODE = 'O';

    public function credentialFields(): array
    {
        return [
            ['key' => 'client_id', 'label' => 'Client ID', 'help' => 'Given to you by TCS for API access.', 'secret' => false],
            ['key' => 'client_secret', 'label' => 'Client Secret', 'help' => 'Given with the Client ID.', 'secret' => true],
            ['key' => 'username', 'label' => 'API Username', 'help' => 'Your TCS API username.', 'secret' => false],
            ['key' => 'password', 'label' => 'API Password', 'help' => 'Your TCS API password.', 'secret' => true],
            ['key' => 'account_no', 'label' => 'TCS Account No.', 'help' => 'Your TCS customer account number (e.g. 04011K1).', 'secret' => false],
            ['key' => 'environment', 'label' => 'Account', 'help' => 'TCS gives UAT (test) access first, then live access.', 'secret' => false,
                'options' => ['live' => 'Live', 'uat' => 'UAT (test)']],
        ];
    }

    public function credentialHelp(): string
    {
        return 'You need a TCS e-commerce (COD) account with API access: ask your TCS account manager. TCS gives you a Client ID and Secret, an API username and '
            .'password, and your account number. Parcels go out from the pickup addresses (cost centres) on that account; we\'ll ask which one to use.';
    }

    protected function base(CourierConnection $connection): string
    {
        return $connection->credential('environment') === 'uat' ? self::UAT : self::LIVE;
    }

    /** One cache entry per account and server, kept until just before TCS says the token ends. */
    protected function cacheKey(CourierConnection $connection, string $kind): string
    {
        return 'couriers:tcs:'.$kind.':'.sha1($this->base($connection).'|'.$connection->credential('client_id').'|'.$connection->credential('username'));
    }

    protected function bearer(CourierConnection $connection): string
    {
        $key = $this->cacheKey($connection, 'bearer');

        if (is_string($cached = Cache::get($key))) {
            return $cached;
        }

        $json = $this->send(fn () => Http::timeout(25)->acceptJson()->get($this->base($connection).'auth/api/auth', [
            'clientid' => (string) $connection->credential('client_id'),
            'clientsecret' => (string) $connection->credential('client_secret'),
        ]), 'TCS didn\'t accept the Client ID and Secret.');

        $token = (string) ($json['result']['accessToken'] ?? '');

        if ($token === '' || ($json['status'] ?? null) === false) {
            throw new CourierException('TCS didn\'t accept the Client ID and Secret.');
        }

        Cache::put($key, $token, $this->until($json['result']['expiry'] ?? null));

        return $token;
    }

    protected function accessToken(CourierConnection $connection): string
    {
        $key = $this->cacheKey($connection, 'access');

        if (is_string($cached = Cache::get($key))) {
            return $cached;
        }

        $json = $this->send(fn () => $this->authed($connection)->get($this->base($connection).'ecom/api/authentication/token', [
            'username' => (string) $connection->credential('username'),
            'password' => (string) $connection->credential('password'),
        ]), 'TCS didn\'t accept the API username and password.');

        $token = (string) ($json['accesstoken'] ?? $json['accessToken'] ?? '');

        if ($token === '') {
            throw new CourierException('TCS didn\'t accept the API username and password.');
        }

        Cache::put($key, $token, $this->until($json['expiry'] ?? null));

        return $token;
    }

    protected function until(mixed $expiry): DateTimeInterface
    {
        try {
            $at = is_string($expiry) && $expiry !== '' ? Carbon::parse($expiry)->subMinutes(5) : null;
        } catch (Throwable) {
            $at = null;
        }

        return $at !== null && $at->isFuture() ? $at : now()->addMinutes(50);
    }

    protected function authed(CourierConnection $connection): PendingRequest
    {
        return Http::timeout(25)->acceptJson()->withToken($this->bearer($connection));
    }

    /**
     * @param  callable(): Response  $call
     * @return array<string, mixed>
     */
    protected function send(callable $call, string $unauthorized = 'TCS didn\'t accept your API details. Check them with TCS.'): array
    {
        try {
            $response = $call();
        } catch (ConnectionException) {
            throw new CourierException('Couldn\'t reach TCS. Try again in a minute.');
        }

        $json = $response->json();

        if ($response->status() === 401 || $response->status() === 403 || (is_array($json) && in_array((string) ($json['code'] ?? ''), ['401', 'UnAuthorized'], true))) {
            throw new CourierException($unauthorized);
        }

        if (! is_array($json)) {
            throw new CourierException('TCS didn\'t accept the request (HTTP '.$response->status().').');
        }

        if (! $response->successful()) {
            throw new CourierException('TCS said: '.self::errorText($json, 'HTTP '.$response->status()));
        }

        return $json;
    }

    /** @param array<string, mixed> $json */
    protected static function errorText(array $json, string $fallback): string
    {
        $details = collect($json['error'] ?? [])->flatMap(fn ($e) => is_array($e) ? array_values($e) : [$e])->filter()->implode(' ');

        return trim(($json['message'] ?? $json['MESSAGE'] ?? '').($details !== '' ? ' '.$details : '')) ?: $fallback;
    }

    /** Pickup addresses: the account's cost centres, as Settings › Couriers lists them. */
    public function verify(CourierConnection $connection): array
    {
        $json = $this->send(fn () => $this->authed($connection)->get($this->base($connection).'ecom/inquiry/costcenterinquiry', [
            'accesstoken' => $this->accessToken($connection),
            'customerno' => (string) $connection->credential('account_no'),
        ]));

        $addresses = collect($json['detail'] ?? [])
            ->filter(fn ($row) => is_array($row) && filled($row['costcentercode'] ?? null))
            ->map(fn ($row) => [
                'code' => (string) $row['costcentercode'],
                'label' => trim(($row['costcentername'] ?? '').', '.trim((string) ($row['pickupaddress'] ?? ''), ' ,').', '.($row['costcentercity'] ?? ''), ', '),
                'name' => (string) ($row['costcentername'] ?? ''),
                'address' => trim((string) ($row['pickupaddress'] ?? ''), ' ,'),
                'city' => (string) ($row['costcentercity'] ?? ''),
                'phone' => (string) ($row['phoneno'] ?? ''),
            ])
            ->values()
            ->all();

        if ($addresses === []) {
            throw new CourierException('Your TCS account has no pickup address (cost centre) yet. Ask TCS to add one, then connect again.');
        }

        return ['pickup_addresses' => $addresses];
    }

    public function cities(CourierConnection $connection): array
    {
        return Cache::remember('couriers:tcs:cities:'.$this->base($connection), now()->addDay(), function () use ($connection) {
            $json = $this->send(fn () => $this->authed($connection)->get($this->base($connection).'ecom/api/setup/citylistbycountry', ['countrycode' => 'PK']));

            return collect($json['data'] ?? [])
                ->filter(fn ($row) => is_array($row) && filled($row['citycode'] ?? null) && filled($row['cityname'] ?? null))
                ->mapWithKeys(fn ($row) => [(string) $row['citycode'] => ucwords(strtolower((string) $row['cityname']))])
                ->sort()
                ->all();
        });
    }

    /** @return array{code: string, name: string, address: string, city: string, phone: string} */
    protected function pickup(CourierConnection $connection): array
    {
        $code = $connection->setting('pickup_address_code') ?? throw new CourierException('Choose your TCS pickup address in Settings › Integrations › Couriers first.');
        $address = collect($connection->setting('pickup_addresses', []))->firstWhere('code', $code);

        if (! is_array($address)) {
            throw new CourierException('Your TCS pickup address has changed. Press Change in Settings › Integrations › Couriers to reload it.');
        }

        return $address + ['name' => '', 'address' => '', 'city' => '', 'phone' => ''];
    }

    public function book(CourierConnection $connection, BookingRequest $request): BookingResult
    {
        $pickup = $this->pickup($connection);
        $weight = max(0.5, round($request->weightGrams / 1000, 2));
        $cod = (int) round($request->codAmount);
        $address = mb_str_split($request->consigneeAddress, 120);
        $description = mb_substr($request->description !== '' ? $request->description : 'Parcel', 0, 50);
        $remarks = trim($request->instructions);

        $body = [
            'accesstoken' => $this->accessToken($connection),
            'consignmentno' => '',
            'shipperinfo' => [
                'tcsaccount' => (string) $connection->credential('account_no'),
                'shippername' => mb_substr($pickup['name'] ?: 'Shipper', 0, 50),
                'address1' => mb_substr($pickup['address'] ?: $pickup['city'], 0, 120),
                'countrycode' => 'PK',
                'countryname' => 'Pakistan',
                'cityname' => mb_substr($pickup['city'], 0, 50),
                'mobile' => mb_substr((string) preg_replace('/\D+/', '', $pickup['phone']), 0, 11),
            ],
            'consigneeinfo' => [
                'firstname' => mb_substr($request->consigneeName, 0, 50),
                'middlename' => '',
                'lastname' => '',
                'address1' => $address[0] ?? '',
                'address2' => $address[1] ?? '',
                'address3' => $address[2] ?? '',
                'countrycode' => 'PK',
                'countryname' => 'Pakistan',
                'citycode' => $request->city,
                'cityname' => $request->cityName,
                'email' => $request->consigneeEmail ?? '',
                'mobile' => mb_substr($request->consigneePhone, 0, 11),
            ],
            'shipmentinfo' => [
                'costcentercode' => $pickup['code'],
                'referenceno' => mb_substr($request->reference, 0, 50),
                'contentdesc' => $description,
                'servicecode' => self::SERVICE_CODE,
                'currency' => 'PKR',
                'codamount' => $cod,
                'weightinkg' => $weight,
                'pieces' => max(1, $request->pieces),
                'fragile' => false,
                'remarks' => mb_strlen($remarks) >= 3 ? mb_substr($remarks, 0, 500) : '',
                'skus' => [[
                    'description' => $description,
                    'quantity' => max(1, $request->pieces),
                    'weight' => $weight,
                    'uom' => 'KG',
                    'unitprice' => max(1, (int) ceil($cod / max(1, $request->pieces))),
                ]],
            ],
        ];

        $json = $this->send(fn () => $this->authed($connection)->post($this->base($connection).'ecom/api/booking/create', $body));
        $tracking = trim((string) ($json['consignmentNo'] ?? $json['consignmentno'] ?? ''));

        if ($tracking === '' || ($json['status'] ?? true) === false) {
            throw new CourierException($tracking === '' && ($json['status'] ?? true) !== false
                ? 'TCS accepted the booking but sent back no consignment number. Check your TCS portal before booking again.'
                : 'TCS said: '.self::errorText($json, 'the booking was refused.'));
        }

        return new BookingResult($tracking, null, $json);
    }

    public function track(CourierConnection $connection, Shipment $shipment): TrackingResult
    {
        $json = $this->send(fn () => $this->authed($connection)->get($this->base($connection).'tracking/api/Tracking/GetDynamicTrackDetail', [
            'consignee' => $shipment->tracking_number,
        ]));

        if (! is_array($json['checkpoints'] ?? null) && ! is_array($json['deliveryinfo'] ?? null)) {
            throw new CourierException('TCS has no tracking for '.$shipment->tracking_number.' yet.');
        }

        // The guide lists checkpoints newest first; ours are oldest first.
        $events = collect($json['checkpoints'] ?? [])
            ->filter(fn ($row) => is_array($row))
            ->map(fn ($row) => ['at' => $row['datetime'] ?? null, 'status' => (string) ($row['status'] ?? ''), 'note' => ($row['recievedby'] ?? null) ?: null])
            ->reverse()
            ->values()
            ->all();

        $latest = collect($json['deliveryinfo'] ?? [])->first(fn ($row) => is_array($row));
        $courierStatus = (string) ($latest['status'] ?? (end($events)['status'] ?? 'Booked'));

        return new TrackingResult(self::mapStatus($courierStatus, (string) ($latest['code'] ?? '')), $courierStatus, $events, $json);
    }

    /** TCS's wording (and its delivery codes: OK delivered, RO / RT returned) onto ours. Returns are checked before deliveries. */
    public static function mapStatus(string $status, string $code = ''): ShipmentStatus
    {
        $s = strtolower($status);
        $code = strtoupper($code);

        return match (true) {
            str_contains($s, 'cancel') => ShipmentStatus::Cancelled,
            in_array($code, ['RO', 'RT'], true) && (str_contains($s, 'deliver') || str_contains($s, 'received')) => ShipmentStatus::Returned,
            str_contains($s, 'returned to shipper'), str_contains($s, 'return delivered') => ShipmentStatus::Returned,
            in_array($code, ['RO', 'RT'], true), str_contains($s, 'return') => ShipmentStatus::Returning,
            $code === 'OK', str_contains($s, 'delivered') && ! str_contains($s, 'undelivered') && ! str_contains($s, 'not delivered') => ShipmentStatus::Delivered,
            str_contains($s, 'out for delivery') => ShipmentStatus::OutForDelivery,
            str_contains($s, 'booked'), $s === 'pending', $s === '' => ShipmentStatus::Booked,
            default => ShipmentStatus::InTransit,
        };
    }

    /** The CN print is a PDF behind the bearer token, so we fetch it and serve it (or follow the link TCS gives). */
    public function label(CourierConnection $connection, Shipment $shipment): LabelResult
    {
        try {
            $response = Http::timeout(25)->withToken($this->bearer($connection))->accept('application/pdf, application/json')
                ->get($this->base($connection).'ecom/api/print/label', [
                    'consignmentno' => $shipment->tracking_number,
                    'shipperdetail' => 'true',
                    'accesstoken' => $this->accessToken($connection),
                ]);
        } catch (ConnectionException) {
            throw new CourierException('Couldn\'t reach TCS. Try again in a minute.');
        }

        if ($response->successful() && str_starts_with($response->body(), '%PDF')) {
            return new LabelResult(pdf: $response->body());
        }

        $url = $response->json('url');

        if ($response->successful() && is_string($url) && str_starts_with($url, 'https://')) {
            return new LabelResult(url: $url);
        }

        throw new CourierException('TCS didn\'t send the label'.(is_string($response->json('message')) ? ' ('.$response->json('message').')' : '').'. Print it from your TCS portal.');
    }

    public function cancel(CourierConnection $connection, Shipment $shipment): void
    {
        $json = $this->send(fn () => $this->authed($connection)->post($this->base($connection).'ecom/api/booking/cancel', [
            'consignmentNumber' => $shipment->tracking_number,
            'accesstoken' => $this->accessToken($connection),
        ]));

        if (! str_starts_with(strtoupper((string) ($json['message'] ?? '')), 'SUCCESS')) {
            throw new CourierException('TCS said: '.self::errorText($json, 'the cancel was refused.'));
        }
    }
}
