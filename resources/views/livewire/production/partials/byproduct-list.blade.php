{{-- A run's by-products, under its quantity ($run with byproducts loaded). --}}
@foreach ($run->byproducts as $made)
    <span class="block text-xs text-ink-faint" data-byproduct="{{ $made->id }}">+ {{ \App\Support\Quantity::plain($made->quantity) }} {{ $made->unit->symbol() }} {{ $made->product_name }}
        (Rs {{ number_format(\App\Support\Quantity::money($made->cost_price, $made->quantity), 2) }})</span>
@endforeach
