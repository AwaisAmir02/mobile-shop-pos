{{-- One version of a deliverable, as the client sees it. --}}
<div class="mt-3 text-sm" data-version="{{ $version->number }}">
    <p class="break-words"><span class="font-semibold text-ink">Version {{ $version->number }}</span> <span class="text-ink-faint">{{ $day($version->created_at) }}</span> ·
        @if ($version->isLink())
            <a href="{{ $version->url }}" target="_blank" rel="noopener noreferrer" class="break-all font-semibold text-link">{{ $version->label() }} ↗︎</a>
        @elseif ($version->hasFile())
            <a href="{{ route('client.file', [$code, $version->id]) }}" class="break-all font-semibold text-link">{{ $version->label() }}</a> <span class="text-ink-faint">{{ \Illuminate\Support\Number::fileSize($version->file_size, maxPrecision: 1) }}</span>
        @else
            <span class="break-all text-ink-muted">{{ $version->label() }} (file removed)</span>
        @endif
    </p>
    @if ($version->note)
        <p class="mt-1 whitespace-pre-line break-words text-ink-muted">{{ $version->note }}</p>
    @endif
    @if ($version->decision)
        <p class="mt-1 text-ink-muted"><span class="font-semibold text-ink">{{ $version->decision->label() }}</span> by {{ $version->decided_name }}, {{ $day($version->decided_at) }}</p>
        @if ($version->feedback)
            <p class="mt-1 whitespace-pre-line break-words text-ink-muted">{{ $version->feedback }}</p>
        @endif
    @endif
</div>
