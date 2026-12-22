@props(['customer'])

@use('App\Actions\LoyaltyPoints')
@use('App\Enums\LoyaltyEntryType')
@use('App\Models\LoyaltyEntry')
@use('App\Models\Scopes\ExcludesCancelledScope')

{{-- A customer's loyalty points (App\Actions\LoyaltyPoints): what they hold and the latest movements. Only once they have any. --}}
@php
    $entries = LoyaltyEntry::query()->withoutGlobalScope(ExcludesCancelledScope::class)
        ->where('customer_id', $customer->id)->latest('entry_date')->latest('id')->limit(30)->get();
@endphp

@if ($entries->isNotEmpty())
    @php
        $balance = LoyaltyPoints::balance($customer->id);
        $spendable = LoyaltyPoints::spendable($customer->id);
        $shop = auth()->user()->shop;
    @endphp
    <x-ui.card title="Loyalty Points" description="Earned on what they buy, used on a later bill." class="mb-6" data-loyalty-card>
        <div class="flex flex-wrap items-baseline gap-x-6 gap-y-1">
            <p class="text-2xl font-extrabold tabular-nums text-ink" data-loyalty-balance>{{ number_format($balance) }} points</p>
            @if ((float) $shop?->loyalty_point_value > 0)
                <p class="text-sm text-ink-faint">Worth Rs {{ number_format(LoyaltyPoints::valueOf($shop, $spendable), 2) }} on their next bill</p>
            @endif
            @if ($spendable < $balance)
                <p class="text-sm text-ink-faint">{{ number_format($balance - $spendable) }} are past their expiry date and will be written off.</p>
            @endif
        </div>
        <ul class="mt-4 divide-y divide-line text-sm">
            @foreach ($entries as $entry)
                <li wire:key="loyalty-{{ $entry->id }}" @class(['flex items-center justify-between gap-3 py-2', 'opacity-60' => $entry->isCancelled()])>
                    <span class="min-w-0">
                        <span class="font-medium text-ink">{{ $entry->describe() }}</span>
                        <span class="block text-xs text-ink-faint">
                            {{ $entry->entry_date->format('d M Y') }}
                            @if ($entry->type === LoyaltyEntryType::Earn && $entry->expires_on)
                                · expires {{ $entry->expires_on->format('d M Y') }}
                            @endif
                            @if ($entry->note)
                                · {{ $entry->note }}
                            @endif
                            @if ($entry->isCancelled())
                                · cancelled
                            @endif
                        </span>
                    </span>
                    <span @class(['whitespace-nowrap font-semibold tabular-nums', 'text-success' => $entry->points > 0, 'text-ink' => $entry->points <= 0])>
                        {{ $entry->points > 0 ? '+' : '−' }} {{ number_format(abs($entry->points)) }}
                    </span>
                </li>
            @endforeach
        </ul>
    </x-ui.card>
@endif
