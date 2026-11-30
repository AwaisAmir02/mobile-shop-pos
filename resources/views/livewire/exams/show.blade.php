<?php

use App\Actions\Exams;
use App\Actions\JobCards;
use App\Livewire\Concerns\Toasts;
use App\Models\Batch;
use App\Models\ClassSection;
use App\Models\Customer;
use App\Models\Exam;
use App\Models\ExamMark;
use App\Models\ExamPaper;
use App\Models\ExamResultNotice;
use App\Models\SchoolClass;
use App\Models\Student;
use App\Models\Subject;
use App\ReportQueries\ExamResults;
use App\Services\ReportCardPdfService;
use App\Services\WhatsApp\CustomerNotifications;
use App\Support\ClassScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One exam (Education group P2): its papers, marks entry (a paper and a
 * section at a time), and the results per section with positions, report
 * cards and the WhatsApp result to each family (App\Actions\Exams).
 *
 * A teacher limited to their own classes sees only the papers they may mark:
 * their subjects in their sections, and their own batches' tests. Papers,
 * publishing and sending are for someone who sees every class.
 */
new #[Layout('layouts.app')] #[Title('Exam')] class extends Component
{
    use Toasts;

    public Exam $exam;

    #[Url(except: 'marks')]
    public string $tab = 'marks';

    /** "paperId" or "paperId:sectionId" */
    #[Url(except: '')]
    public string $sheet = '';

    #[Url(except: '')]
    public string $group = '';

    /** @var array<int, string> student id => marks or A */
    public array $marks = [];

    public string $paperFor = '';
    public string $paperSubject = '';
    public string $paperMax = '100';
    public string $paperPass = '';

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    public function mount(Exam $exam): void
    {
        $this->exam = $exam;
        $this->sheet = $this->sheet !== '' ? $this->sheet : (string) ($this->sheets()->keys()->first() ?? '');
        $this->loadMarks();
    }

    protected function guardManage(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);
    }

    /**
     * The marks sheets this user may fill: "paper:section" for class papers,
     * "paper" for a batch's test, with a label.
     *
     * @return \Illuminate\Support\Collection<string, string>
     */
    protected function sheets(): \Illuminate\Support\Collection
    {
        $user = Auth::user();
        $sheets = collect();
        $papers = ExamPaper::query()->with(['subject', 'schoolClass.sections', 'batch'])->where('exam_id', $this->exam->id)->orderBy('school_class_id')->orderBy('batch_id')->orderBy('id')->get();

        foreach ($papers as $paper) {
            if ($paper->batch_id !== null) {
                if (ClassScope::allowsBatch($user, (int) $paper->batch_id)) {
                    $sheets[(string) $paper->id] = $paper->label();
                }

                continue;
            }

            foreach ($paper->schoolClass?->sections ?? [] as $section) {
                $section->setRelation('schoolClass', $paper->schoolClass);

                if (ClassScope::allows($user, $section->id) && ClassScope::allowsSubject($user, $section->id, (int) $paper->subject_id)) {
                    $sheets[$paper->id.':'.$section->id] = ($paper->subject?->name ?? 'Paper').' · '.$section->label();
                }
            }
        }

        return $sheets;
    }

    /** @return array{0: ?ExamPaper, 1: ?ClassSection} */
    protected function currentSheet(): array
    {
        if ($this->sheet === '' || ! $this->sheets()->has($this->sheet)) {
            return [null, null];
        }

        [$paperId, $sectionId] = array_pad(explode(':', $this->sheet), 2, null);

        return [ExamPaper::where('exam_id', $this->exam->id)->findOrFail((int) $paperId), $sectionId !== null ? ClassSection::with('schoolClass')->findOrFail((int) $sectionId) : null];
    }

    public function updatedSheet(): void
    {
        $this->loadMarks();
    }

    protected function loadMarks(): void
    {
        $this->marks = [];
        [$paper, $section] = $this->currentSheet();

        if ($paper === null) {
            return;
        }

        $saved = ExamMark::query()->where('exam_paper_id', $paper->id)->get()->keyBy('student_id');

        foreach (Exams::candidates($paper, $section) as $student) {
            $mark = $saved->get($student->id);
            $this->marks[$student->id] = $mark === null ? '' : ($mark->absent ? 'A' : Exams::number((float) $mark->marks));
        }
    }

    public function saveMarks(): void
    {
        [$paper, $section] = $this->currentSheet();
        abort_if($paper === null, 404);

        try {
            $count = Exams::saveMarks($paper, $section, $this->marks, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->resetErrorBag();
        $this->toastSuccess('Marks saved for '.$count.' '.str('student')->plural($count).'.');
    }

    public function addPaper(): void
    {
        $this->guardManage();
        [$kind, $id] = array_pad(explode(':', $this->paperFor), 2, null);

        try {
            Exams::addPaper($this->exam, $kind === 'c' ? (int) $id : null, $kind === 'b' ? (int) $id : null, $this->paperSubject !== '' ? (int) $this->paperSubject : null, $this->paperMax, $this->paperPass);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->paperPass = '';
        $this->paperSubject = '';
        $this->resetErrorBag();
        $this->toastSuccess('Paper added.');
    }

    public function removePaper(int $id): void
    {
        $this->guardManage();

        try {
            Exams::removePaper(ExamPaper::where('exam_id', $this->exam->id)->findOrFail($id));
            $this->toastSuccess('Paper removed.');
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    public function publish(): void
    {
        $this->guardManage();

        try {
            Exams::publish($this->exam, Auth::id());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->exam->refresh();
        $shop = Auth::user()->shop;
        $this->toastSuccess(Exams::sendsAutomatically($shop) && Exams::canSend($shop) ? 'Published. Each family gets its child\'s result on WhatsApp within a few minutes.' : 'Published. Parents see results behind their code; use Send results to message them.');
        $this->tab = 'results';
    }

    public function reopen(): void
    {
        $this->guardManage();
        Exams::reopen($this->exam);
        $this->exam->refresh();
        $this->toastSuccess('Reopened for marks. Parents no longer see it until you publish again.');
    }

    public function sendResults(CustomerNotifications $notifications): void
    {
        $this->guardManage();

        try {
            $sent = Exams::sendResults($this->exam, $notifications);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Sent '.$sent['sent'].' result(s)'.($sent['failed'] ? ', '.$sent['failed'].' could not be sent (see Customer Messages)' : '').'.');
    }

    public function removeExam(): void
    {
        $this->guardManage();

        try {
            Exams::remove($this->exam);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->redirectRoute('exams.index', navigate: true);
    }

    public function reportCard(int $studentId, ReportCardPdfService $cards): StreamedResponse
    {
        abort_unless($this->exam->isPublished() || ! ClassScope::limited(Auth::user()), 403);

        return $cards->download($this->exam, Student::findOrFail($studentId));
    }

    public function reportCards(ReportCardPdfService $cards): ?StreamedResponse
    {
        $rows = $this->groupResults();

        if ($rows->isEmpty()) {
            $this->toastError('Choose a section with results first.');

            return null;
        }

        return $cards->downloadMany($this->exam, $rows->pluck('student'), 'report-cards');
    }

    /** The results groups this user may see: sections ("s:id") and batch tests ("p:id"). */
    protected function groups(): \Illuminate\Support\Collection
    {
        $user = Auth::user();
        $groups = collect();
        $papers = ExamPaper::query()->with(['schoolClass.sections', 'batch', 'subject'])->where('exam_id', $this->exam->id)->get();

        foreach ($papers->whereNotNull('school_class_id')->unique('school_class_id') as $paper) {
            foreach ($paper->schoolClass?->sections ?? [] as $section) {
                $section->setRelation('schoolClass', $paper->schoolClass);

                if (ClassScope::allows($user, $section->id)) {
                    $groups['s:'.$section->id] = $section->label();
                }
            }
        }

        foreach ($papers->whereNotNull('batch_id') as $paper) {
            if (ClassScope::allowsBatch($user, (int) $paper->batch_id)) {
                $groups['p:'.$paper->id] = $paper->label();
            }
        }

        return $groups;
    }

    protected function groupResults(): \Illuminate\Support\Collection
    {
        $groups = $this->groups();
        $key = $groups->has($this->group) ? $this->group : $groups->keys()->first();

        if ($key === null) {
            return collect();
        }

        [$kind, $id] = explode(':', $key);
        $results = new ExamResults($this->exam);

        return $kind === 's' ? $results->forSection(ClassSection::findOrFail((int) $id)) : $results->forBatchPaper(ExamPaper::findOrFail((int) $id));
    }

    public function with(): array
    {
        [$paper, $section] = $this->currentSheet();
        $shop = Auth::user()->shop;
        $limited = ClassScope::limited(Auth::user());
        $groups = $this->groups();
        $rows = $this->tab === 'results' ? $this->groupResults() : collect();
        $families = $rows->isNotEmpty() ? Customer::query()->whereIn('id', $rows->pluck('student.customer_id'))->get()->keyBy('id') : collect();

        return [
            'limited' => $limited,
            'sheets' => $this->sheets(),
            'paper' => $paper,
            'candidates' => $paper ? Exams::candidates($paper, $section) : collect(),
            'papers' => ExamPaper::query()->with(['subject', 'schoolClass', 'batch'])->where('exam_id', $this->exam->id)->orderBy('school_class_id')->orderBy('batch_id')->orderBy('id')->get(),
            'classes' => SchoolClass::query()->orderBy('sort_order')->orderBy('name')->get(),
            'batches' => Batch::query()->where('is_active', true)->orderBy('name')->get(),
            'subjects' => Subject::query()->orderBy('sort_order')->orderBy('name')->get(),
            'groups' => $groups,
            'currentGroup' => $groups->has($this->group) ? $this->group : $groups->keys()->first(),
            'rows' => $rows,
            'families' => $families,
            'sent' => ExamResultNotice::query()->where('exam_id', $this->exam->id)->pluck('student_id')->flip(),
            'canSend' => Exams::canSend($shop),
            'automatic' => Exams::sendsAutomatically($shop),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('exams.index') }}" back-label="Exams" subtitle="{{ $exam->held_on?->format('d M Y') }} · {{ $exam->status->label() }}">
            {{ $exam->name }}
        </x-ui.page-header>
    </x-slot>

    @unless ($limited)
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            @if ($exam->isPublished())
                <x-ui.button variant="secondary" wire:click="reopen" wire:confirm="Reopen for marks? Parents stop seeing these results until you publish again.">Reopen</x-ui.button>
                @if (! $automatic || ! $canSend)
                    <x-ui.button variant="secondary" wire:click="sendResults" data-send-results>Send results</x-ui.button>
                @endif
            @else
                <x-ui.button variant="ghost" wire:click="removeExam" wire:confirm="Remove {{ $exam->name }}?">Remove</x-ui.button>
                <x-ui.button wire:click="publish" wire:confirm="Publish the results? Parents will see them{{ $automatic && $canSend ? ', and each family is sent its child\'s result on WhatsApp' : '' }}." data-publish>Publish results</x-ui.button>
            @endif
        </div>
    @endunless

    <div class="mb-4 inline-flex gap-1 rounded-full border border-line bg-surface-sunken/60 p-1" role="group" aria-label="View">
        @foreach (['marks' => 'Marks', 'results' => 'Results'] + ($limited ? [] : ['papers' => 'Papers']) as $value => $label)
            <button type="button" wire:click="$set('tab', '{{ $value }}')" @class(['rounded-full px-4 py-1.5 text-sm font-semibold', 'bg-surface text-ink shadow-soft ring-1 ring-line' => $tab === $value, 'text-ink-faint hover:text-ink' => $tab !== $value])>{{ $label }}</button>
        @endforeach
    </div>

    @if ($tab === 'papers' && ! $limited)
        <x-ui.card :padding="false">
            <ul class="divide-y divide-line text-sm" data-papers>
                @forelse ($papers as $p)
                    <li class="flex items-center justify-between gap-2 px-5 py-2.5" wire:key="paper-{{ $p->id }}">
                        <span><span class="font-semibold text-ink">{{ $p->label() }}</span><span class="block text-xs text-ink-faint">Out of {{ Exams::number((float) $p->max_marks) }}, pass {{ Exams::number((float) $p->pass_marks) }}</span></span>
                        @unless ($exam->isPublished())
                            <x-ui.button size="sm" variant="ghost" wire:click="removePaper({{ $p->id }})" wire:confirm="Remove this paper and its marks?">Remove</x-ui.button>
                        @endunless
                    </li>
                @empty
                    <li class="px-5 py-6 text-ink-faint">No papers yet.</li>
                @endforelse
            </ul>
        </x-ui.card>
        @unless ($exam->isPublished())
            <form wire:submit="addPaper" class="mt-4 flex flex-wrap items-end gap-3" data-add-paper>
                <x-ui.field label="For" name="paperFor" for="paperFor" class="w-56">
                    <x-ui.select wire:model="paperFor" id="paperFor">
                        <option value="">Choose…</option>
                        @foreach ($classes as $c)
                            <option value="c:{{ $c->id }}">{{ $c->name }} (all sections)</option>
                        @endforeach
                        @foreach ($batches as $b)
                            <option value="b:{{ $b->id }}">Batch: {{ $b->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Subject" name="paperSubject" for="paperSubject" class="w-48">
                    <x-ui.select wire:model="paperSubject" id="paperSubject">
                        <option value="">{{ $batches->isNotEmpty() ? 'The batch\'s subject' : 'Choose…' }}</option>
                        @foreach ($subjects as $s)
                            <option value="{{ $s->id }}">{{ $s->name }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.field label="Out of" name="paperMax" for="paperMax" class="w-24"><x-ui.input wire:model="paperMax" id="paperMax" type="number" min="1" step="0.5" /></x-ui.field>
                <x-ui.field label="Pass mark" name="paperPass" for="paperPass" class="w-28" help="Blank: the subject's %"><x-ui.input wire:model="paperPass" id="paperPass" type="number" min="0" step="0.5" /></x-ui.field>
                <x-ui.button type="submit" variant="secondary">Add paper</x-ui.button>
            </form>
        @endunless
    @elseif ($tab === 'marks')
        @if ($sheets->isEmpty())
            <x-ui.empty-state title="{{ $limited ? 'No papers for you to mark' : 'No papers yet' }}" description="{{ $limited ? 'You can mark the subjects you teach in your sections (Classes → Subjects).' : 'Add the exam\'s papers under Papers.' }}" />
        @else
            <x-ui.field label="Paper" for="sheet" class="mb-4 w-72">
                <x-ui.select wire:model.live="sheet" id="sheet">
                    @foreach ($sheets as $key => $label)
                        <option value="{{ $key }}">{{ $label }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            @if ($paper)
                <form wire:submit="saveMarks">
                    <x-ui.card :padding="false">
                        <p class="border-b border-line px-5 py-2 text-xs text-ink-faint">Out of {{ Exams::number((float) $paper->max_marks) }}, pass {{ Exams::number((float) $paper->pass_marks) }}. Type A for absent; leave blank if not marked yet.</p>
                        <ul class="divide-y divide-line" data-marks-sheet>
                            @forelse ($candidates as $student)
                                <li class="flex flex-wrap items-center justify-between gap-2 px-5 py-2" wire:key="mk-{{ $sheet }}-{{ $student->id }}">
                                    <span class="text-sm font-semibold text-ink">{{ $student->roll_no ? $student->roll_no.'. ' : '' }}{{ $student->name }}</span>
                                    <span class="w-28"><x-ui.input wire:model="marks.{{ $student->id }}" aria-label="Marks for {{ $student->name }}" :disabled="$exam->isPublished()" data-mark-input="{{ $student->id }}" /></span>
                                    <x-ui.error :messages="$errors->get('marks.'.$student->id)" class="basis-full" />
                                </li>
                            @empty
                                <li class="px-5 py-6 text-sm text-ink-faint">No one sits this paper.</li>
                            @endforelse
                        </ul>
                    </x-ui.card>
                    @unless ($exam->isPublished())
                        <x-ui.button type="submit" class="mt-4" data-save-marks>Save marks</x-ui.button>
                    @endunless
                </form>
            @endif
        @endif
    @else
        @if ($groups->isEmpty())
            <x-ui.empty-state title="No results yet" description="Results appear once papers have marks." />
        @else
            <div class="mb-4 flex flex-wrap items-end gap-3">
                <x-ui.field label="Section" for="group" class="w-64">
                    <x-ui.select wire:model.live="group" id="group">
                        @foreach ($groups as $key => $label)
                            <option value="{{ $key }}" @selected($key === $currentGroup)>{{ $label }}</option>
                        @endforeach
                    </x-ui.select>
                </x-ui.field>
                <x-ui.button variant="secondary" wire:click="reportCards" data-report-cards>Print report cards</x-ui.button>
                @if ($exam->isPublished())
                    <p class="pb-2 text-sm text-ink-faint">{{ $automatic && $canSend ? 'Results go to each family on WhatsApp automatically.' : ($canSend ? 'Send results messages every family not sent yet.' : 'WhatsApp results need Customer Messages and school alerts on; the links below still work.') }}</p>
                @endif
            </div>
            <x-ui.table :headers="['#', 'Student', 'Marks', '%', 'Grade', '']" data-results>
                @foreach ($rows as $r)
                    <tr wire:key="res-{{ $r['student']->id }}">
                        <td class="px-4 py-2.5 text-sm tabular-nums">{{ $r['position'] ?? '—' }}</td>
                        <td class="px-4 py-2.5 text-sm font-semibold text-ink">{{ $r['student']->name }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums">{{ Exams::number($r['obtained']) }} / {{ Exams::number($r['total']) }}</td>
                        <td class="px-4 py-2.5 text-sm tabular-nums">{{ Exams::number($r['percent']) }}</td>
                        <td class="px-4 py-2.5 text-sm">{{ ! $r['complete'] ? 'Incomplete' : ($r['passed'] ? $r['grade'] : 'Fail') }}</td>
                        <td class="px-4 py-2.5 text-right text-sm">
                            <span class="inline-flex flex-wrap justify-end gap-2">
                                <button type="button" wire:click="reportCard({{ $r['student']->id }})" class="font-semibold text-link hover:underline">Report card</button>
                                @if ($exam->isPublished() && $r['complete'])
                                    @if ($sent->has($r['student']->id))
                                        <span class="text-xs text-ink-faint">sent</span>
                                    @elseif ($wa = JobCards::whatsappLink($families->get($r['student']->customer_id)?->phone, Exams::resultText($exam, $r['student'], $families->get($r['student']->customer_id)?->ledgerUrl() ?? '')))
                                        <a href="{{ $wa }}" target="_blank" class="font-semibold text-link hover:underline" data-result-link="{{ $r['student']->id }}">WhatsApp</a>
                                    @endif
                                @endif
                            </span>
                        </td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    @endif
</div>
