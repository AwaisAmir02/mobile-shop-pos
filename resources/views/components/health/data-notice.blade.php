@props([])

{{-- Who is responsible for patients' records (docs/patient-data.md): shown on the Patients screen. --}}
<details {{ $attributes->class(['mb-4 rounded-xl border border-line bg-surface px-4 py-3 text-sm text-ink-muted']) }} data-patient-data-notice>
    <summary class="cursor-pointer font-semibold text-ink">Patients' records and privacy</summary>
    <div class="mt-2 space-y-1.5">
        <p>Your clinic is responsible for its patients' records (the data controller). {{ config('app.name') }} keeps them for you and uses them only to run your account.</p>
        <p>The front desk sees registration, tokens and bills; notes, diagnoses, prescriptions and results need the clinical permission, and every time one is opened, printed or changed it is written to the patient's access log. A signed record is never edited, only amended beside the original.</p>
        <p>Patients see their own prescriptions and reports on their link only after a code sent to their own phone (a child's goes to the parent). Patients never get marketing messages from here. Records are kept until the patient asks for them to be removed and your clinic agrees.</p>
    </div>
</details>
