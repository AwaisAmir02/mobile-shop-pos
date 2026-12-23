@props(['days'])
@use('Illuminate\Support\Carbon')

{{-- A child's homework diary on the parent link (App\Actions\Homework::forParent): newest day first. --}}
@if ($days->isNotEmpty())
    <details class="mt-2 rounded-lg border border-line px-3 py-2" open data-parent-homework>
        <summary class="cursor-pointer text-sm font-semibold text-ink">Homework diary</summary>
        <div class="mt-1 space-y-2">
            @foreach ($days as $date => $entries)
                <div>
                    <p class="text-xs font-semibold uppercase tracking-[0.06em] text-ink-faint">{{ Carbon::parse($date)->format('D j M') }}</p>
                    <ul class="mt-0.5 space-y-1">
                        @foreach ($entries as $entry)
                            <li class="text-ink-muted"><span
                                class="font-semibold text-ink">{{ $entry->subjectLabel() }}:</span> {{ $entry->work }}{{ $entry->due_on ? ' (due '.$entry->due_on->format('D j M').')' : '' }}
                                @if ($entry->note)
                                    <span class="block text-xs text-ink-faint">{{ $entry->note }}</span>
                                @endif
                            </li>
                        @endforeach
                    </ul>
                </div>
            @endforeach
        </div>
    </details>
@endif
