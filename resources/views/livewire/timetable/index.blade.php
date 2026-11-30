<?php

use App\Actions\Timetable;
use App\Enums\TimetableSchedule;
use App\Livewire\Concerns\Toasts;
use App\Models\ClassSection;
use App\Models\Employee;
use App\Models\SectionSubject;
use App\Support\ClassScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Timetable (Education group P2): each section's week, Monday to Saturday,
 * period by period, filled from the section's subjects and their teachers
 * (Classes → Subjects). A teacher can't be put in two places at once
 * (Timetable::teacherClash). The bell schedule, with an optional separate
 * Friday, is set here too. A teacher sees their own week; a teacher limited
 * to their own classes can look but not change anything.
 */
new #[Layout('layouts.app')] #[Title('Timetable')] class extends Component
{
    use Toasts;

    #[Url(except: '')]
    public string $section = '';

    #[Url(except: '')]
    public string $teacher = '';

    #[Url(except: 'section')]
    public string $view = 'section';

    /** @var array<string, list<array{starts_at: string, ends_at: string, is_break: bool}>> schedule => rows */
    public array $periods = [];

    public bool $fridayOwn = false;

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    public function mount(): void
    {
        if ($this->section === '' && ($first = $this->sections()->first())) {
            $this->section = (string) $first->id;
        }

        $this->loadPeriods();
    }

    protected function loadPeriods(): void
    {
        $shop = Auth::user()->shop;
        $this->fridayOwn = (bool) $shop->friday_timetable;

        foreach (TimetableSchedule::cases() as $schedule) {
            $this->periods[$schedule->value] = Timetable::periods($shop->id, $schedule)
                ->map(fn ($p) => ['starts_at' => substr((string) $p->starts_at, 0, 5), 'ends_at' => substr((string) $p->ends_at, 0, 5), 'is_break' => (bool) $p->is_break])->all();
        }
    }

    protected function guardManage(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);
    }

    public function openPeriods(): void
    {
        $this->guardManage();
        $this->loadPeriods();
        $this->resetErrorBag();
        $this->dispatch('open-modal', name: 'periods-form');
    }

    public function addPeriod(string $schedule): void
    {
        $rows = $this->periods[$schedule] ?? [];
        $last = end($rows) ?: null;
        $start = $last ? $last['ends_at'] : '08:00';
        $this->periods[$schedule][] = ['starts_at' => $start, 'ends_at' => \Carbon\Carbon::parse($start)->addMinutes(40)->format('H:i'), 'is_break' => false];
    }

    public function removePeriod(string $schedule, int $index): void
    {
        unset($this->periods[$schedule][$index]);
        $this->periods[$schedule] = array_values($this->periods[$schedule]);
    }

    public function savePeriods(): void
    {
        $this->guardManage();
        $shop = Auth::user()->shop;

        try {
            Timetable::savePeriods($shop->id, TimetableSchedule::Weekday, $this->periods['weekday'] ?? []);

            if ($this->fridayOwn) {
                Timetable::savePeriods($shop->id, TimetableSchedule::Friday, $this->periods['friday'] ?? []);
            }
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        if ((bool) $shop->friday_timetable !== $this->fridayOwn) {
            // Friday's cells belong to the old schedule's periods: they are cleared when it changes.
            \App\Models\TimetableSlot::query()->where('weekday', 5)->delete();
            $shop->forceFill(['friday_timetable' => $this->fridayOwn])->save();
        }

        $this->dispatch('close-modal', name: 'periods-form');
        $this->toastSuccess('Bell times saved.');
    }

    public function place(int $weekday, int $periodId, string $subjectId): void
    {
        $this->guardManage();
        $section = $this->current() ?? abort(404);

        try {
            $subjectId === '' ? Timetable::clear($section, $weekday, $periodId) : Timetable::place($section, $weekday, $periodId, (int) $subjectId);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());
        }
    }

    protected function current(): ?ClassSection
    {
        if ($this->section === '') {
            return null;
        }

        $section = ClassSection::with('schoolClass')->find((int) $this->section);
        abort_unless($section === null || ClassScope::allows(Auth::user(), $section->id), 403);

        return $section;
    }

    /** @return \Illuminate\Support\Collection<int, ClassSection> */
    protected function sections()
    {
        return ClassScope::apply(ClassSection::query()->with('schoolClass'), Auth::user(), 'id')->get()
            ->sortBy(fn (ClassSection $s) => sprintf('%05d-%s', $s->schoolClass?->sort_order ?? 0, $s->name))->values();
    }

    public function with(): array
    {
        $section = $this->view === 'section' ? $this->current() : null;
        $own = Employee::query()->where('user_id', Auth::id())->value('id');
        $teacherId = $this->teacher !== '' ? (int) $this->teacher : $own;

        return [
            'limited' => ClassScope::limited(Auth::user()),
            'sections' => $this->sections(),
            'current' => $section,
            'week' => $section ? Timetable::week($section) : null,
            'subjects' => $section ? SectionSubject::query()->with(['subject', 'teacher'])->where('class_section_id', $section->id)->get() : collect(),
            'teachers' => Employee::query()->where('is_active', true)->orderBy('name')->get(),
            'teacherId' => $teacherId,
            'teacherWeek' => $this->view === 'teacher' && $teacherId ? Timetable::teacherWeek(Auth::user()->shop_id, $teacherId) : collect(),
            'clashes' => ClassScope::limited(Auth::user()) ? [] : Timetable::clashes(Auth::user()->shop_id),
            'hasPeriods' => ! empty($this->periods['weekday']),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Each section's week, and who teaches when">Timetable</x-ui.page-header>
    </x-slot>

    @unless ($limited)
        <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
            <x-ui.button variant="secondary" wire:click="openPeriods" data-bell-times>Bell times</x-ui.button>
        </div>
    @endunless

    @foreach ($clashes as $clash)
        <x-ui.alert variant="warning" class="mb-2" data-clash>{{ $clash }}</x-ui.alert>
    @endforeach

    <div class="mb-4 flex flex-wrap items-end gap-3">
        <div class="inline-flex gap-1 rounded-full border border-line bg-surface-sunken/60 p-1" role="group" aria-label="View">
            @foreach (['section' => 'By section', 'teacher' => 'By teacher'] as $value => $label)
                <button type="button" wire:click="$set('view', '{{ $value }}')" @class(['rounded-full px-4 py-1.5 text-sm font-semibold', 'bg-surface text-ink shadow-soft ring-1 ring-line' => $view === $value, 'text-ink-faint hover:text-ink' => $view !== $value])>{{ $label }}</button>
            @endforeach
        </div>
        @if ($view === 'section')
            <x-ui.field label="Section" for="ttSection" class="w-56">
                <x-ui.select wire:model.live="section" id="ttSection">
                    @foreach ($sections as $s)
                        <option value="{{ $s->id }}">{{ $s->label() }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
        @else
            <x-ui.field label="Teacher" for="ttTeacher" class="w-56">
                <x-ui.select wire:model.live="teacher" id="ttTeacher">
                    <option value="">{{ $limited ? 'Me' : 'Choose…' }}</option>
                    @unless ($limited)
                        @foreach ($teachers as $t)
                            <option value="{{ $t->id }}">{{ $t->name }}</option>
                        @endforeach
                    @endunless
                </x-ui.select>
            </x-ui.field>
        @endif
    </div>

    @if (! $hasPeriods)
        <x-ui.empty-state title="Set the bell times first" description="{{ $limited ? 'Ask the owner to set the school\'s periods.' : 'Use Bell times to set the school\'s periods, then fill each section\'s week.' }}" />
    @elseif ($view === 'section' && $week)
        <div class="overflow-x-auto rounded-xl border border-line bg-surface" data-timetable>
            <table class="min-w-full text-xs">
                <thead>
                    <tr class="text-ink-faint">
                        <th class="px-3 py-2 text-left">Day</th>
                        @foreach ($week['periods'][1] as $period)
                            <th class="px-2 py-2 text-left font-medium">{{ $period->is_break ? 'Break' : 'P'.$period->number }}<span class="block font-normal">{{ $period->timeLabel() }}</span></th>
                        @endforeach
                    </tr>
                </thead>
                <tbody class="divide-y divide-line">
                    @foreach ($week['days'] as $day => $dayName)
                        <tr wire:key="day-{{ $current->id }}-{{ $day }}">
                            <td class="whitespace-nowrap px-3 py-2 font-semibold text-ink">{{ $dayName }}</td>
                            @foreach ($week['periods'][$day] as $period)
                                @php($cell = $week['cells'][$day.':'.$period->id] ?? null)
                                <td class="px-2 py-1.5 align-top" wire:key="cell-{{ $current->id }}-{{ $day }}-{{ $period->id }}-{{ $cell?->subject_id }}">
                                    @if ($period->is_break)
                                        <span class="text-ink-faint">—</span>
                                    @elseif ($limited)
                                        <span class="font-semibold text-ink">{{ $cell?->subject?->name }}</span><span class="block text-ink-faint">{{ $cell?->teacher?->name }}</span>
                                    @else
                                        <select wire:change="place({{ $day }}, {{ $period->id }}, $event.target.value)" class="w-32 rounded-md border-line-strong bg-surface py-1 text-xs text-ink" aria-label="{{ $dayName }} period {{ $period->number }}" data-cell="{{ $day }}-{{ $period->number }}">
                                            <option value="">—</option>
                                            @foreach ($subjects as $taught)
                                                <option value="{{ $taught->subject_id }}" @selected($cell?->subject_id === $taught->subject_id)>{{ $taught->subject?->name }}</option>
                                            @endforeach
                                        </select>
                                        @if ($cell?->teacher)
                                            <span class="mt-0.5 block text-ink-faint">{{ $cell->teacher->name }}</span>
                                        @endif
                                    @endif
                                </td>
                            @endforeach
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
        @if ($subjects->isEmpty() && ! $limited)
            <p class="mt-2 text-sm text-ink-faint">This section has no subjects yet: add them under Classes → Subjects.</p>
        @endif
    @elseif ($view === 'teacher')
        @if ($teacherWeek->isEmpty())
            <x-ui.empty-state title="No periods for this teacher" description="Their periods appear once they are placed in a section's week." />
        @else
            <x-ui.table :headers="['Day', 'Time', 'Subject', 'Section']" data-teacher-week>
                @foreach ($teacherWeek as $slot)
                    <tr wire:key="tw-{{ $slot->id }}">
                        <td class="px-4 py-2 text-sm">{{ \App\Actions\Timetable::WEEKDAYS[$slot->weekday] ?? '' }}</td>
                        <td class="px-4 py-2 text-sm tabular-nums">{{ $slot->period?->timeLabel() }}</td>
                        <td class="px-4 py-2 text-sm font-semibold text-ink">{{ $slot->subject?->name }}</td>
                        <td class="px-4 py-2 text-sm text-ink-muted">{{ $slot->section?->label() }}</td>
                    </tr>
                @endforeach
            </x-ui.table>
        @endif
    @endif

    <x-ui.modal name="periods-form" max-width="lg">
        <form wire:submit="savePeriods" class="space-y-4 p-6">
            <h2 class="text-lg font-bold text-ink">Bell times</h2>
            <x-ui.checkbox wire:model.live="fridayOwn" value="1" label="Friday has its own (shorter) times" />
            @foreach ($fridayOwn ? \App\Enums\TimetableSchedule::cases() : [\App\Enums\TimetableSchedule::Weekday] as $schedule)
                <div class="space-y-2" wire:key="sched-{{ $schedule->value }}">
                    <p class="text-sm font-semibold text-ink">{{ $fridayOwn ? $schedule->label() : 'Every day' }}</p>
                    @foreach ($periods[$schedule->value] ?? [] as $i => $row)
                        <div class="flex flex-wrap items-center gap-2" wire:key="per-{{ $schedule->value }}-{{ $i }}">
                            <span class="w-8 text-xs text-ink-faint">{{ $i + 1 }}</span>
                            <x-ui.input wire:model="periods.{{ $schedule->value }}.{{ $i }}.starts_at" type="time" class="w-32" aria-label="Starts" />
                            <x-ui.input wire:model="periods.{{ $schedule->value }}.{{ $i }}.ends_at" type="time" class="w-32" aria-label="Ends" />
                            <x-ui.checkbox wire:model="periods.{{ $schedule->value }}.{{ $i }}.is_break" value="1" label="Break" />
                            <button type="button" wire:click="removePeriod('{{ $schedule->value }}', {{ $i }})" class="text-xs text-ink-faint hover:text-danger">Remove</button>
                        </div>
                        <x-ui.error :messages="$errors->get('periods.'.$i)" />
                    @endforeach
                    <button type="button" wire:click="addPeriod('{{ $schedule->value }}')" class="text-sm font-semibold text-link hover:underline">Add a period</button>
                </div>
            @endforeach
            <div class="flex justify-end gap-3"><x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'periods-form' })">Cancel</x-ui.button><x-ui.button type="submit">Save</x-ui.button></div>
        </form>
    </x-ui.modal>
</div>
