<?php

namespace App\Http\Controllers;

use App\Actions\OnlineBookings;
use App\Actions\Waitlist;
use App\Models\Appointment;
use App\Models\Employee;
use App\Models\ServiceItem;
use App\Models\Shop;
use App\Models\WaitlistEntry;
use App\Support\ApiShopContext;
use App\Support\BookingSettings;
use App\Support\BookingSlots;
use App\Support\PublicFormGuard;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\ValidationException;

/**
 * The salon / gym booking page (/b/{token}): no login, linkable and fit to sit
 * in the shop's own website's frame. A customer picks a service, a day and an
 * open time and books it (OnlineBookings), or joins the waitlist for a full one
 * (Waitlist). Their booking and their waitlist place each get a private link
 * to see or cancel it.
 *
 * Stateless (no session, no CSRF cookie), as the hosted order page: spam is
 * kept out by rate limits (throttle:booking) and PublicFormGuard.
 */
class BookingPageController extends Controller
{
    public const MAX_SECONDS = 14400;

    public function show(string $token): Response
    {
        $shop = $this->shop($token);
        $issued = now()->timestamp;
        $settings = BookingSettings::for($shop);
        $today = CarbonImmutable::now(BookingSettings::TIMEZONE)->startOfDay();

        return $this->page('booking.show', $shop, [
            'token' => $token,
            'services' => $this->services($shop),
            'staff' => Employee::withoutGlobalScopes()->where('shop_id', $shop->id)->where('is_active', true)->where('takes_appointments', true)
                ->orderBy('name')->get(['id', 'name'])->map(fn ($e) => ['id' => $e->id, 'name' => $e->name])->all(),
            'days' => collect(range(0, $settings->daysAhead - 1))->map(fn ($i) => $today->addDays($i))->map(fn (CarbonImmutable $day) => [
                'date' => $day->toDateString(), 'label' => $day->format('D j M'), 'closed' => $settings->hoursOn($day) === null,
            ])->all(),
            'issued' => $issued,
            'signature' => self::sign($token, $issued),
        ]);
    }

    public function slots(Request $request, string $token): JsonResponse
    {
        $shop = $this->shop($token);

        return $this->attempt($shop, function () use ($request, $shop) {
            $service = OnlineBookings::service($shop, (int) $request->query('service'));
            $slots = BookingSlots::forDay($shop, $service, OnlineBookings::day((string) $request->query('date')), $request->integer('staff') ?: null);

            return ['ok' => true, 'class' => $service->isClass(), 'slots' => array_map(fn ($slot) => ['time' => $slot['time'],
                'label' => CarbonImmutable::createFromFormat('H:i', $slot['time'])->format('g:i A'), 'open' => $slot['open'], 'places' => $slot['places']], $slots)];
        });
    }

    public function book(Request $request, string $token): JsonResponse
    {
        $shop = $this->shop($token);

        if (! $this->human($request, $token)) {
            return response()->json(['ok' => false, 'message' => 'Please refresh the page and try again.'], 422);
        }

        return $this->attempt($shop, function () use ($request, $shop) {
            $appointment = OnlineBookings::book($shop, $request->integer('service'), (string) $request->input('date'), (string) $request->input('time'),
                $request->integer('staff') ?: null, $request->input('name'), $request->input('phone'));

            return ['ok' => true, 'message' => 'Booked for '.$this->when($appointment).'. See you then!', 'link' => OnlineBookings::manageUrl($shop, $appointment)];
        });
    }

    public function joinWaitlist(Request $request, string $token): JsonResponse
    {
        $shop = $this->shop($token);

        if (! $this->human($request, $token)) {
            return response()->json(['ok' => false, 'message' => 'Please refresh the page and try again.'], 422);
        }

        return $this->attempt($shop, function () use ($request, $shop) {
            $entry = Waitlist::join($shop, $request->integer('service'), (string) $request->input('date'), (string) $request->input('time'),
                $request->integer('staff') ?: null, $request->input('name'), $request->input('phone'));

            return ['ok' => true, 'message' => 'You\'re on the waitlist. If a place opens we\'ll message you on WhatsApp, and hold it for you for a while.',
                'link' => Waitlist::link($entry)];
        });
    }

    public function appointment(string $token, string $appointment): Response
    {
        $shop = $this->shop($token);
        $booking = $this->booking($shop, $appointment);

        return $this->page('booking.appointment', $shop, ['token' => $token, 'booking' => $booking, 'when' => $this->when($booking)]);
    }

    public function cancel(string $token, string $appointment): JsonResponse
    {
        $shop = $this->shop($token);
        $booking = $this->booking($shop, $appointment);

        return $this->attempt($shop, fn () => OnlineBookings::cancelByCustomer($booking) ? ['ok' => true, 'message' => 'Your booking is cancelled.'] : []);
    }

    public function waitlist(string $token, string $entry): Response
    {
        $shop = $this->shop($token);
        $place = $this->entry($shop, $entry);

        return $this->page('booking.waitlist', $shop, ['token' => $token, 'entry' => $place, 'when' => Waitlist::when($place),
            'manage' => $place->appointment?->public_token ? OnlineBookings::manageUrl($shop, $place->appointment) : null]);
    }

    public function takeOffer(Request $request, string $token, string $entry): JsonResponse
    {
        $shop = $this->shop($token);
        $place = $this->entry($shop, $entry);

        return $this->attempt($shop, function () use ($shop, $place) {
            $at = $place->starts_at->copy()->timezone(BookingSettings::TIMEZONE);
            $appointment = OnlineBookings::book($shop, $place->service_item_id, $at->toDateString(), $at->format('H:i'),
                $place->employee_id, $place->name, $place->phone, $place);

            return ['ok' => true, 'message' => 'Booked for '.$this->when($appointment).'. See you then!', 'link' => OnlineBookings::manageUrl($shop, $appointment)];
        });
    }

    public function leave(string $token, string $entry): JsonResponse
    {
        $shop = $this->shop($token);
        $place = $this->entry($shop, $entry);

        return $this->attempt($shop, function () use ($place) {
            Waitlist::remove($place);

            return ['ok' => true, 'message' => 'You\'re off the waitlist.'];
        });
    }

    public static function sign(string $token, int $issued): string
    {
        return PublicFormGuard::sign('booking', $token, $issued);
    }

    /** Unknown, switched off, closed, or a trade without the booking page: not found. */
    protected function shop(string $token): Shop
    {
        $shop = Shop::where('booking_token', $token)->first();

        abort_unless(OnlineBookings::isOpen($shop), 404);

        return $shop;
    }

    protected function booking(Shop $shop, string $publicToken): Appointment
    {
        return Appointment::withoutGlobalScopes()->with('services')->where('shop_id', $shop->id)->where('public_token', $publicToken)->firstOrFail();
    }

    protected function entry(Shop $shop, string $entryToken): WaitlistEntry
    {
        return WaitlistEntry::withoutGlobalScopes()->with(['serviceItem', 'appointment'])->where('shop_id', $shop->id)->where('token', $entryToken)->firstOrFail();
    }

    /** @return list<array{id: int, name: string, price: float, minutes: int, class: bool, places: int, category: string}> */
    protected function services(Shop $shop): array
    {
        return ServiceItem::withoutGlobalScopes()->with(['serviceCategory' => fn ($q) => $q->withoutGlobalScopes()])
            ->where('shop_id', $shop->id)->where('is_active', true)->where('bookable_online', true)->orderBy('name')->get()
            ->map(fn (ServiceItem $s) => ['id' => $s->id, 'name' => $s->name, 'price' => (float) $s->price, 'minutes' => (int) $s->duration_minutes,
                'class' => $s->isClass(), 'places' => (int) $s->capacity, 'category' => $s->serviceCategory?->name ?? 'Services'])
            ->values()->all();
    }

    protected function human(Request $request, string $token): bool
    {
        return PublicFormGuard::passes($request, 'booking', $token, self::MAX_SECONDS);
    }

    /** Runs inside the shop's context; a refusal comes back as its first message. */
    protected function attempt(Shop $shop, callable $run): JsonResponse
    {
        try {
            return response()->json(ApiShopContext::current()->run($shop->id, $run));
        } catch (ValidationException $e) {
            return response()->json(['ok' => false, 'message' => collect($e->errors())->flatten()->first(), 'field' => array_key_first($e->errors())], 422);
        }
    }

    protected function when(Appointment $appointment): string
    {
        $appointment->loadMissing('services');

        return $appointment->servicesLabel().' on '.$appointment->starts_at->copy()->timezone(BookingSettings::TIMEZONE)->format('D j M \a\t g:i A');
    }

    /** @param array<string, mixed> $data */
    protected function page(string $view, Shop $shop, array $data): Response
    {
        return response()->view($view, ['shop' => $shop] + $data)->withHeaders([
            // Any website may show the booking page in a frame.
            'Content-Security-Policy' => 'frame-ancestors *',
            'Cache-Control' => 'no-store',
        ]);
    }
}
