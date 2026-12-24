<?php

use App\Actions\Batches;
use App\Actions\LibraryLoans;
use App\Actions\StudentCertificates;
use App\Actions\StudentCheckIns;
use App\Actions\Students;
use App\Actions\TransportRoutes;
use App\Enums\CertificateKind;
use App\Enums\EducationTool;
use App\Enums\ExamStatus;
use App\Enums\ServiceTradeTool;
use App\Livewire\Concerns\Toasts;
use App\Models\Batch;
use App\Models\Exam;
use App\Models\Student;
use App\Models\StudentCertificate;
use App\Models\TransportRoute;
use App\ReportQueries\ExamResults;
use App\Services\ReportCardPdfService;
use App\Services\StudentCardPdfService;
use App\Services\StudentCertificatePdfService;
use App\Support\ClassScope;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Title;
use Livewire\Volt\Component;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * One student (Education group P2): the private details (home address, what
 * the ID card shows), their transport route, academy batches, the ID card,
 * fingerprint consent, certificates and published results. Kept off the
 * Students list so that screen stays as it was.
 *
 * Privacy: the home address is shown only here, to staff who may see the
 * student, and on the ID card if the school chooses; never on the parent's
 * link. A child goes on the fingerprint device only after a guardian's
 * consent is recorded. Changes need someone who sees every class; a teacher
 * limited to their own classes sees this page read-only.
 */
new #[Layout('layouts.app')] #[Title('Student')] class extends Component
{
    use Toasts;

    public Student $student;

    public string $homeAddress = '';
    public string $cardPhone = '';
    public string $cardAddress = '';

    public string $routeId = '';
    public string $stop = '';

    public string $batchId = '';
    public string $batchFrom = '';

    public string $consentGuardian = '';

    public string $certificateKind = 'leaving';
    public string $certificateOn = '';
    public string $conduct = '';

    public function boot(): void
    {
        \App\Support\BranchContext::current()->shopWideForRequest();
    }

    public function mount(Student $student): void
    {
        abort_unless(ClassScope::allows(Auth::user(), $student->class_section_id) || $this->inOwnBatch($student), 404);
        $this->student = $student;
        $this->fillForm();
    }

    protected function inOwnBatch(Student $student): bool
    {
        $mine = ClassScope::batchIdsFor(Auth::user());

        return $mine !== null && $student->batches()->whereIn('batches.id', $mine)->exists();
    }

    protected function fillForm(): void
    {
        $this->homeAddress = (string) $this->student->home_address;
        $this->cardPhone = $this->student->card_show_phone === null ? '' : ($this->student->card_show_phone ? '1' : '0');
        $this->cardAddress = $this->student->card_show_address === null ? '' : ($this->student->card_show_address ? '1' : '0');
        $this->routeId = (string) $this->student->transport_route_id;
        $this->stop = (string) $this->student->transport_stop;
        $this->batchFrom = now('Asia/Karachi')->startOfMonth()->toDateString();
        $this->certificateOn = now('Asia/Karachi')->toDateString();
        $this->certificateKind = $this->student->isActive() ? CertificateKind::Character->value : CertificateKind::Leaving->value;
    }

    protected function guardManage(): void
    {
        abort_if(ClassScope::limited(Auth::user()), 403);
    }

    public function saveDetails(): void
    {
        $this->guardManage();
        $this->validate(['homeAddress' => ['nullable', 'string', 'max:300'], 'cardPhone' => ['in:,0,1'], 'cardAddress' => ['in:,0,1']]);
        $this->student->forceFill([
            'home_address' => trim($this->homeAddress) !== '' ? trim($this->homeAddress) : null,
            'card_show_phone' => $this->cardPhone === '' ? null : $this->cardPhone === '1',
            'card_show_address' => $this->cardAddress === '' ? null : $this->cardAddress === '1',
        ])->save();
        $this->toastSuccess('Saved.');
    }

    public function saveRoute(): void
    {
        $this->guardManage();
        $this->guardTool(EducationTool::Transport);

        try {
            TransportRoutes::assign($this->student, $this->routeId !== '' ? (int) $this->routeId : null, $this->stop);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->toastSuccess($this->routeId !== '' ? 'On the route from the next voucher.' : 'Off transport from the next voucher.');
    }

    public function joinBatch(): void
    {
        $this->guardManage();
        $this->guardTool(EducationTool::Batches);
        $this->validate(['batchId' => ['required'], 'batchFrom' => ['required', 'date']], [], ['batchId' => 'batch']);

        try {
            Batches::enroll(Batch::findOrFail((int) $this->batchId), $this->student, $this->batchFrom);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->batchId = '';
        $this->toastSuccess('Added to the batch. Its fee goes on the family\'s voucher from that month.');
    }

    public function leaveBatch(int $batchId): void
    {
        $this->guardManage();
        $this->guardTool(EducationTool::Batches);
        Batches::leave(Batch::findOrFail($batchId), $this->student, now('Asia/Karachi')->toDateString());
        $this->toastSuccess('Taken out of the batch. This month is still billed.');
    }

    public function recordConsent(): void
    {
        $this->guardManage();
        $this->guardTool(ServiceTradeTool::Biometric);

        try {
            StudentCheckIns::consent($this->student, $this->consentGuardian, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->consentGuardian = '';
        $this->student->refresh();
        $this->toastSuccess('Consent recorded.');
    }

    public function sendToDevice(): void
    {
        $this->guardManage();
        $this->guardTool(ServiceTradeTool::Biometric);

        try {
            $count = StudentCheckIns::sendToDevices($this->student);
        } catch (ValidationException $e) {
            $this->toastError(collect($e->errors())->flatten()->first());

            return;
        }

        $this->student->refresh();
        $this->toastSuccess('Sent to '.$count.' '.str('device')->plural($count).' as no. '.$this->student->attendance_pin.'. Enrol the finger on the device.');
    }

    public function withdrawConsent(): void
    {
        $this->guardManage();
        StudentCheckIns::withdraw($this->student);
        $this->student->refresh();
        $this->toastSuccess('Consent withdrawn. The child is being taken off the device.');
    }

    public function issueCertificate(): void
    {
        $this->guardManage();

        try {
            $certificate = StudentCertificates::issue($this->student, CertificateKind::from($this->certificateKind), $this->certificateOn, $this->conduct, Auth::id());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->conduct = '';
        $this->resetErrorBag();
        $this->toastSuccess($certificate->kind->label().' '.$certificate->number.' issued.');
    }

    public function idCard(StudentCardPdfService $cards): StreamedResponse
    {
        return $cards->download($this->student);
    }

    public function certificatePdf(int $id, StudentCertificatePdfService $pdf): StreamedResponse
    {
        $this->guardManage();

        return $pdf->download(StudentCertificate::where('student_id', $this->student->id)->findOrFail($id));
    }

    public function reportCard(int $examId, ReportCardPdfService $cards): StreamedResponse
    {
        $this->guardTool(EducationTool::Exams);

        return $cards->download(Exam::where('status', ExamStatus::Published->value)->findOrFail($examId), $this->student);
    }

    /** A part of this page sold as its own plan row (transport, batches, the device, exams): off its plan, refused. */
    protected function guardTool(EducationTool|ServiceTradeTool $tool): void
    {
        abort_unless(Auth::user()->shop->usesTool($tool), 404);
    }

    public function with(): array
    {
        $shop = Auth::user()->shop;
        $this->student->load(['section.schoolClass', 'family', 'transportRoute', 'batches.subject', 'batches.teacher', 'certificates']);
        $exams = Exam::query()->where('status', ExamStatus::Published->value)->orderByDesc('published_at')->limit(10)->get()
            ->map(fn (Exam $exam) => ['exam' => $exam, 'result' => (new ExamResults($exam))->forStudent($this->student)])
            ->filter(fn (array $row) => $row['result']['papers'] !== [])->values();

        return [
            'limited' => ClassScope::limited(Auth::user()),
            'transportOn' => $shop->usesTool(EducationTool::Transport),
            'batchesOn' => $shop->usesTool(EducationTool::Batches),
            'semestersOn' => $shop->usesTool(EducationTool::Semesters) && (bool) $this->student->section?->schoolClass?->inSemesters(),
            'devicesOn' => $shop->usesTool(ServiceTradeTool::Biometric),
            'routes' => $shop->usesTool(EducationTool::Transport) ? TransportRoute::query()->where('is_active', true)->orderBy('name')->get() : collect(),
            'openBatches' => $shop->usesTool(EducationTool::Batches) ? Batch::query()->where('is_active', true)->whereNotIn('id', $this->student->batches->pluck('id'))->orderBy('name')->get() : collect(),
            'duesWarning' => $this->certificateKind === CertificateKind::Leaving->value ? StudentCertificates::duesWarning($this->student) : null,
            'results' => $exams,
            'shopShowsPhone' => (bool) $shop->id_card_show_phone,
            'shopShowsAddress' => (bool) $shop->id_card_show_address,
            'library' => $shop->usesTool(EducationTool::Library) && Auth::user()->hasAccessTo('library') ? LibraryLoans::recordFor($this->student) : null,
        ];
    }
}; ?>

<div>
    <x-slot name="header">
        <x-ui.page-header back="{{ route('students.index') }}" back-label="Students" subtitle="{{ $student->admission_no }} · {{ $student->classLabel() }}">
            {{ $student->name }}
        </x-ui.page-header>
    </x-slot>

    <div class="mb-4 flex flex-wrap justify-end gap-2" data-page-actions>
        <x-ui.button variant="secondary" wire:click="idCard" data-id-card>ID card</x-ui.button>
        <x-ui.button variant="secondary" href="{{ route('families.show', $student->customer_id) }}" wire:navigate>Family</x-ui.button>
    </div>

    <div class="grid gap-4 lg:grid-cols-2">
        <x-ui.card>
            <form wire:submit="saveDetails" class="space-y-3" data-private-details>
                <h2 class="text-base font-bold text-ink">Private details</h2>
                <p class="text-xs text-ink-faint">Seen only by your staff. Never on the parent's link.</p>
                <x-ui.field label="Home address" name="homeAddress" for="homeAddress" help="For the van pickup and, if you choose, the ID card."><x-ui.input wire:model="homeAddress" id="homeAddress" :disabled="$limited" /></x-ui.field>
                <div class="grid gap-3 sm:grid-cols-2">
                    <x-ui.field label="Parent's phone on the ID card" name="cardPhone" for="cardPhone">
                        <x-ui.select wire:model="cardPhone" id="cardPhone" :disabled="$limited">
                            <option value="">School setting ({{ $shopShowsPhone ? 'shown' : 'hidden' }})</option>
                            <option value="1">Show</option>
                            <option value="0">Hide</option>
                        </x-ui.select>
                    </x-ui.field>
                    <x-ui.field label="Address on the ID card" name="cardAddress" for="cardAddress">
                        <x-ui.select wire:model="cardAddress" id="cardAddress" :disabled="$limited">
                            <option value="">School setting ({{ $shopShowsAddress ? 'shown' : 'hidden' }})</option>
                            <option value="1">Show</option>
                            <option value="0">Hide</option>
                        </x-ui.select>
                    </x-ui.field>
                </div>
                @unless ($limited)
                    <x-ui.button type="submit" size="sm">Save</x-ui.button>
                @endunless
            </form>
        </x-ui.card>

        @if ($transportOn)
            <x-ui.card>
                <form wire:submit="saveRoute" class="space-y-3" data-student-route>
                    <h2 class="text-base font-bold text-ink">Transport</h2>
                    <x-ui.field label="Route" name="transportRouteId" for="routeId">
                        <x-ui.select wire:model="routeId" id="routeId" :disabled="$limited">
                            <option value="">No transport</option>
                            @foreach ($routes as $transportRoute)
                                <option value="{{ $transportRoute->id }}">{{ $transportRoute->name }} · Rs {{ number_format((float) $transportRoute->monthly_fee, 0) }} a month</option>
                            @endforeach
                        </x-ui.select>
                    </x-ui.field>
                    <x-ui.field label="Pickup stop" name="stop" for="stop" help="Optional"><x-ui.input wire:model="stop" id="stop" :disabled="$limited" /></x-ui.field>
                    @unless ($limited)
                        <x-ui.button type="submit" size="sm">Save</x-ui.button>
                    @endunless
                </form>
            </x-ui.card>
        @endif

        @if ($batchesOn)
            <x-ui.card>
                <h2 class="text-base font-bold text-ink">Batches</h2>
                <ul class="mt-2 divide-y divide-line text-sm" data-student-batches>
                    @forelse ($student->batches as $batch)
                        <li class="flex items-center justify-between gap-2 py-2" wire:key="sb-{{ $batch->id }}">
                            <span><span class="font-semibold text-ink">{{ $batch->name }}</span><span class="block text-xs text-ink-faint">{{ $batch->subject?->name }}{{ $batch->teacher ? ' · '.$batch->teacher->name : '' }} · Rs {{ number_format((float) $batch->monthly_fee, 0) }} a month</span></span>
                            @unless ($limited)
                                <x-ui.button size="sm" variant="ghost" wire:click="leaveBatch({{ $batch->id }})" wire:confirm="Take {{ $student->name }} out of {{ $batch->name }}?">Leave</x-ui.button>
                            @endunless
                        </li>
                    @empty
                        <li class="py-2 text-ink-faint">Not in any batch.</li>
                    @endforelse
                </ul>
                @if (! $limited && $openBatches->isNotEmpty())
                    <form wire:submit="joinBatch" class="mt-3 flex flex-wrap items-end gap-2">
                        <x-ui.field label="Add to a batch" name="batchId" for="batchId" class="w-56">
                            <x-ui.select wire:model="batchId" id="batchId"><option value="">Choose…</option>@foreach ($openBatches as $b)<option value="{{ $b->id }}">{{ $b->name }}</option>@endforeach</x-ui.select>
                        </x-ui.field>
                        <x-ui.field label="From" name="batchFrom" for="batchFrom" class="w-40"><x-ui.input wire:model="batchFrom" id="batchFrom" type="date" /></x-ui.field>
                        <x-ui.button type="submit" size="sm" variant="secondary">Add</x-ui.button>
                    </form>
                @endif
            </x-ui.card>
        @endif

        @if ($devicesOn)
            <x-ui.card>
                <h2 class="text-base font-bold text-ink">Fingerprint</h2>
                <p class="mt-1 text-xs text-ink-faint">Optional. A punch marks the child Present (or Late); the teacher's mark always wins, and a missing punch never marks anyone absent. The fingerprint stays on the device only.</p>
                @if ($student->hasBiometricConsent())
                    <p class="mt-3 text-sm text-ink" data-consent>Consent given by {{ $student->biometric_consent_guardian }} on {{ $student->biometric_consent_at->timezone('Asia/Karachi')->format('d M Y') }}.{{ $student->attendance_pin ? ' Device no. '.$student->attendance_pin.'.' : '' }}</p>
                    @unless ($limited)
                        <div class="mt-3 flex flex-wrap gap-2">
                            <x-ui.button size="sm" variant="secondary" wire:click="sendToDevice" data-send-device>Add to the device</x-ui.button>
                            <x-ui.button size="sm" variant="ghost" wire:click="withdrawConsent" wire:confirm="Withdraw consent and take {{ $student->name }} off the device?">Withdraw consent</x-ui.button>
                        </div>
                    @endunless
                @elseif (! $limited)
                    <form wire:submit="recordConsent" class="mt-3 flex flex-wrap items-end gap-2" data-consent-form>
                        <x-ui.field label="Parent or guardian who agreed" name="consentGuardian" for="consentGuardian" class="w-64"><x-ui.input wire:model="consentGuardian" id="consentGuardian" /></x-ui.field>
                        <x-ui.button type="submit" size="sm" variant="secondary">Record consent</x-ui.button>
                    </form>
                @else
                    <p class="mt-3 text-sm text-ink-faint">No consent recorded.</p>
                @endif
            </x-ui.card>
        @endif

        @unless ($limited)
            <x-ui.card>
                <h2 class="text-base font-bold text-ink">Certificates</h2>
                <form wire:submit="issueCertificate" class="mt-2 space-y-3" data-certificate-form>
                    <div class="grid gap-3 sm:grid-cols-2">
                        <x-ui.field label="Certificate" name="certificate" for="certificateKind">
                            <x-ui.select wire:model.live="certificateKind" id="certificateKind">
                                @foreach (CertificateKind::cases() as $kind)
                                    <option value="{{ $kind->value }}">{{ $kind->label() }}</option>
                                @endforeach
                            </x-ui.select>
                        </x-ui.field>
                        <x-ui.field label="Date" name="issuedOn" for="certificateOn"><x-ui.input wire:model="certificateOn" id="certificateOn" type="date" /></x-ui.field>
                    </div>
                    <x-ui.field label="Conduct" name="conduct" for="conduct" :help="$certificateKind === 'character' ? 'In your own words, as it should be printed.' : 'Optional'"><textarea wire:model="conduct" id="conduct" rows="2" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link"></textarea></x-ui.field>
                    @if ($duesWarning)
                        <x-ui.alert variant="warning" data-dues-warning>{{ $duesWarning }}</x-ui.alert>
                    @endif
                    <x-ui.button type="submit" size="sm">Issue</x-ui.button>
                </form>
                @if ($student->certificates->isNotEmpty())
                    <ul class="mt-3 divide-y divide-line text-sm" data-certificates>
                        @foreach ($student->certificates as $certificate)
                            <li class="flex items-center justify-between gap-2 py-2" wire:key="cert-{{ $certificate->id }}">
                                <span>{{ $certificate->kind->label() }} <span class="text-ink-faint">· {{ $certificate->number }} · {{ $certificate->issued_on->format('d M Y') }}</span></span>
                                <x-ui.button size="sm" variant="ghost" wire:click="certificatePdf({{ $certificate->id }})">Print</x-ui.button>
                            </li>
                        @endforeach
                    </ul>
                @endif
            </x-ui.card>
        @endunless

        @if ($results->isNotEmpty())
            <x-ui.card class="lg:col-span-2">
                <h2 class="text-base font-bold text-ink">Results</h2>
                <ul class="mt-2 divide-y divide-line text-sm" data-student-results>
                    @foreach ($results as $row)
                        <li class="flex items-center justify-between gap-2 py-2" wire:key="res-{{ $row['exam']->id }}">
                            <span><span class="font-semibold text-ink">{{ $row['exam']->name }}</span> <span class="text-ink-muted">· {{ \App\Actions\Exams::number($row['result']['obtained']) }}/{{ \App\Actions\Exams::number($row['result']['total']) }} ({{ \App\Actions\Exams::number($row['result']['percent']) }}%) · {{ ! $row['result']['complete'] ? 'Incomplete' : ($row['result']['passed'] ? 'Grade '.$row['result']['grade'] : 'Fail') }}{{ $row['result']['position'] ? ' · Position '.\App\Actions\Exams::positionLabel($row['result']) : '' }}</span></span>
                            <x-ui.button size="sm" variant="ghost" wire:click="reportCard({{ $row['exam']->id }})">Report card</x-ui.button>
                        </li>
                    @endforeach
                </ul>
            </x-ui.card>
        @endif

        @if ($semestersOn)
            <div class="lg:col-span-2"><livewire:students.academic-record :student="$student" /></div>
        @endif

        @if ($library)
            <x-education.library-record :record="$library" class="lg:col-span-2" />
        @endif
    </div>
</div>
