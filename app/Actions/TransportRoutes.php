<?php

namespace App\Actions;

use App\Enums\FeeFrequency;
use App\Models\FeeHead;
use App\Models\Student;
use App\Models\TransportRoute;
use App\Support\PhoneNumber;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * Transport routes (Education group P2). Each route has its own monthly fee;
 * a student put on a route is billed that fee every month under the
 * school's one Transport fee head (FeeVouchers::compose), so it is an
 * ordinary fee line on the family's voucher: no new kind of charge. A
 * student's own amount for the Transport head still wins (a sibling rate, a
 * staff child), and off a route nobody is billed transport.
 *
 * The child's home address is on the student (encrypted), for the pickup:
 * the route keeps only its stops, vehicle and driver.
 */
class TransportRoutes
{
    /** @param  array<string, mixed>  $fields */
    public static function save(int $shopId, array $fields, ?TransportRoute $route = null): TransportRoute
    {
        $data = validator($fields, [
            'name' => ['required', 'string', 'max:80', Rule::unique('transport_routes', 'name')->where('shop_id', $shopId)->ignore($route?->id)],
            'monthly_fee' => ['required', 'numeric', 'min:0'],
            'vehicle' => ['nullable', 'string', 'max:60'],
            'driver_name' => ['nullable', 'string', 'max:80'],
            'driver_phone' => ['nullable', 'string', 'max:30'],
            'stops' => ['nullable', 'string', 'max:2000'],
            'is_active' => ['boolean'],
        ], ['name.unique' => 'There is already a route with that name.'], ['monthly_fee' => 'monthly fee'])->validate();

        if (filled($data['driver_phone'] ?? null) && PhoneNumber::normalize($data['driver_phone']) === null) {
            throw ValidationException::withMessages(['driver_phone' => 'Enter the driver\'s mobile number, or leave it blank.']);
        }

        return DB::transaction(function () use ($shopId, $data, $route) {
            self::head($shopId);
            $route ??= new TransportRoute;
            $route->shop_id = $shopId;
            $route->fill([
                'name' => trim($data['name']),
                'monthly_fee' => round((float) $data['monthly_fee'], 2),
                'vehicle' => filled($data['vehicle'] ?? null) ? trim($data['vehicle']) : null,
                'driver_name' => filled($data['driver_name'] ?? null) ? trim($data['driver_name']) : null,
                'driver_phone' => filled($data['driver_phone'] ?? null) ? trim($data['driver_phone']) : null,
                'stops' => filled($data['stops'] ?? null) ? trim($data['stops']) : null,
                'is_active' => (bool) ($data['is_active'] ?? true),
            ])->save();

            return $route;
        });
    }

    /** A route with riders can't be removed (switch it off instead); its history stays on the vouchers. */
    public static function remove(TransportRoute $route): void
    {
        if (Student::withoutGlobalScopes()->where('transport_route_id', $route->id)->exists()) {
            throw ValidationException::withMessages(['route' => 'Take everyone off '.$route->name.' first, or switch it off.']);
        }

        $route->delete();
    }

    /**
     * Puts a student on a route (or takes them off with null). Billing
     * follows from the next voucher; one already issued keeps its amount.
     */
    public static function assign(Student $student, ?int $routeId, ?string $stop): void
    {
        if ($routeId !== null && ! TransportRoute::withoutGlobalScopes()->where('shop_id', $student->shop_id)->whereKey($routeId)->exists()) {
            throw ValidationException::withMessages(['transportRouteId' => 'Choose one of your routes.']);
        }

        $student->forceFill([
            'transport_route_id' => $routeId,
            'transport_stop' => $routeId !== null && filled($stop) ? mb_substr(trim((string) $stop), 0, 80) : null,
        ])->save();
    }

    /**
     * The school's Transport fee head: the one marked for transport, else an
     * existing head named Transport (adopted), else a new monthly one.
     */
    public static function head(int $shopId): FeeHead
    {
        $head = FeeHead::withoutGlobalScopes()->where('shop_id', $shopId)->where('for_transport', true)->orderBy('id')->first();

        if ($head !== null) {
            return $head;
        }

        $head = FeeHead::withoutGlobalScopes()->where('shop_id', $shopId)->where('name', 'Transport')->first()
            ?? FeeHeads::save($shopId, ['name' => 'Transport', 'frequency' => FeeFrequency::Monthly->value]);
        $head->forceFill(['for_transport' => true])->save();

        return $head;
    }
}
