@if ($scanned !== [])
    <ul class="mt-3 max-h-60 space-y-1 overflow-y-auto text-sm" role="status" data-scanned>
        @foreach ($scanned as $i => $line)
            <li wire:key="scan-{{ $i }}-{{ md5($line['text']) }}" @class(['rounded-lg px-3 py-1.5', 'bg-success-soft text-ink' => $line['ok'], 'bg-danger-soft font-semibold text-danger' => ! $line['ok']])>{{ $line['text'] }}</li>
        @endforeach
    </ul>
@endif
