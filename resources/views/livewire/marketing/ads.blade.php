<?php

use App\Enums\Integration;
use App\Enums\PostKind;
use App\Models\MarketingPost;
use App\Models\MetaAdCampaign;
use App\Services\Marketing\MarketingStats;
use App\Services\Marketing\MetaAdsManager;
use Illuminate\Support\Facades\Auth;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Livewire\WithPagination;

new #[Layout('layouts.app')] #[Title('Ads')] class extends Component
{
    use WithPagination;

    public string $postId = '';

    public function mount(): void
    {
        abort_unless(Auth::user()->shop?->ads_enabled, 403);
    }

    public function startFromPost(): void
    {
        $this->validate(['postId' => ['required', 'integer']]);
        $post = MarketingPost::findOrFail((int) $this->postId);

        $this->redirectRoute('marketing.ads.create', ['post' => $post->id], navigate: true);
    }

    public function with(): array
    {
        $campaigns = MetaAdCampaign::query()->with('post')->latest('id')->paginate(15);

        return [
            'adAccount' => MetaAdsManager::adAccount(Auth::user()->shop_id),
            'hasHistory' => MetaAdCampaign::query()->exists(),
            'campaigns' => $campaigns,
            'results' => $campaigns->getCollection()->mapWithKeys(fn (MetaAdCampaign $c) => [$c->id => MarketingStats::adResults($c)]),
            'totals' => (new MarketingStats(now()->subDays(29), now()))->adTotals(),
            'posts' => MarketingPost::query()->whereIn('kind', [PostKind::Product->value, PostKind::Review->value])->latest('id')->limit(30)->get(),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header>Marketing</x-ui.page-header>
    </x-slot>

    <x-marketing.nav active="marketing.ads" />

    <x-ui.connect-first
        :integration="Integration::MetaAds"
        :connected="$adAccount !== null"
        :history="$hasHistory"
        title="Run Facebook and Instagram ads"
        description="Turn any of your posts into an ad and see which ads bring real orders and sales. Meta charges your own ad account: HisabOKitab never charges for ad spend."
        :points="['Start an ad from a post you already made', 'Send people straight into your WhatsApp chat', 'See spend, orders and return on every ad']"
        :headers="['Campaign', 'Goal', 'Status', 'Budget', 'Spent', 'Orders', 'Sales']"
        :rows="[
            ['Eid collection', 'WhatsApp chats', ['badge' => 'Running', 'variant' => 'success'], 'Rs 1,500/day', 'Rs 8,250', '14', 'Rs 61,400'],
            ['New arrivals', 'Reach', ['badge' => 'Running', 'variant' => 'success'], 'Rs 800/day', 'Rs 4,000', '6', 'Rs 22,900'],
            ['Weekend offer', 'WhatsApp chats', ['badge' => 'Ended', 'variant' => 'neutral'], 'Rs 1,000/day', 'Rs 3,000', '9', 'Rs 31,750'],
            ['Store visit', 'Reach', ['badge' => 'Paused', 'variant' => 'warning'], 'Rs 600/day', 'Rs 1,800', '2', 'Rs 5,600'],
        ]"
    >

    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-4">
        @foreach ([
            'Ad spend (30 days)' => ($adAccount?->meta['currency'] ?? 'Rs').' '.number_format($totals['spend'], 2),
            'WhatsApp orders from ads' => $totals['orders'],
            'Sales from ads' => 'Rs '.number_format($totals['revenue']),
            'Return on ad spend' => $totals['roas'] !== null ? $totals['roas'].'×' : '—',
        ] as $label => $value)
            <x-ui.card :padding="false">
                <div class="px-5 py-4">
                    <p class="text-xs font-medium uppercase tracking-wide text-ink-faint">{{ $label }}</p>
                    <p class="mt-1 text-2xl font-semibold tabular-nums text-ink">{{ $value }}</p>
                </div>
            </x-ui.card>
        @endforeach
    </div>

    @if ($adAccount)
        <x-ui.card title="Start a new ad" description="Ads are made from one of your posts, so the same image, caption and REF code are used." class="mt-6">
            <form wire:submit="startFromPost" class="flex flex-col gap-3 sm:flex-row sm:items-end">
                <x-ui.field label="Post" name="postId" for="ad-post" class="flex-1">
                    <x-ui.select wire:model="postId" id="ad-post">
                        <option value="">Choose a post…</option>
                        @foreach ($posts as $post)
                            <option value="{{ $post->id }}">{{ $post->title }} · {{ $post->refTag() }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.button type="submit">Continue</x-ui.button>
            </form>
        </x-ui.card>
    @endif

    <div class="mt-6">
        @if ($campaigns->isEmpty())
            <x-ui.empty-state title="No ads yet" description="Boost a post to reach more people, or run a WhatsApp ad that brings customers straight into your chat." />
        @else
            <x-ui.table stack :headers="['Campaign', 'Goal', 'Status', 'Budget', 'Spent', 'Orders', 'Sales', 'ROAS', '']">
                @foreach ($campaigns as $campaign)
                    @php($r = $results[$campaign->id])
                    <x-ui.table-row wire:key="ad-{{ $campaign->id }}">
                        <x-ui.table-cell primary class="font-medium text-ink">
                            {{ $campaign->post?->title ?? $campaign->name }}
                            <div class="text-xs text-ink-faint">{{ $campaign->start_at->format('d M') }} – {{ $campaign->end_at->format('d M Y') }}</div>
                        </x-ui.table-cell>
                        <x-ui.table-cell label="Goal">{{ $campaign->goal->label() }}</x-ui.table-cell>
                        <x-ui.table-cell label="Status"><x-ui.badge :variant="$campaign->status->badge()">{{ $campaign->status->label() }}</x-ui.badge></x-ui.table-cell>
                        <x-ui.table-cell label="Budget" class="tabular-nums">{{ $campaign->currency }} {{ number_format($campaign->daily_budget) }}/day</x-ui.table-cell>
                        <x-ui.table-cell label="Spent" class="tabular-nums">{{ $campaign->currency }} {{ number_format($r['spend'], 2) }}</x-ui.table-cell>
                        <x-ui.table-cell label="Orders" class="font-semibold tabular-nums text-ink">{{ $r['orders'] }}</x-ui.table-cell>
                        <x-ui.table-cell label="Sales" class="tabular-nums">Rs {{ number_format($r['revenue']) }}</x-ui.table-cell>
                        <x-ui.table-cell label="ROAS" class="tabular-nums">{{ $r['roas'] !== null ? $r['roas'].'×' : '—' }}</x-ui.table-cell>
                        <x-ui.table-cell actions align="right">
                            <x-ui.button href="{{ route('marketing.ads.show', $campaign) }}" wire:navigate size="sm" variant="secondary">Open</x-ui.button>
                        </x-ui.table-cell>
                    </x-ui.table-row>
                @endforeach
            </x-ui.table>
            <div class="mt-4">{{ $campaigns->links() }}</div>
        @endif
    </div>
    </x-ui.connect-first>
</div>
