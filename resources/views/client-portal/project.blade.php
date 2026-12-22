@extends('client-portal.layout')
@section('title', $project->name)
@php
    $button = 'rounded-full border border-line-strong bg-surface px-5 py-2.5 text-sm font-semibold text-ink hover:border-link';
    $day = fn ($at) => $at->copy()->timezone('Asia/Karachi')->format('d M Y');
    $waiting = \App\Enums\DeliverableStatus::Waiting;
@endphp
@section('content')
    <a href="{{ route('client.projects', $code) }}" class="text-sm font-semibold text-link">‹ Projects</a>
    <h1 class="mt-2 break-words text-xl font-extrabold text-ink">{{ $project->name }}</h1>
    <p class="mt-1 text-sm text-ink-muted">{{ $project->reference() }} · {{ $project->status->label() }}{{ $project->due_on ? ' · due '.$project->due_on->format('d M Y') : '' }}</p>
    @if ($errors->any())
        <div class="mt-4 rounded-xl border border-danger/20 bg-danger-soft px-4 py-3 text-sm font-medium text-danger" role="alert">{{ $errors->first() }}</div>
    @endif

    <h2 class="mt-6 font-bold text-ink">Milestones</h2>
    <ul class="mt-2 divide-y divide-line rounded-2xl border border-line bg-surface shadow-soft" data-milestones>
        @foreach ($project->milestones as $milestone)
            <li class="flex flex-wrap items-center justify-between gap-3 px-5 py-3.5 text-sm">
                <span class="min-w-0"><span class="break-words font-semibold text-ink">{{ $milestone->title }}</span><span class="block text-ink-muted">{{ $project->money($milestone->amount) }}{{ $milestone->due_on ? ' · due '.$milestone->due_on->format('d M Y') : '' }}</span></span>
                @if ($milestone->sale)
                    <x-ui.badge :variant="$milestone->sale->amountDue() > 0 ? 'info' : 'success'">{{ $milestone->sale->amountDue() > 0 ? 'Billed' : 'Paid' }}</x-ui.badge>
                @elseif (\App\Actions\Deliverables::isReady($milestone))
                    <x-ui.badge variant="success">Approved</x-ui.badge>
                @elseif ($needsApproval && $project->isActive() && $milestone->deliverables->isEmpty())
                    <form method="POST" action="{{ route('client.milestone.approve', [$code, $project->id, $milestone->id]) }}" onsubmit="return confirm('Approve this milestone? It can be billed after this.')">
                        @csrf
                        <button type="submit" class="{{ $button }}" data-approve-milestone="{{ $milestone->id }}">Approve</button>
                    </form>
                @else
                    <x-ui.badge variant="neutral">In progress</x-ui.badge>
                @endif
            </li>
        @endforeach
    </ul>

    @if ($handsOver)
        <h2 class="mt-8 font-bold text-ink">Work handed over</h2>
        @forelse ($deliverables as $deliverable)
            <section class="mt-3 rounded-2xl border border-line bg-surface p-5 shadow-soft" data-deliverable="{{ $deliverable->id }}">
                <div class="flex flex-wrap items-start justify-between gap-2">
                    <div class="min-w-0"><h3 class="break-words font-bold text-ink">{{ $deliverable->title }}</h3><p class="text-sm text-ink-muted">{{ $deliverable->milestone?->title ?? 'Whole project' }}</p></div>
                    <x-ui.badge :variant="$deliverable->status === $waiting ? 'warning' : $deliverable->status->variant()">{{ $deliverable->status === $waiting ? 'Waiting for you' : $deliverable->status->label() }}</x-ui.badge>
                </div>
                @include('client-portal.version', ['version' => $deliverable->versions->first()])
                @if ($deliverable->versions->count() > 1)
                    <details class="mt-3"><summary class="cursor-pointer text-sm font-semibold text-link">Earlier versions ({{ $deliverable->versions->count() - 1 }})</summary>
                        @foreach ($deliverable->versions->skip(1) as $version)
                            @include('client-portal.version')
                        @endforeach
                    </details>
                @endif
                @if ($project->isActive() && $deliverable->status === $waiting)
                    <form method="POST" action="{{ route('client.answer', [$code, $deliverable->id]) }}" class="mt-4 space-y-3 border-t border-line pt-4" data-answer>
                        <label class="block text-sm font-medium text-ink-muted">Anything to change?
                            <textarea name="feedback" rows="2" maxlength="2000" class="mt-1.5 block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link">{{ (int) old('version') === $deliverable->versions->first()->id ? old('feedback') : '' }}</textarea>
                        </label>
                        <div class="flex flex-wrap gap-2">
                            <button type="submit" name="answer" value="approve" class="rounded-full bg-sale px-5 py-2.5 text-sm font-semibold text-sale-ink shadow-soft hover:bg-sale-hover">Approve</button>
                            <button type="submit" name="answer" value="changes" class="{{ $button }}">Ask for changes</button>
                        </div>
                        @csrf
                        <input type="hidden" name="version" value="{{ $deliverable->versions->first()->id }}">
                    </form>
                @endif
            </section>
        @empty
            <p class="mt-3 rounded-2xl border border-line bg-surface p-6 text-center text-sm text-ink-muted">Nothing yet. Files and links show here when they are ready for you.</p>
        @endforelse
    @endif
@endsection
