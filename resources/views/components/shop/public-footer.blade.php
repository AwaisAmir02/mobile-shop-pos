@props(['shop'])

{{-- The closing line of every public page a shop's customer opens: who to contact, then the platform line, worded as on every PDF. --}}
<p class="mt-8 text-center text-xs text-ink-faint">Something wrong? Contact {{ $shop->invoiceDisplayName() }}{{ $shop->phone ? ' on '.$shop->phone : '' }}. · {{ config('branding.powered_by') }}</p>
