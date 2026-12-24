{{-- The plans, each with its last bills (meal-plans.index). --}}
@if ($plans->isEmpty())
    <x-ui.empty-state title="No plans yet" description="Add a customer's plan: the days it delivers, what it delivers, and how it is billed." />
@else
    <div class="space-y-4" data-meal-plans>
        @foreach ($plans as $plan)
            <x-ui.card wire:key="meal-plan-{{ $plan->id }}" data-meal-plan="{{ $plan->id }}">
                <div class="flex flex-wrap items-start justify-between gap-3">
                    <div class="min-w-0">
                        <h2 class="text-base font-bold text-ink">
                            {{ $plan->name }}
                            <x-ui.badge :variant="$plan->isActive() ? 'success' : 'neutral'" class="ml-1 align-middle">{{ $plan->status->label() }}</x-ui.badge>
                        </h2>
                        <p class="text-sm text-ink-muted">
                            {{ $plan->customer?->business_name ?: $plan->customer?->name }} · {{ $plan->weekdaysLabel() }}
                            · billed {{ mb_strtolower($plan->cycle->label()) }},
                            {{ $plan->pricing === \App\Enums\MealPlanPricing::Fixed ? 'Rs '.number_format((float) $plan->cycle_price, 2).' each' : 'for what is delivered' }}
                        </p>
                        <p class="text-xs text-ink-faint">
                            From {{ $plan->starts_on->format('d M Y') }}{{ $plan->ends_on ? ' to '.$plan->ends_on->format('d M Y') : '' }}
                            @if ($plan->delivery_time) · {{ $plan->delivery_time }} @endif
                            @if ($plan->delivery_address) · {{ $plan->delivery_address }} @endif
                        </p>
                    </div>
                    <div class="flex flex-wrap gap-2">
                        @if ($plan->isActive())
                            <x-ui.button size="sm" variant="ghost" wire:click="openForm({{ $plan->id }})">Edit</x-ui.button>
                        @endif
                        <x-ui.button size="sm" variant="secondary" wire:click="billNow({{ $plan->id }})" data-bill-now="{{ $plan->id }}">Bill now</x-ui.button>
                        @if ($plan->isActive())
                            <x-ui.button size="sm" variant="ghost" wire:click="end({{ $plan->id }})" confirm="End {{ $plan->name }}? It stops delivering and billing after today.">End</x-ui.button>
                        @endif
                    </div>
                </div>
                @if ($plan->bill_error)
                    <x-ui.alert variant="warning" class="mt-3" data-bill-error>Couldn't bill it: {{ $plan->bill_error }}</x-ui.alert>
                @endif
                <ul class="mt-3 space-y-0.5 text-sm text-ink">
                    @foreach ($plan->items as $item)
                        <li wire:key="mpi-{{ $item->id }}">
                            {{ $item->quantityLabel() }} × {{ $item->name }}
                            <span class="text-ink-faint">
                                {{ $item->weekday ? 'on '.\App\Models\MealPlan::dayName($item->weekday) : '' }}
                                @if ($plan->pricing === \App\Enums\MealPlanPricing::PerDelivery) · Rs {{ number_format((float) $item->unit_price, 2) }} each @endif
                            </span>
                        </li>
                    @endforeach
                </ul>
                @if ($plan->bills->isNotEmpty())
                    <ul class="mt-3 divide-y divide-line text-sm" data-meal-plan-bills>
                        @foreach ($plan->bills->take(6) as $bill)
                            <li class="flex flex-wrap items-center justify-between gap-2 py-1.5" wire:key="mpb-{{ $bill->id }}">
                                <span class="text-ink-muted">
                                    {{ $plan->cycle->periodLabel(\Carbon\CarbonImmutable::parse($bill->period_start)) }}
                                    <span class="text-ink-faint">· {{ $bill->deliveries }} delivered{{ $bill->skipped ? ', '.$bill->skipped.' skipped' : '' }}</span>
                                </span>
                                @if ($bill->sale_id === null)
                                    <span class="text-ink-faint">No bill</span>
                                @elseif ($bill->sale && ! $bill->sale->isCancelled())
                                    <a href="{{ route('sales.show', $bill->sale) }}" class="font-semibold text-link">{{ $bill->sale->invoiceNumber() }}
                                        <span class="ml-2 font-normal text-ink-faint">{{ $bill->sale->amountDue() > 0 ? 'Rs '.number_format($bill->sale->amountDue(), 2).' due' : 'Paid' }}</span></a>
                                @else
                                    <span class="text-ink-faint">Bill cancelled
                                        <x-ui.button size="sm" variant="ghost" wire:click="billAgain({{ $bill->id }})" data-bill-again="{{ $bill->id }}">Bill again</x-ui.button></span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>
        @endforeach
    </div>
@endif
