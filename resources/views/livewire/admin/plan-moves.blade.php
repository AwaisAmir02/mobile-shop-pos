<?php

use App\Models\PlanMove;
use App\Models\Shop;
use App\Services\Billing\PlanMoveService;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;

/**
 * Shops worth moving to a business-type plan (pricing redesign S5): on a
 * universal plan while their kind of business has plans on sale, or on
 * another kind of business's plan (D7). Read only; each shop is moved from
 * its own page, one at a time, after looking at the comparison there.
 */
new #[Layout('layouts.app')] #[Title('Plan Moves')] class extends Component
{
    public function mount(): void
    {
        abort_unless(Auth::user()?->is_super_admin, 403);
    }

    public function with(PlanMoveService $moves): array
    {
        $shops = Shop::whereNotNull('plan_id')->with('plan')->orderBy('name')->get()
            ->map(fn (Shop $shop) => ['shop' => $shop, 'reason' => $moves->reason($shop)])
            ->filter(fn (array $row) => $row['reason'] !== null)
            ->map(fn (array $row) => $row + ['suggestion' => $moves->suggest($row['shop'])])
            ->values();

        return [
            'toReview' => $shops,
            'history' => PlanMove::with(['shop', 'movedBy'])->latest('id')->limit(50)->get(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header>Plan Moves</x-ui.page-header>
    </x-slot>

    <div class="space-y-6">
        <x-ui.card title="Shops to review" description="Nothing here changes by itself. Open a shop to compare its plan with the suggested one and move it, one shop at a time.">
            @if ($toReview->isEmpty())
                <x-ui.empty-state title="Nothing to review" description="Every shop on a plan is on one made for its kind of business, or its kind of business has no plans of its own on sale." />
            @else
                <x-ui.table stack :headers="['Shop', 'Business type', 'Plan now', 'Pays', 'Why', 'Suggested', '']">
                    @foreach ($toReview as $row)
                        <x-ui.table-row wire:key="review-{{ $row['shop']->id }}" data-review-shop="{{ $row['shop']->id }}">
                            <x-ui.table-cell primary>{{ $row['shop']->name }}</x-ui.table-cell>
                            <x-ui.table-cell label="Business type">{{ $row['shop']->business_category?->label() ?? 'Not set' }}</x-ui.table-cell>
                            <x-ui.table-cell label="Plan now">{{ $row['shop']->plan->adminName() }}</x-ui.table-cell>
                            <x-ui.table-cell label="Pays">Rs {{ number_format((float) $row['shop']->planPrice(), 2) }}</x-ui.table-cell>
                            <x-ui.table-cell label="Why">{{ $row['reason'] }}</x-ui.table-cell>
                            <x-ui.table-cell label="Suggested">{{ $row['suggestion'] ? $row['suggestion']->adminName().' · '.$row['suggestion']->priceLabel() : 'None fits yet' }}</x-ui.table-cell>
                            <x-ui.table-cell>
                                <a href="{{ route('admin.shops.show', $row['shop']) }}#billing" wire:navigate class="font-semibold text-link hover:underline">Review</a>
                            </x-ui.table-cell>
                        </x-ui.table-row>
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>

        <x-ui.card title="Recent moves">
            @if ($history->isEmpty())
                <x-ui.empty-state title="No moves yet" description="Each shop moved from its page is recorded here." />
            @else
                <x-ui.table stack :headers="['Date', 'Shop', 'From', 'To', 'Price', 'By']">
                    @foreach ($history as $move)
                        <x-ui.table-row wire:key="move-{{ $move->id }}">
                            <x-ui.table-cell primary>{{ $move->created_at->timezone('Asia/Karachi')->format('d M Y, h:i A') }}</x-ui.table-cell>
                            <x-ui.table-cell label="Shop">{{ $move->shop?->name }}</x-ui.table-cell>
                            <x-ui.table-cell label="From">{{ $move->from_plan_name }}</x-ui.table-cell>
                            <x-ui.table-cell label="To">{{ $move->to_plan_name }}</x-ui.table-cell>
                            <x-ui.table-cell label="Price">Rs {{ number_format((float) $move->old_price, 2) }} → Rs {{ number_format((float) $move->new_price, 2) }}{{ $move->kept_price ? ' (kept)' : '' }}</x-ui.table-cell>
                            <x-ui.table-cell label="By">{{ $move->movedBy?->name ?? '—' }}</x-ui.table-cell>
                        </x-ui.table-row>
                    @endforeach
                </x-ui.table>
            @endif
        </x-ui.card>
    </div>
</div>
