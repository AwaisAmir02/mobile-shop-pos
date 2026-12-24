@props(['chart'])
{{-- A member's weight over time (one series, so no legend; the readings table below is its table view). --}}
<div x-data="{ point: null }" x-on:mouseleave="point = null" class="relative" data-weight-chart>
    <svg viewBox="0 0 {{ $chart['width'] }} {{ $chart['height'] }}" class="h-auto w-full overflow-visible" role="img"
        aria-label="Weight over time, {{ $chart['points'][0]['text'] }} to {{ end($chart['points'])['text'] }}">
        @foreach ($chart['gridlines'] as $gridline)
            <line x1="{{ $chart['padding']['left'] }}" y1="{{ $gridline['y'] }}" x2="{{ $chart['width'] - $chart['padding']['right'] }}"
                y2="{{ $gridline['y'] }}" class="stroke-line" stroke-width="1" />
            <text x="{{ $chart['padding']['left'] - 8 }}" y="{{ $gridline['y'] + 4 }}" text-anchor="end" class="fill-ink-faint"
                font-size="11">{{ $gridline['label'] }}</text>
        @endforeach
        <text x="{{ $chart['padding']['left'] }}" y="{{ $chart['height'] - 6 }}" text-anchor="start" class="fill-ink-faint"
            font-size="11">{{ $chart['points'][0]['label'] }}</text>
        <text x="{{ $chart['width'] - $chart['padding']['right'] }}" y="{{ $chart['height'] - 6 }}" text-anchor="end" class="fill-ink-faint"
            font-size="11">{{ end($chart['points'])['label'] }}</text>

        <path d="{{ $chart['line'] }}" fill="none" class="stroke-primary" stroke-width="2" stroke-linejoin="round" stroke-linecap="round" />
        @foreach ($chart['points'] as $point)
            <circle cx="{{ $point['x'] }}" cy="{{ $point['y'] }}" r="4" class="fill-primary stroke-surface" stroke-width="2" />
        @endforeach
        @php $last = end($chart['points']); @endphp
        <text x="{{ $last['x'] }}" y="{{ $last['y'] - 10 }}" text-anchor="end" class="fill-ink-muted" font-size="11" font-weight="600">{{ $last['text'] }}</text>

        <g class="pointer-events-none" x-show="point" style="display: none">
            <line :x1="point?.x ?? 0" :x2="point?.x ?? 0" y1="{{ $chart['padding']['top'] }}" y2="{{ $chart['baseline'] }}" class="stroke-line-strong" stroke-width="1" />
            <circle :cx="point?.x ?? 0" :cy="point?.y ?? 0" r="5" class="fill-primary stroke-surface" stroke-width="2" />
        </g>
        @foreach ($chart['points'] as $i => $point)
            <rect x="{{ $chart['hits'][$i]['x'] }}" y="{{ $chart['padding']['top'] }}" width="{{ $chart['hits'][$i]['width'] }}"
                height="{{ $chart['baseline'] - $chart['padding']['top'] }}" fill="transparent" class="cursor-pointer focus:outline-none" tabindex="0"
                aria-label="{{ $point['label'] }}: {{ $point['text'] }}"
                x-on:mouseenter="point = @js($point)" x-on:focus="point = @js($point)" x-on:blur="point = null" />
        @endforeach
    </svg>
    <div x-show="point" x-cloak class="pointer-events-none absolute rounded-lg bg-ink px-2.5 py-1.5 text-xs whitespace-nowrap text-surface shadow-float"
        :style="point ? `left:` + (point.x / {{ $chart['width'] }} * 100) + `%; top:` + (point.y / {{ $chart['height'] }} * 100) + `%; transform: translate(-50%, -140%)` : ''">
        <span x-text="point ? point.label : ''"></span>: <span class="font-semibold" x-text="point ? point.text : ''"></span>
    </div>
</div>
