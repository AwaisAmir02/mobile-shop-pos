@props(['headers', 'rows', 'empty' => 'Nothing in this period', 'emptyText' => 'Pick another date range.'])

{{--
    A report's own table as it exports (the report's tableHeaders() and
    tableRows(forExcel: false)), so the screen and the file never disagree.
    The first column is the row's name; the rest carry their header as the
    label on a phone.
--}}
@if ($rows === [])
    <x-ui.empty-state :title="$empty" :description="$emptyText" />
@else
    <x-ui.table stack :headers="$headers" {{ $attributes }}>
        @foreach ($rows as $i => $row)
            <x-ui.table-row wire:key="report-row-{{ $i }}">
                @foreach ($row as $c => $cell)
                    @if ($c === 0)
                        <x-ui.table-cell primary class="font-medium text-ink">{{ $cell }}</x-ui.table-cell>
                    @else
                        <x-ui.table-cell :label="$headers[$c]" class="tabular-nums">{{ $cell }}</x-ui.table-cell>
                    @endif
                @endforeach
            </x-ui.table-row>
        @endforeach
    </x-ui.table>
@endif
