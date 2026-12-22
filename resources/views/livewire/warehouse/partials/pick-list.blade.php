{{-- Where to take $pickList (App\Actions\Bins::pickList) from: No bin first, then bins by code, as stock leaves. --}}
<x-ui.card title="Pick list" description="Where to take it from" class="mb-6" data-pick-list>
    <ul class="divide-y divide-line text-sm">
        @foreach ($pickList as $row)
            <li class="flex flex-wrap justify-between gap-2 px-4 py-2" wire:key="pick-{{ $row['product']->id }}">
                <span class="font-semibold text-ink">{{ $row['product']->name }}</span>
                <span class="text-ink-muted">
                    @forelse ($row['from'] as $place)
                        {{ $row['product']->unit->amount($place['quantity']) }} from {{ $place['bin']?->code ?? 'No bin' }}{{ $loop->last ? '' : ', ' }}
                    @empty
                        None here
                    @endforelse
                </span>
            </li>
        @endforeach
    </ul>
</x-ui.card>
