@props(['shop'])

{{-- The shop's own logo on a public page (ledger link, payment link, order pages). Shown only while the shop has Branding on and a logo saved, like the PDFs. --}}
@if ($shop->branding_enabled && $shop->logoUrl())
    <img src="{{ $shop->logoUrl() }}" alt="{{ $shop->invoiceDisplayName() }}" {{ $attributes->class(['mb-3 h-12 w-auto max-w-[10rem] object-contain']) }} data-shop-logo>
@endif
