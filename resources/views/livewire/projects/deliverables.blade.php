<?php

use App\Actions\Deliverables;
use App\Enums\CompanyTool;
use App\Livewire\Concerns\Toasts;
use App\Models\ClientLogin;
use App\Models\Deliverable;
use App\Models\DeliverableVersion;
use App\Models\Project;
use App\Support\ProjectScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Number;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Attributes\On;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * On a project's page (App\Actions\Deliverables): what was
 * handed over, as files and links in versions, and what the client said about
 * each. Anyone who can open the project adds versions and writes down changes
 * the client asked for; recording an approval needs Sales access, since it
 * can let a milestone be billed.
 */
new class extends Component
{
    use Toasts, WithFileUploads;

    #[Locked]
    public int $projectId;

    /** The deliverable a new version is for, or null for a new deliverable. */
    #[Locked]
    public ?int $versionOf = null;

    public string $title = '';
    public string $milestoneId = '';
    public string $source = 'file';
    public $file = null;
    public string $url = '';
    public string $note = '';

    #[Locked]
    public ?int $openId = null;
    /** The version on screen when it was opened: an answer is about that one. */
    #[Locked]
    public ?int $answering = null;
    public string $clientName = '';
    public string $feedback = '';

    public function mount(Project $project): void
    {
        $this->projectId = $project->id;
    }

    /** Every request, like the page it sits on. */
    public function hydrate(): void
    {
        $this->project();
    }

    protected function project(): Project
    {
        $user = Auth::user();
        abort_unless($user->shop->usesTool(CompanyTool::Deliverables) && ProjectScope::allows($user, $this->projectId), 404);

        return Project::findOrFail($this->projectId);
    }

    protected function deliverable(?int $id): Deliverable
    {
        return Deliverable::where('project_id', $this->projectId)->findOrFail((int) $id);
    }

    /** Closed, or its milestones changed, on the page above. */
    #[On('project-changed')]
    public function refreshProject(): void {}

    public function openForm(?int $versionOf = null): void
    {
        $this->versionOf = $versionOf !== null ? $this->deliverable($versionOf)->id : null;
        $this->reset('title', 'milestoneId', 'source', 'file', 'url', 'note');
        $this->resetErrorBag();
        $this->dispatch('close-modal', name: 'deliverable-view');
        $this->dispatch('open-modal', name: 'deliverable-form');
    }

    public function save(): void
    {
        $project = $this->project();
        $this->resetErrorBag();
        $isFile = $this->source === 'file';

        if ($isFile) {
            $this->validate(
                ['file' => ['required', 'file', 'max:'.config('deliverables.max_mb') * 1024]],
                ['file.required' => 'Choose a file.', 'file.max' => 'A file can be up to '.config('deliverables.max_mb').' MB. Share a bigger one as a link.'],
            );
        }

        try {
            $file = $isFile ? $this->file : null;
            $url = $isFile ? null : $this->url;
            $this->versionOf !== null
                ? Deliverables::addVersion($this->deliverable($this->versionOf), $file, $url, $this->note, Auth::id())
                : Deliverables::add($project, $this->milestoneId, $this->title, $file, $url, $this->note, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->reset('file');
        $this->done('deliverable-form', $this->versionOf !== null ? 'New version added.' : 'Added.');
    }

    public function view(int $id): void
    {
        $deliverable = $this->deliverable($id);
        $this->openId = $id;
        $this->answering = $deliverable->versions()->value('id');
        $this->clientName = (string) $this->project()->customer()->value('name');
        $this->feedback = '';
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'deliverable-view');
    }

    public function approve(): void
    {
        abort_unless(ProjectScope::seesMoney(Auth::user()), 403);
        $this->answer(fn (Deliverable $d) => Deliverables::approve($d, (int) $this->answering, $this->clientName, Auth::id(), null, $this->feedback), 'Approved.');
    }

    public function requestChanges(): void
    {
        $this->answer(fn (Deliverable $d) => Deliverables::requestChanges($d, (int) $this->answering, $this->clientName, $this->feedback, Auth::id()), 'Changes noted. Add a new version when they are done.');
    }

    protected function answer(\Closure $action, string $done): void
    {
        $this->resetErrorBag();

        try {
            $action($this->deliverable($this->openId));
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->done('deliverable-view', $done);
    }

    public function remove(int $id): void
    {
        $deliverable = $this->deliverable($id);
        abort_unless(ProjectScope::seesMoney(Auth::user()) || $deliverable->user_id === Auth::id(), 403);

        try {
            Deliverables::remove($deliverable);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->openId = null;
        $this->done('deliverable-view', 'Removed.');
    }

    public function removeFile(int $versionId): void
    {
        abort_unless(ProjectScope::seesMoney(Auth::user()), 403);

        try {
            Deliverables::removeOldFile(DeliverableVersion::whereIn('deliverable_id', Deliverable::where('project_id', $this->projectId)->select('id'))->findOrFail($versionId));
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('File removed. The version stays in the history.');
    }

    protected function done(string $modal, string $message): void
    {
        $this->dispatch('close-modal', name: $modal);
        $this->toastSuccess($message);
        // The milestones above: which are ready to bill.
        $this->dispatch('deliverables-changed');
    }

    public function with(): array
    {
        $project = $this->project();
        $deliverables = Deliverable::query()->where('project_id', $project->id)->with(['latestVersion', 'milestone'])->orderByDesc('id')->get();

        return [
            'project' => $project,
            'deliverables' => $deliverables,
            'milestones' => $project->milestones()->whereNull('sale_id')->get(['id', 'title']),
            'open' => $this->openId ? Deliverable::where('project_id', $project->id)->with(['versions.user', 'versions.recorder', 'milestone'])->find($this->openId) : null,
            'versionTitle' => $this->versionOf ? $deliverables->firstWhere('id', $this->versionOf)?->title : null,
            'keptUntil' => Deliverables::stored($project)->exists() ? Deliverables::filesKeptUntil($project)?->copy()->timezone('Asia/Karachi') : null,
            // Someone at this client can sign in, so what is added here is seen at once.
            'clientSees' => Auth::user()->shop->usesTool(CompanyTool::ClientPortal) && ClientLogin::where('customer_id', $project->customer_id)->where('is_active', true)->exists(),
            'mayApprove' => ProjectScope::seesMoney(Auth::user()),
            'size' => fn (int $bytes) => Number::fileSize($bytes, maxPrecision: 1),
        ];
    }
}; ?>

<div class="mt-6" data-deliverables>
    <div class="mb-3 flex flex-wrap items-center justify-between gap-2">
        <div>
            <h2 class="text-base font-bold text-ink">Deliverables</h2>
            <p class="text-sm text-ink-muted">Files and links you hand over, and what the client said.</p>
        </div>
        @if ($project->isActive())
            <x-ui.button size="sm" wire:click="openForm" data-new-deliverable>Add deliverable</x-ui.button>
        @endif
    </div>

    @if ($keptUntil)
        <x-ui.alert variant="warning" class="mb-3" data-files-kept-until="{{ $keptUntil->toDateString() }}">Files on this project are removed after {{ $keptUntil->format('d M Y') }}. Download the ones you still need. Links, versions and approvals stay.</x-ui.alert>
    @endif

    @if ($deliverables->isEmpty())
        <x-ui.empty-state title="Nothing handed over yet" :description="$project->isActive() ? 'Add a file or a link, for one milestone or the whole project.' : 'This project closed without any.'" />
    @else
        <x-ui.table stack :headers="['Deliverable', 'For', 'Latest version', 'Client', '']">
            @foreach ($deliverables as $deliverable)
                @php($latest = $deliverable->latestVersion)
                <tr wire:key="deliverable-{{ $deliverable->id }}" data-deliverable="{{ $deliverable->id }}">
                    <td class="ui-cell-primary px-4 py-2.5 text-sm"><button type="button" wire:click="view({{ $deliverable->id }})" class="text-left font-semibold text-ink hover:text-link">{{ $deliverable->title }}</button></td>
                    <td data-label="For" class="px-4 py-2.5 text-sm text-ink-muted">{{ $deliverable->milestone?->title ?? 'Whole project' }}</td>
                    <td data-label="Latest version" class="px-4 py-2.5 text-sm text-ink-muted">@include('livewire.projects.partials.version-source', ['version' => $latest])<span class="block text-xs text-ink-faint">Version {{ $latest->number }} · {{ $latest->created_at->copy()->timezone('Asia/Karachi')->format('d M Y') }}{{ $latest->hasFile() ? ' · '.$size($latest->file_size) : '' }}</span></td>
                    <td data-label="Client" class="px-4 py-2.5 text-sm"><x-ui.badge :variant="$deliverable->status->variant()">{{ $deliverable->status->label() }}</x-ui.badge></td>
                    <td class="ui-cell-actions px-4 py-2.5 text-right text-sm">
                        <x-ui.row-actions label="Actions for {{ $deliverable->title }}">
                            <x-ui.menu-item wire:click="view({{ $deliverable->id }})">{{ $project->isActive() && $deliverable->status === \App\Enums\DeliverableStatus::Waiting ? 'Open and record the answer' : 'Open' }}</x-ui.menu-item>
                            @if ($project->isActive())
                                <x-ui.menu-item wire:click="openForm({{ $deliverable->id }})">Add a new version</x-ui.menu-item>
                                @if ($mayApprove || $deliverable->user_id === auth()->id())
                                    <x-ui.menu-divider />
                                    <x-ui.menu-item danger wire:click="remove({{ $deliverable->id }})" confirm="Remove {{ $deliverable->title }}, with every version and file?" confirm-label="Remove">Remove</x-ui.menu-item>
                                @endif
                            @endif
                        </x-ui.row-actions>
                    </td>
                </tr>
            @endforeach
        </x-ui.table>
    @endif

    <x-ui.modal name="deliverable-form" max-width="lg">
        <form wire:submit="save" class="space-y-4 p-6" data-deliverable-form>
            <h2 class="break-words text-lg font-bold text-ink">{{ $versionTitle ? 'New version of '.$versionTitle : 'Add deliverable' }}</h2>
            <x-ui.error :messages="$errors->get('deliverable')" />
            @if (! $versionTitle)
                <x-ui.field label="Name" name="title" for="deliverableTitle"><x-ui.input wire:model="title" id="deliverableTitle" maxlength="150" placeholder="Home page design" /></x-ui.field>
                <x-ui.field label="For" name="milestoneId" for="deliverableMilestone">
                    <select wire:model="milestoneId" id="deliverableMilestone" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">The whole project</option>
                        @foreach ($milestones as $milestone)
                            <option value="{{ $milestone->id }}">{{ $milestone->title }}</option>
                        @endforeach
                    </select>
                </x-ui.field>
            @endif
            <x-ui.segmented name="deliverable-source" wire:model.live="source" :options="['file' => 'A file', 'link' => 'A link']" label="File or link" class="max-w-xs" />
            @if ($source === 'file')
                <x-ui.field label="File" name="file" for="deliverableFile" help="Up to {{ config('deliverables.max_mb') }} MB. Share a bigger one as a link.">
                    <x-ui.file-input wire:model="file" id="deliverableFile" accept="" />
                    <p wire:loading wire:target="file" class="mt-1 text-xs text-ink-faint">Uploading…</p>
                </x-ui.field>
            @else
                <x-ui.field label="Link" name="url" for="deliverableUrl"><x-ui.input wire:model="url" id="deliverableUrl" type="url" maxlength="2000" placeholder="https://" /></x-ui.field>
            @endif
            <x-ui.field label="Note" name="note" for="deliverableNote" help="Optional: what changed, what to look at"><textarea wire:model="note" id="deliverableNote" rows="2" maxlength="1000" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
            @if ($clientSees)
                <p class="text-xs text-ink-faint" data-client-sees>The client sees this in their portal as soon as you add it, note included.</p>
            @endif
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'deliverable-form' })">Cancel</x-ui.button><x-ui.button type="submit" wire:loading.attr="disabled" wire:target="save, file">Add</x-ui.button></div>
        </form>
    </x-ui.modal>

    <x-ui.modal name="deliverable-view" max-width="lg">
        @if ($open)
            <div class="space-y-4 p-6" wire:key="deliverable-view-{{ $open->id }}" data-deliverable-view>
                <div>
                    <h2 class="break-words text-lg font-bold text-ink">{{ $open->title }}</h2>
                    <p class="text-sm text-ink-muted">{{ $open->milestone?->title ?? 'Whole project' }} · {{ $open->status->label() }}</p>
                </div>

                <ol class="max-h-80 divide-y divide-line overflow-y-auto rounded-xl border border-line">
                    @foreach ($open->versions as $version)
                        <li class="p-3 text-sm" wire:key="version-{{ $version->id }}" data-version="{{ $version->number }}">
                            <div class="flex flex-wrap items-baseline justify-between gap-x-3">
                                <span class="font-semibold text-ink">Version {{ $version->number }}</span>
                                <span class="text-xs text-ink-faint">{{ $version->created_at->copy()->timezone('Asia/Karachi')->format('d M Y, g:i A') }}{{ $version->user ? ' · '.$version->user->name : '' }}</span>
                            </div>
                            <p class="mt-0.5 break-words">@include('livewire.projects.partials.version-source', ['version' => $version])@if ($version->hasFile())<span class="text-xs text-ink-faint"> · {{ $size($version->file_size) }}</span>@endif
                                @if ($version->hasFile() && ! $loop->first && $mayApprove && $project->isActive())
                                    <x-ui.button size="sm" variant="ghost" wire:click="removeFile({{ $version->id }})" confirm="Remove this older file to free its space? The version stays in the history.">Remove file</x-ui.button>
                                @endif
                            </p>
                            @if ($version->note)
                                <p class="mt-1 whitespace-pre-line break-words text-ink-muted">{{ $version->note }}</p>
                            @endif
                            @if ($version->decision)
                                <div class="mt-2 rounded-lg bg-surface-sunken p-2.5 text-ink-muted" data-decision>
                                    <span class="font-semibold text-ink">{{ $version->decision->label() }}</span> by {{ $version->decided_name }}, {{ $version->decided_at->copy()->timezone('Asia/Karachi')->format('d M Y') }}{{ $version->client_login_id ? ' (in the client portal)' : ($version->recorder ? ' (recorded by '.$version->recorder->name.')' : '') }}
                                    @if ($version->feedback)
                                        <p class="mt-1 whitespace-pre-line break-words">{{ $version->feedback }}</p>
                                    @endif
                                </div>
                            @endif
                        </li>
                    @endforeach
                </ol>

                @if ($project->isActive() && $open->status === \App\Enums\DeliverableStatus::Waiting)
                    <div class="space-y-3 border-t border-line pt-4" data-record-answer>
                        <h3 class="text-sm font-bold text-ink">What did the client say?</h3>
                        <x-ui.field label="Who answered" name="clientName" for="deliverableClientName"><x-ui.input wire:model="clientName" id="deliverableClientName" maxlength="120" /></x-ui.field>
                        <x-ui.field label="Changes they want" name="feedback" for="deliverableFeedback" help="Only if they want something changed"><textarea wire:model="feedback" id="deliverableFeedback" rows="2" maxlength="2000" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
                        <x-ui.error :messages="$errors->get('deliverable')" />
                        <div class="flex flex-wrap gap-2">
                            @if ($mayApprove)
                                <x-ui.button type="button" wire:click="approve" wire:loading.attr="disabled" data-approve>Approved</x-ui.button>
                            @endif
                            <x-ui.button type="button" variant="secondary" wire:click="requestChanges" wire:loading.attr="disabled" data-request-changes>Changes requested</x-ui.button>
                        </div>
                    </div>
                @endif

                <div class="flex flex-wrap justify-end gap-3">
                    @if ($project->isActive() && $open->status !== \App\Enums\DeliverableStatus::Waiting)
                        <x-ui.button type="button" variant="secondary" wire:click="openForm({{ $open->id }})">Add a new version</x-ui.button>
                    @endif
                    <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'deliverable-view' })">Close</x-ui.button>
                </div>
            </div>
        @endif
    </x-ui.modal>
</div>
