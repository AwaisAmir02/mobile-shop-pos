@props(['loans'])

{{-- The library books a child has out, on the parent link (App\Actions\LibraryLoans::outFor), with any fine building up. --}}
@if ($loans->isNotEmpty())
    <div class="mt-2 text-ink-muted" data-parent-library>
        <span class="font-semibold text-ink">Library:</span>
        @foreach ($loans as $loan)
            @php
                $fine = $loan['fine'] > 0 ? ', fine so far Rs '.number_format($loan['fine'], 0) : '';
                $late = $loan['late_days'] > 0 ? ' ('.$loan['late_days'].' '.str('day')->plural($loan['late_days']).' late'.$fine.')' : '';
            @endphp
            <span class="block text-sm">{{ $loan['title'] }}, due back {{ $loan['due_on']->format('D j M') }}{{ $late }}</span>
        @endforeach
    </div>
@endif
