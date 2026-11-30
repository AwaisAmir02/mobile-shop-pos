<?php

use App\Enums\FoodOrderType;
use App\ReportQueries\FoodReport;
use App\Support\BatchExpiry;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Food Reports (Food group P1): item-wise sales with recipe cost, bills by
 * order type, the service charge, sales tax and tips on them, food cost
 * against menu sales, ingredients used and short, and kitchen voids. The
 * figures come from App\ReportQueries\FoodReport.
 */
new #[Layout('layouts.app')] #[Title('Food Reports')] class extends Component
{
    #[Url(except: '')]
    public string $from = '';

    #[Url(except: '')]
    public string $to = '';

    public function mount(): void
    {
        $this->from = $this->from ?: now(\App\Services\Billing\Entitlements::TIMEZONE)->startOfMonth()->toDateString();
        $this->to = $this->to ?: BatchExpiry::today();
    }

    public function with(): array
    {
        $report = new FoodReport(Auth::user()->shop_id, $this->from, $this->to);

        return [
            'totals' => $report->totals(),
            'items' => $report->items(),
            'byType' => $report->byOrderType(),
            'tax' => $report->taxByRate(),
            'tips' => $report->tips(),
            'foodCost' => $report->foodCost(),
            'ingredients' => $report->ingredients(),
            'voids' => $report->voids(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="What sold, what it cost, tax and tips on the bills, and the kitchen's voids">Food Reports</x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap items-end gap-3" data-page-actions>
        <x-ui.field label="From" name="from" for="foodFrom"><x-ui.input wire:model.live="from" id="foodFrom" type="date" /></x-ui.field>
        <x-ui.field label="To" name="to" for="foodTo"><x-ui.input wire:model.live="to" id="foodTo" type="date" /></x-ui.field>
    </div>

    <div class="mb-4 grid grid-cols-2 gap-3 lg:grid-cols-5" data-food-totals>
        <x-ui.stat label="Bills" :value="number_format($totals['bills'])" />
        <x-ui.stat label="Items sold" :value="'Rs '.number_format($totals['items'], 0)" />
        <x-ui.stat label="Service charge" :value="'Rs '.number_format($totals['service_charge'], 0)" />
        <x-ui.stat label="Sales tax on bills" :value="'Rs '.number_format($totals['tax'], 0)" sub="At your own rates" />
        <x-ui.stat label="Tips (staff's)" :value="'Rs '.number_format($totals['tips'], 0)" />
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <x-ui.card data-food-cost>
            <h2 class="text-base font-bold text-ink">Food cost</h2>
            <p class="mt-1 text-sm text-ink-muted">Menu items' recipe cost against what they sold for.</p>
            <dl class="mt-3 space-y-1 text-sm">
                <div class="flex justify-between"><dt class="text-ink-muted">Menu sales</dt><dd class="text-ink">Rs {{ number_format($foodCost['sales'], 2) }}</dd></div>
                <div class="flex justify-between"><dt class="text-ink-muted">Ingredients taken from stock</dt><dd class="text-ink">Rs {{ number_format($foodCost['cost'], 2) }}</dd></div>
                <div class="flex justify-between"><dt class="text-ink-muted">Wanted but not in stock (at last cost)</dt><dd class="text-ink">Rs {{ number_format($foodCost['shortfall'], 2) }}</dd></div>
                <div class="flex justify-between border-t border-line pt-1 font-bold"><dt class="text-ink">Food cost %</dt><dd class="text-ink">{{ $foodCost['percent'] !== null ? $foodCost['percent'].'%' : '—' }}</dd></div>
            </dl>
            @if ($foodCost['shortfall'] > 0)
                <p class="mt-2 text-xs text-ink-faint">A shortfall means recipes used more than your stock records held: a Stock In not entered yet, or a recipe that needs checking. Bills are never stopped for it.</p>
            @endif
        </x-ui.card>

        <x-ui.card data-tax-summary>
            <h2 class="text-base font-bold text-ink">Sales tax on bills</h2>
            <p class="mt-1 text-xs text-ink-faint">Worked out at the rates you set on Food Setup, as a total to check your own return against. Not filed anywhere.</p>
            @if ($tax->isEmpty())
                <p class="mt-3 text-sm text-ink-muted">No tax on bills in this period.</p>
            @else
                <ul class="mt-3 divide-y divide-line text-sm">
                    @foreach ($tax as $row)
                        <li class="flex justify-between py-1.5"><span class="text-ink-muted">{{ rtrim(rtrim(number_format($row->rate, 2), '0'), '.') }}%{{ $row->inclusive ? ' (in prices)' : '' }} · {{ $row->bills }} {{ str('bill')->plural($row->bills) }}</span><span class="text-ink">Rs {{ number_format($row->tax, 2) }}</span></li>
                    @endforeach
                </ul>
            @endif
            <h3 class="mt-4 text-sm font-semibold text-ink">By order type</h3>
            <ul class="mt-1 divide-y divide-line text-sm">
                @foreach ($byType as $row)
                    <li class="flex justify-between py-1.5"><span class="text-ink-muted">{{ \App\Enums\FoodOrderType::tryFrom((string) $row->type)?->label() ?? 'Catering & cake orders' }} · {{ $row->bills }}</span><span class="text-ink">Rs {{ number_format($row->total, 2) }}</span></li>
                @endforeach
            </ul>
        </x-ui.card>

        <div class="lg:col-span-2">
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">Item by item</h2>
            @if ($items->isEmpty())
                <x-ui.empty-state title="Nothing billed in this period" />
            @else
                <x-ui.table :headers="['Item', 'Sold', 'Sales', 'Recipe cost', 'Margin']" data-food-items>
                    @foreach ($items as $row)
                        <tr wire:key="fi-{{ md5($row->name) }}">
                            <td class="px-4 py-2 text-sm text-ink">{{ $row->name }}</td>
                            <td class="px-4 py-2 text-sm text-ink-muted">{{ \App\Support\Quantity::plain($row->quantity) }}</td>
                            <td class="px-4 py-2 text-sm text-ink">Rs {{ number_format($row->sales, 2) }}</td>
                            <td class="px-4 py-2 text-sm text-ink-muted">Rs {{ number_format($row->cost, 2) }}</td>
                            <td class="px-4 py-2 text-sm text-ink">{{ $row->sales > 0 ? round(($row->sales - $row->cost) / $row->sales * 100, 1).'%' : '—' }}</td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>

        <div>
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">Ingredients</h2>
            @if ($ingredients->isEmpty())
                <x-ui.empty-state title="No recipe stock used" />
            @else
                <x-ui.table :headers="['Ingredient', 'Used', 'Value', 'Short']" data-ingredients>
                    @foreach ($ingredients as $row)
                        <tr wire:key="ing-{{ md5($row->name) }}">
                            <td class="px-4 py-2 text-sm text-ink">{{ $row->name }}{{ $row->expired_used > 0 ? ' · '.\App\Support\Quantity::plain($row->expired_used).' '.$row->unit.' past expiry' : '' }}</td>
                            <td class="px-4 py-2 text-sm text-ink-muted">{{ \App\Support\Quantity::plain($row->used) }} {{ $row->unit }}</td>
                            <td class="px-4 py-2 text-sm text-ink">Rs {{ number_format($row->used_value, 2) }}</td>
                            <td class="px-4 py-2 text-sm {{ $row->short > 0 ? 'text-warning' : 'text-ink-faint' }}">{{ $row->short > 0 ? \App\Support\Quantity::plain($row->short).' '.$row->unit.' · Rs '.number_format($row->short_value, 2) : '—' }}</td>
                        </tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>

        <div>
            <h2 class="mb-2 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">Tips by staff</h2>
            @if ($tips->isEmpty())
                <x-ui.empty-state title="No tips in this period" />
            @else
                <x-ui.table :headers="['Staff', 'Bills', 'Tips']" data-tips>
                    @foreach ($tips as $row)
                        <tr><td class="px-4 py-2 text-sm text-ink">{{ $row->name }}</td><td class="px-4 py-2 text-sm text-ink-muted">{{ $row->count }}</td><td class="px-4 py-2 text-sm text-ink">Rs {{ number_format($row->amount, 2) }}</td></tr>
                    @endforeach
                </x-ui.table>
            @endif
            <h2 class="mb-2 mt-4 text-sm font-semibold uppercase tracking-[0.06em] text-ink-faint">Kitchen voids</h2>
            @if ($voids->isEmpty())
                <x-ui.empty-state title="No voids" />
            @else
                <x-ui.table :headers="['When', 'Item', 'Why']" data-voids>
                    @foreach ($voids as $line)
                        <tr wire:key="void-{{ $line->id }}"><td class="px-4 py-2 text-sm text-ink-muted">{{ $line->voided_at?->timezone(\App\Services\Billing\Entitlements::TIMEZONE)->format('d M g:i a') }}</td><td class="px-4 py-2 text-sm text-ink">{{ \App\Support\Quantity::plain($line->quantity) }} × {{ $line->name }}</td><td class="px-4 py-2 text-sm text-ink-muted">{{ $line->void_reason }}</td></tr>
                    @endforeach
                </x-ui.table>
            @endif
        </div>
    </div>
</div>
