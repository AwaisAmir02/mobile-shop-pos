@props(['sale'])

@use('App\Enums\LoyaltyEntryType')
@use('App\Enums\RecordStatus')
@use('App\Models\LoyaltyEntry')

{{-- What a sale has given its customer in loyalty points, net of anything taken back (App\Actions\LoyaltyPoints). --}}
@php
    $given = LoyaltyEntry::withoutGlobalScopes()
        ->where('sale_id', $sale->id)
        ->where('status', RecordStatus::Active->value)
        ->whereIn('type', [LoyaltyEntryType::Earn->value, LoyaltyEntryType::TakeBack->value])
        ->get();
@endphp

@if ($given->isNotEmpty())
    <p {{ $attributes->class('mt-3 text-sm text-ink-muted') }} data-sale-loyalty>
        Loyalty points from this sale: <span class="font-semibold text-ink">{{ number_format($given->sum('points')) }}</span>
        @if ($given->contains('type', LoyaltyEntryType::TakeBack))
            <span class="text-ink-faint">(after returns and changes)</span>
        @endif
    </p>
@endif
