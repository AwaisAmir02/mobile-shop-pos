{{-- A version's file to download, or its link to open (App\Models\DeliverableVersion). --}}
@if ($version->isLink())
    <a href="{{ $version->url }}" target="_blank" rel="noopener noreferrer" class="break-all font-semibold text-link hover:underline">{{ $version->label() }} ↗︎</a>
@elseif ($version->hasFile())
    <a href="{{ route('projects.file', $version) }}" class="break-all font-semibold text-link hover:underline">{{ $version->label() }}</a>
@else
    <span class="break-all">{{ $version->label() }}</span> <span class="text-xs text-ink-faint">(file removed)</span>
@endif
