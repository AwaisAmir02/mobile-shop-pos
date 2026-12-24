<?php

use App\Actions\JobCardPhotos;
use App\Enums\JobCardStatus;
use App\Enums\JobPhotoStage;
use App\Livewire\Concerns\Toasts;
use App\Models\JobCard;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;
use Livewire\WithFileUploads;

/**
 * On a job card: photos of the unit before and after the work and of damage
 * found. Can be added until the job is cancelled (an after photo often comes
 * at delivery).
 */
new class extends Component
{
    use Toasts, WithFileUploads;

    #[Locked]
    public int $jobCardId;

    public $photo = null;
    public string $stage = 'before';
    public string $caption = '';

    protected function job(): JobCard
    {
        return JobCard::findOrFail($this->jobCardId);
    }

    public function save(): void
    {
        $job = $this->job();
        abort_if($job->status === JobCardStatus::Cancelled, 404);
        $this->resetErrorBag();
        $this->validate([
            'photo' => ['required', 'image', 'max:'.JobCardPhotos::MAX_KB],
            'stage' => ['required', Rule::enum(JobPhotoStage::class)],
            'caption' => ['nullable', 'string', 'max:150'],
        ], ['photo.required' => 'Choose a photo.', 'photo.image' => 'Add a photo (JPG, PNG or WebP).']);

        try {
            JobCardPhotos::attach($job, $this->photo, JobPhotoStage::from($this->stage), $this->caption, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }
        $this->reset('photo', 'caption');
        $this->toastSuccess('Photo kept with the job.');
    }

    public function remove(int $id): void
    {
        JobCardPhotos::remove($this->job()->photos()->findOrFail($id));
    }

    public function with(): array
    {
        $job = $this->job();

        return [
            'groups' => $job->photos()->get()->groupBy(fn ($p) => $p->stage->value),
            'canAdd' => $job->status !== JobCardStatus::Cancelled,
        ];
    }
}; ?>

<div>
    <x-ui.card title="Photos" description="Before, after and any damage found" data-job-photos>
        @foreach (JobPhotoStage::cases() as $s)
            @if ($groups->has($s->value))
                <h3 class="mt-3 text-xs font-semibold tracking-wide text-ink-faint uppercase first:mt-0">{{ $s->label() }}</h3>
                <div class="mt-2 grid grid-cols-3 gap-2 sm:grid-cols-4">
                    @foreach ($groups[$s->value] as $p)
                        <figure wire:key="jp-{{ $p->id }}" class="group relative">
                            <a href="{{ $p->url() }}" target="_blank" rel="noopener" class="block">
                                <img src="{{ $p->url() }}" alt="{{ $p->caption ?? $s->label().' photo' }}" loading="lazy"
                                    class="aspect-square w-full rounded-lg border border-line object-cover" data-job-photo="{{ $s->value }}">
                            </a>
                            @if ($p->caption)<figcaption class="mt-1 truncate text-xs text-ink-muted" title="{{ $p->caption }}">{{ $p->caption }}</figcaption>@endif
                            <button type="button" wire:click="remove({{ $p->id }})" wire:confirm="Remove this photo?"
                                class="absolute top-1 right-1 rounded-full bg-ink/70 px-2 py-0.5 text-xs font-semibold text-surface">Remove</button>
                        </figure>
                    @endforeach
                </div>
            @endif
        @endforeach
        @if ($groups->isEmpty())
            <p class="text-sm text-ink-muted">No photos yet. Take a few as the unit comes in, so its condition is on record.</p>
        @endif

        @if ($canAdd)
            <form wire:submit="save" class="mt-4 space-y-3 border-t border-line pt-4" data-job-photo-form>
                <div class="flex flex-wrap gap-x-4 gap-y-2" role="radiogroup" aria-label="Photo of">
                    @foreach (JobPhotoStage::cases() as $s)
                        <label class="flex items-center gap-1.5 text-sm text-ink"><input type="radio" wire:model="stage" value="{{ $s->value }}"
                            class="h-4 w-4 border-line-strong text-primary focus:ring-link"> {{ $s->label() }}</label>
                    @endforeach
                </div>
                <x-ui.file-input wire:model="photo" accept="image/jpeg,image/png,image/webp" aria-label="Choose a photo" />
                <div wire:loading wire:target="photo" class="text-xs text-ink-faint">Uploading…</div>
                <x-ui.error :messages="$errors->get('photo')" />
                <x-ui.input wire:model="caption" placeholder="Caption (optional), e.g. dent on the left door" maxlength="150" aria-label="Caption" />
                <x-ui.button type="submit" size="sm" variant="secondary" wire:loading.attr="disabled" wire:target="photo">Add Photo</x-ui.button>
            </form>
        @endif
    </x-ui.card>
</div>
