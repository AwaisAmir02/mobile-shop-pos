{{-- The member's measurement readings, newest first (the chart's table view). --}}
<div class="mt-3 overflow-x-auto">
    <table class="w-full text-sm" data-progress-readings>
        <thead>
            <tr class="border-b border-line text-left text-xs text-ink-faint">
                <th class="py-2 pr-3 font-medium">Date</th>
                @foreach ($fields as [$label, $unit])
                    <th class="py-2 pr-3 text-right font-medium whitespace-nowrap">{{ $label }} <span class="font-normal">{{ $unit }}</span></th>
                @endforeach
                <th class="py-2"></th>
            </tr>
        </thead>
        <tbody class="divide-y divide-line">
            @foreach ($rows as $row)
                <tr wire:key="bm-{{ $row->id }}">
                    <td class="py-2 pr-3 whitespace-nowrap text-ink">{{ $row->measured_on->format('d M Y') }}@if ($row->note)<span
                        class="block max-w-40 truncate text-xs text-ink-faint" title="{{ $row->note }}">{{ $row->note }}</span>@endif</td>
                    @foreach (array_keys($fields) as $field)
                        <td class="py-2 pr-3 text-right text-ink tabular-nums">{{ $row->{$field} === null ? '–' : rtrim(rtrim(number_format($row->{$field}, 1), '0'), '.') }}</td>
                    @endforeach
                    <td class="py-2 text-right whitespace-nowrap">
                        <x-ui.button size="sm" variant="ghost" wire:click="editMeasurement({{ $row->id }})">Edit</x-ui.button>
                    </td>
                </tr>
            @endforeach
        </tbody>
    </table>
</div>
