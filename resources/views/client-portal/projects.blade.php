@extends('client-portal.layout')
@section('title', 'Projects')
@section('content')
    @if ($projects->isEmpty())
        <p class="rounded-2xl border border-line bg-surface p-6 text-center text-sm text-ink-muted">No projects yet. Each one shows here once {{ $shop->invoiceDisplayName() }} starts it.</p>
    @else
        <ul class="space-y-3" data-projects>
            @foreach ($projects as $project)
                @php
                    $all = $project->milestones->count();
                    $done = $project->milestones->filter(fn ($m) => $m->isBilled() || \App\Actions\Deliverables::isReady($m))->count();
                @endphp
                <li><a href="{{ route('client.project', [$code, $project->id]) }}" class="block rounded-2xl border border-line bg-surface p-5 shadow-soft hover:border-line-strong">
                    <span class="flex flex-wrap items-center justify-between gap-2"><span class="min-w-0 break-words font-bold text-link">{{ $project->name }}</span><span class="flex gap-2">
                        @if ($handsOver && $project->isActive() && $project->waiting_count > 0)<x-ui.badge variant="warning">{{ $project->waiting_count }} waiting for you</x-ui.badge>@endif
                        @unless ($project->isActive())<x-ui.badge variant="neutral">{{ $project->status->label() }}</x-ui.badge>@endunless
                    </span></span>
                    <span class="mt-1 block text-sm text-ink-muted">{{ $project->reference() }}{{ $project->due_on ? ' · due '.$project->due_on->format('d M Y') : '' }}</span>
                    @if ($all > 0)
                        <span class="mt-3 block h-2 overflow-hidden rounded-full bg-surface-sunken" aria-hidden="true"><span class="block h-full rounded-full bg-success" style="width: {{ round($done / $all * 100) }}%"></span></span>
                        <span class="mt-1 block text-xs text-ink-faint">{{ $done }} of {{ $all }} {{ $all === 1 ? 'milestone' : 'milestones' }} done</span>
                    @endif
                </a></li>
            @endforeach
        </ul>
        <div class="mt-4">{{ $projects->links() }}</div>
    @endif
@endsection
