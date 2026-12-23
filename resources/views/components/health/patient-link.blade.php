@props(['clinic', 'token', 'shop'])
@use('Illuminate\Support\Str')

{{-- A payer's link: each patient's own records, behind a code to that patient's phone (App\Support\PatientLinkView). --}}
<section id="patients" class="mt-6 rounded-2xl border border-line bg-surface shadow-soft" data-patient-records>
    <h2 class="border-b border-line px-5 py-3.5 text-base font-bold text-ink">Prescriptions &amp; reports</h2>
    <ul class="divide-y divide-line text-sm">
        @foreach ($clinic['patients'] as $row)
            @php($patient = $row['patient'])
            <li class="px-5 py-4" data-patient="{{ $patient->id }}">
                <span class="font-semibold text-ink">{{ Str::before(trim($patient->name), ' ') ?: $patient->name }}</span>
                @if ($row['granted'])
                    @foreach ($row['prescriptions'] as $rx)
                        <span class="mt-1.5 flex flex-wrap items-center justify-between gap-2 text-ink-muted" data-patient-rx>
                            <span>Prescription · {{ $rx->signed_at->timezone('Asia/Karachi')->format('d M Y') }}{{ $rx->employee ? ' · '.$rx->employee->name : '' }}</span>
                            <a href="{{ route('customer-ledger.patient-prescription', [$token, $patient->id, $rx->id]) }}" class="text-xs font-semibold text-link hover:underline">Download</a>
                        </span>
                    @endforeach
                    @foreach ($row['reports'] as $report)
                        <span class="mt-1.5 flex flex-wrap items-center justify-between gap-2 text-ink-muted" data-patient-report>
                            <span>{{ $report->test_name }} · {{ $report->signed_at->timezone('Asia/Karachi')->format('d M Y') }}</span>
                            <a href="{{ route('customer-ledger.patient-report', [$token, $patient->id, $report->id]) }}" class="text-xs font-semibold text-link hover:underline">Download</a>
                        </span>
                    @endforeach
                    @if ($row['prescriptions']->isEmpty() && $row['reports']->isEmpty())
                        <span class="mt-1 block text-ink-faint">Nothing ready to download yet.</span>
                    @endif
                @elseif (! $row['available'])
                    <span class="mt-1 block text-ink-muted">These records are private. Please ask {{ $shop->invoiceDisplayName() }} for them.</span>
                @elseif ((int) session('patient_code_for') === $patient->id)
                    <form method="POST" action="{{ route('customer-ledger.patient-verify', [$token, $patient->id]) }}" class="mt-2 flex flex-wrap items-end gap-3" data-patient-code-form>
                        @csrf
                        <label class="block min-w-0 flex-1 text-sm font-medium text-ink-muted">
                            Code sent to {{ $row['phone'] }}
                            <input type="text" name="code" inputmode="numeric" autocomplete="one-time-code" maxlength="10" required
                                class="mt-1.5 block w-full rounded-lg border-line-strong bg-surface py-2.5 text-base text-ink focus:border-link focus:ring-link">
                        </label>
                        <button type="submit" class="inline-flex items-center justify-center rounded-full bg-primary px-6 py-3 text-base font-semibold text-on-primary shadow-soft">Open</button>
                        @error('patient_code')<p class="basis-full text-sm text-danger">{{ $message }}</p>@enderror
                    </form>
                @else
                    <form method="POST" action="{{ route('customer-ledger.patient-code', [$token, $patient->id]) }}" class="mt-1" data-patient-send-code>
                        @csrf
                        <span class="block text-ink-muted">Private to the patient. We'll send a code to {{ $row['phone'] }} to open them.</span>
                        <button type="submit" class="mt-2 inline-flex items-center justify-center rounded-full border border-line-strong px-5 py-2.5 text-sm font-semibold text-ink hover:border-link">Send a code</button>
                    </form>
                @endif
            </li>
        @endforeach
    </ul>
    <p class="border-t border-line px-5 py-3 text-xs text-ink-faint">{{ $shop->invoiceDisplayName() }} is responsible for these records and keeps them with {{ config('app.name') }}.</p>
</section>
