@props(['record'])
@use('App\Enums\LibraryLoanStatus')
@use('App\Support\BatchExpiry')
@use('App\Support\LibraryRules')

{{-- A student's library record on their page (App\Actions\LibraryLoans::recordFor): out now, past loans, fines waiting. --}}
<x-ui.card {{ $attributes }} data-student-library>
    <div class="flex items-center justify-between gap-2">
        <h2 class="text-base font-bold text-ink">Library</h2>
        <a href="{{ route('library.index') }}" wire:navigate class="text-xs font-semibold text-link">Issue &amp; return</a>
    </div>
    @if ($record['waiting'] > 0 || $record['fineSoFar'] > 0)
        <p class="mt-1 text-sm text-warning" data-library-fines>
            {{ $record['waiting'] > 0 ? 'Rs '.LibraryRules::rupees($record['waiting']).' waiting for the next fee voucher.' : '' }}
            {{ $record['fineSoFar'] > 0 ? 'Rs '.LibraryRules::rupees($record['fineSoFar']).' in late fines so far on books still out.' : '' }}
        </p>
    @endif
    @if ($record['out']->isEmpty() && $record['history']->isEmpty())
        <p class="mt-2 text-sm text-ink-faint">No books borrowed yet.</p>
    @else
        <ul class="mt-2 divide-y divide-line text-sm">
            @foreach ($record['out'] as $loan)
                @php
                    $late = LibraryRules::lateDays($loan->due_on->toDateString(), BatchExpiry::today());
                    $lateText = $late > 0 ? ' · '.$late.' '.str('day')->plural($late).' late' : '';
                @endphp
                <li class="flex flex-wrap items-center justify-between gap-2 py-2" data-library-out="{{ $loan->id }}">
                    <span><span class="font-semibold text-ink">{{ $loan->book?->title }}</span> <span class="text-ink-faint">· {{ $loan->copy?->reference() }}</span></span>
                    <span @class(['font-semibold text-danger' => $late > 0, 'text-ink-muted' => $late === 0])>Out, due {{ $loan->due_on->format('j M') }}{{ $lateText }}</span>
                </li>
            @endforeach
            @foreach ($record['history'] as $loan)
                <li class="flex flex-wrap items-center justify-between gap-2 py-2 text-ink-muted" data-library-past="{{ $loan->id }}">
                    <span>{{ $loan->book?->title }} <span class="text-ink-faint">· {{ $loan->issued_on->format('j M Y') }}</span></span>
                    @php
                        $outcome = $loan->status === LibraryLoanStatus::Lost ? 'Lost' : 'Back '.$loan->returned_on?->format('j M');
                        $outcome .= $loan->late_days > 0 ? ', '.$loan->late_days.' '.str('day')->plural($loan->late_days).' late' : '';
                        $outcome .= (float) $loan->fine_amount > 0 ? ' · fine Rs '.LibraryRules::rupees((float) $loan->fine_amount) : '';
                        $outcome .= (float) $loan->lost_charge > 0 ? ' · charged Rs '.LibraryRules::rupees((float) $loan->lost_charge) : '';
                    @endphp
                    <span>{{ $outcome }}</span>
                </li>
            @endforeach
        </ul>
    @endif
</x-ui.card>
