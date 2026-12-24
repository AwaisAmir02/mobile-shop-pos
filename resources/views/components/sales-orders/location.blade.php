{{-- Asks the phone where the booker is, once, and keeps it on the component's $location (CapturesBookingLocation).
     Refused, unsupported or not over HTTPS: nothing happens and the order books without it. --}}
<div
    {{ $attributes }}
    x-data
    x-init="navigator.geolocation && navigator.geolocation.getCurrentPosition(
        (p) => $wire.set('location', { lat: p.coords.latitude, lng: p.coords.longitude, accuracy: Math.round(p.coords.accuracy) }, false),
        () => {},
        { enableHighAccuracy: true, timeout: 15000, maximumAge: 60000 },
    )"
    hidden
    data-booking-location
></div>
