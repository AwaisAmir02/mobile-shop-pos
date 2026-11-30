<?php

use App\Actions\ClassAttendance;
use App\Actions\JobCards;
use App\Actions\StudentCheckIns;
use App\Enums\AttendanceStatus;
use App\Livewire\Concerns\Toasts;
use App\Models\ClassSection;
use App\Support\ClassScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Attributes\Url;
use Livewire\Volt\Component;

/**
 * Student Attendance (Education group): the teacher picks their class and
 * the day, everyone starts Present, taps the few who aren't, and saves.
 * Parents of absent children get a WhatsApp alert automatically when the
 * school has it on (school:alerts); otherwise, or until it's approved, each
 * absence has a link to send it by hand. The month view is the register.
 *
 * A student's ID card scanned at the gate, or a fingerprint punch, marks
 * them Present (Late after the school's cut-off) before the teacher does
 * (StudentCheckIns); the teacher's save always has the last word, and no
 * punch ever marks anyone Absent.
 */
new #[Layout('layouts.app')] #[Title('Student Attendance')] class extends Component
{
    use Toasts;

    #[Url(except: '')]
    public string $section = '';

    #[Url(except: '')]
    public string $date = '';

    #[Url(except: 'day')]
    public string $view = 'day';

    /** @var array<int, string> student id => status */
    public array $marks = [];

    public string $scan = '';

    public string $lateAfter = '';

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    public function mount(): void
    {
        $this->date = $this->date !== '' ? $this->date : now('Asia/Karachi')->toDateString();
        $this->lateAfter = Auth::user()->shop->student_late_after ? substr((string) Auth::user()->shop->student_late_after, 0, 5) : '';

        if ($this->section === '' && ($first = $this->sections()->first())) {
            $this->section = (string) $first->id;
        }

        $this->loadMarks();
    }

    public function updatedSection(): void
    {
        $this->loadMarks();
    }

    public function updatedDate(): void
    {
        $this->loadMarks();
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

    protected function loadMarks(): void
    {
        $this->marks = [];

        if (($section = $this->current()) === null || $this->date === '') {
            return;
        }

        foreach (ClassAttendance::register($section, $this->date) as $row) {
            $this->marks[$row['student']->id] = $row['mark']?->status->value ?? AttendanceStatus::Present->value;
        }
    }

    public function mark(int $studentId, string $status): void
    {
        if (array_key_exists($studentId, $this->marks) && AttendanceStatus::tryFrom($status)) {
            $this->marks[$studentId] = $status;
        }
    }

    public function allPresent(): void
    {
        $this->marks = array_map(fn () => AttendanceStatus::Present->value, $this->marks);
    }

    public function save(): void
    {
        $section = $this->current() ?? abort(404);

        try {
            $absent = ClassAttendance::save($section, $this->date, $this->marks, Auth::user());
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->toastSuccess('Saved. '.($absent->isEmpty() ? 'Everyone is in.' : $absent->count().' absent.'));
    }

    /** A student card scanned at the gate (a scanner types the QR in). */
    public function scanCard(): void
    {
        try {
            $result = StudentCheckIns::scan(Auth::user()->shop_id, $this->scan, Auth::id());
        } catch (ValidationException $e) {
            $this->scan = '';
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->scan = '';
        $this->loadMarks();
        $this->toastSuccess($result['mark'] ? $result['name'].': '.$result['mark']->status->label().'.' : $result['name'].' is already marked today.');
    }

    public function saveLateAfter(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);

        try {
            StudentCheckIns::setLateAfter(Auth::user()->shop, $this->lateAfter);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->resetErrorBag();
        $this->toastSuccess($this->lateAfter !== '' ? 'Card and fingerprint arrivals after '.$this->lateAfter.' are marked Late.' : 'No late cut-off: arrivals are marked Present.');
    }

    /** @return \Illuminate\Support\Collection<int, ClassSection> */
    protected function sections()
    {
        return ClassScope::apply(ClassSection::query()->with('schoolClass'), Auth::user(), 'id')->get()
            ->sortBy(fn (ClassSection $s) => sprintf('%05d-%s', $s->schoolClass?->sort_order ?? 0, $s->name))->values();
    }

    public function with(): array
    {
        $section = $this->current();
        $shop = Auth::user()->shop;

        return [
            'sections' => $this->sections(),
            'current' => $section,
            'register' => $section && $this->view === 'day' ? ClassAttendance::register($section, $this->date) : collect(),
            'month' => $section && $this->view === 'month' ? ClassAttendance::month($section, substr($this->date, 0, 7)) : null,
            'statuses' => AttendanceStatus::cases(),
            'shopName' => $shop->invoiceDisplayName(),
            'autoAlerts' => $shop->whatsapp_messaging_enabled && $shop->school_alerts_enabled,
            'limited' => ClassScope::limited(Auth::user()),
            'devicesOn' => $shop->usesTool(\App\Enums\ServiceTradeTool::Biometric) && Auth::user()->hasAccessTo('settings'),
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header subtitle="Mark a class for the day: everyone starts Present">Student Attendance</x-ui.page-header>
    </x-slot>

    @if ($sections->isEmpty())
        <x-ui.empty-state title="{{ $limited ? 'No classes assigned to you yet' : 'No classes yet' }}" description="{{ $limited ? 'Ask the owner to add you as a teacher of your class under Classes.' : 'Add classes under Students → Classes first.' }}" />
    @else
        <div class="mb-4 flex flex-wrap items-end gap-3">
            <x-ui.field label="Class" for="attSection" class="w-56">
                <x-ui.select wire:model.live="section" id="attSection">
                    @foreach ($sections as $s)
                        <option value="{{ $s->id }}">{{ $s->label() }}</option>
                    @endforeach
                </x-ui.select>
            </x-ui.field>
            <x-ui.field label="Day" for="attDate" class="w-44"><x-ui.input wire:model.live="date" id="attDate" type="date" max="{{ now('Asia/Karachi')->toDateString() }}" /></x-ui.field>
            <div class="inline-flex gap-1 rounded-full border border-line bg-surface-sunken/60 p-1" role="group" aria-label="View">
                @foreach (['day' => 'Day', 'month' => 'Month register'] as $value => $label)
                    <button type="button" wire:click="$set('view', '{{ $value }}')" @class(['rounded-full px-4 py-1.5 text-sm font-semibold', 'bg-surface text-ink shadow-soft ring-1 ring-line' => $view === $value, 'text-ink-faint hover:text-ink' => $view !== $value])>{{ $label }}</button>
                @endforeach
            </div>
        </div>

        <div class="mb-4 flex flex-wrap items-end gap-3" data-page-actions>
            <form wire:submit="scanCard" class="flex items-end gap-2" data-scan-card>
                <x-ui.field label="Scan a student card" for="attCardScan" class="w-64"><x-ui.input wire:model="scan" id="attCardScan" placeholder="Point the scanner here" autocomplete="off" /></x-ui.field>
                <x-ui.button type="submit" variant="secondary">Mark</x-ui.button>
            </form>
            @unless ($limited)
                <form wire:submit="saveLateAfter" class="flex items-end gap-2" data-late-after>
                    <x-ui.field label="Late after" name="lateAfter" for="attLateAfter" class="w-32"><x-ui.input wire:model="lateAfter" id="attLateAfter" type="time" /></x-ui.field>
                    <x-ui.button type="submit" variant="ghost">Save</x-ui.button>
                </form>
            @endunless
            @if ($devicesOn)
                <a href="{{ route('biometric-devices.index') }}" class="pb-2 text-sm font-semibold text-link hover:underline" wire:navigate>Fingerprint devices</a>
            @endif
        </div>

        @if ($view === 'day')
            @if ($register->isEmpty())
                <x-ui.empty-state title="No one is studying in {{ $current?->label() }}" description="Admit students into this class under Students." />
            @else
                <x-ui.card :padding="false">
                    <ul class="divide-y divide-line" data-register>
                        @foreach ($register as $row)
                            @php($student = $row['student'])
                            <li class="flex flex-wrap items-center justify-between gap-2 px-4 py-2.5" wire:key="mark-{{ $student->id }}">
                                <span class="text-sm"><span class="font-semibold text-ink">{{ $student->roll_no ? $student->roll_no.'. ' : '' }}{{ $student->name }}</span>
                                    @if ($row['mark']?->status === \App\Enums\AttendanceStatus::Absent && ! $row['mark']->alerted_at && ($wa = JobCards::whatsappLink($student->family?->phone, ClassAttendance::absenceText($student, $date, $shopName))))
                                        <a href="{{ $wa }}" target="_blank" class="ml-2 text-xs font-semibold text-link hover:underline" data-absence-link="{{ $student->id }}">Tell the parent</a>
                                    @elseif ($row['mark']?->alerted_at)
                                        <span class="ml-2 text-xs text-ink-faint">parent told</span>
                                    @endif
                                    @if ($row['mark']?->source)
                                        <span class="ml-2 text-xs text-ink-faint" data-mark-source="{{ $student->id }}">{{ $row['mark']->source === \App\Enums\CheckInSource::Device ? 'fingerprint' : 'card' }} {{ $row['mark']->created_at?->timezone('Asia/Karachi')->format('g:i a') }}</span>
                                    @endif
                                </span>
                                <span class="inline-flex gap-1" role="group" aria-label="{{ $student->name }}">
                                    @foreach ($statuses as $status)
                                        <button type="button" wire:click="mark({{ $student->id }}, '{{ $status->value }}')" @class(['min-w-[2.75rem] rounded-full px-3 py-1.5 text-sm font-semibold ring-1 ring-inset',
                                            'bg-success-soft text-success ring-success/30' => ($marks[$student->id] ?? '') === $status->value && $status === \App\Enums\AttendanceStatus::Present,
                                            'bg-danger-soft text-danger ring-danger/30' => ($marks[$student->id] ?? '') === $status->value && $status === \App\Enums\AttendanceStatus::Absent,
                                            'bg-warning-soft text-warning ring-warning/30' => ($marks[$student->id] ?? '') === $status->value && in_array($status, [\App\Enums\AttendanceStatus::Late, \App\Enums\AttendanceStatus::Leave], true),
                                            'text-ink-faint ring-line hover:text-ink' => ($marks[$student->id] ?? '') !== $status->value,
                                        ]) title="{{ $status->label() }}" data-mark="{{ $student->id }}-{{ $status->value }}">{{ $status->letter() }}</button>
                                    @endforeach
                                </span>
                            </li>
                        @endforeach
                    </ul>
                </x-ui.card>
                <div class="mt-4 flex flex-wrap items-center gap-3">
                    <x-ui.button wire:click="save" data-save-attendance>Save attendance</x-ui.button>
                    <x-ui.button variant="secondary" wire:click="allPresent">All present</x-ui.button>
                    <p class="text-sm text-ink-faint">{{ $autoAlerts ? 'Parents of absent children get a WhatsApp alert within a few minutes.' : 'Automatic absence alerts are off; use "Tell the parent" to send one from your phone.' }}</p>
                </div>
            @endif
        @elseif ($month)
            <div class="overflow-x-auto rounded-xl border border-line bg-surface">
                <table class="min-w-full text-xs" data-month-register>
                    <thead>
                        <tr class="text-ink-faint">
                            <th class="sticky left-0 bg-surface px-3 py-2 text-left">Student</th>
                            @foreach ($month['days'] as $day)
                                <th class="px-1 py-2 font-medium">{{ (int) substr($day, 8, 2) }}</th>
                            @endforeach
                            <th class="px-2 py-2">P</th><th class="px-2 py-2">A</th><th class="px-2 py-2">L</th><th class="px-2 py-2">Lv</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-line">
                        @foreach ($month['rows'] as $row)
                            <tr>
                                <td class="sticky left-0 whitespace-nowrap bg-surface px-3 py-1.5 font-semibold text-ink">{{ $row['student']->name }}</td>
                                @foreach ($month['days'] as $day)
                                    @php($m = $row['marks'][$day] ?? null)
                                    <td class="px-1 py-1.5 text-center {{ $m === \App\Enums\AttendanceStatus::Absent ? 'font-bold text-danger' : 'text-ink-muted' }}">{{ $m?->letter() ?? '' }}</td>
                                @endforeach
                                <td class="px-2 text-center tabular-nums">{{ $row['present'] }}</td><td class="px-2 text-center tabular-nums text-danger">{{ $row['absent'] }}</td><td class="px-2 text-center tabular-nums">{{ $row['late'] }}</td><td class="px-2 text-center tabular-nums">{{ $row['leave'] }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        @endif
    @endif
</div>
