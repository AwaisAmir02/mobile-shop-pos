@props([])

{{-- Who is responsible for students' records (docs/student-data.md): shown on the Students screen. --}}
<details {{ $attributes->class(['mb-4 rounded-xl border border-line bg-surface px-4 py-3 text-sm text-ink-muted']) }} data-student-data-notice>
    <summary class="cursor-pointer font-semibold text-ink">Students' records and privacy</summary>
    <div class="mt-2 space-y-1.5">
        <p>Your school is responsible for its students' records (the data controller). {{ config('app.name') }} keeps them for you and uses them only to run your school's account.</p>
        <p>Keep only what you need: there is no place for B-Form or CNIC numbers or medical notes. Photos are private to your staff. Teachers limited to their own classes see only those students.</p>
        <p>Parents see fees on their link; attendance opens only after a code sent to the parent's mobile. When a student leaves, their photo is deleted, and you can erase their personal details. Their fee bills stay in your accounts.</p>
    </div>
</details>
