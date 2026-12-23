{{--
    A school's online admission form (App\Http\Controllers\AdmissionFormController):
    the parent's details and the child's, sent as an enquiry the school follows up.
--}}
@extends('booking.layout')

@section('title', 'Apply for admission')
@section('marker', 'data-admission-page')

@section('content')
    <p class="mt-1 text-sm text-ink-muted">Fill in your child's details and yours. The school will call or WhatsApp you about the next step.</p>

    @if ($classes->isEmpty())
        <div class="mt-4 rounded-xl border border-warning/20 bg-warning-soft px-4 py-3 text-sm font-medium text-warning" data-nothing>
            Admissions can't be applied for online right now. Please call the school.</div>
    @else
        <form class="mt-5 space-y-4" data-admission-form onsubmit="return false">
            <section class="space-y-3 rounded-2xl border border-line bg-surface p-4">
                <h2 class="text-base font-bold text-ink">1. Your child</h2>
                <label class="block text-sm text-ink-muted">Child's name<input name="student_name" required maxlength="120"
                    class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"></label>
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="block text-sm text-ink-muted">Date of birth<input name="student_dob" type="date" required max="{{ now('Asia/Karachi')->toDateString() }}"
                        class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"></label>
                    <label class="block text-sm text-ink-muted">Boy or girl
                        <select name="student_gender" class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink">
                            <option value="">Choose…</option>
                            @foreach ($genders as $gender)
                                <option value="{{ $gender->value }}">{{ $gender->label() }}</option>
                            @endforeach
                        </select>
                    </label>
                </div>
                <label class="block text-sm text-ink-muted">Class applying for
                    <select name="school_class_id" required class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink" data-class-pick>
                        <option value="">Choose…</option>
                        @foreach ($classes as $class)
                            <option value="{{ $class->id }}">{{ $class->name }}</option>
                        @endforeach
                    </select>
                </label>
            </section>

            <section class="space-y-3 rounded-2xl border border-line bg-surface p-4">
                <h2 class="text-base font-bold text-ink">2. You</h2>
                <label class="block text-sm text-ink-muted">Your name (parent or guardian)<input name="parent_name" required maxlength="120" autocomplete="name"
                    class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"></label>
                <label class="block text-sm text-ink-muted">Mobile number (WhatsApp)<input name="phone" required inputmode="tel" maxlength="20"
                    autocomplete="tel" placeholder="0300 1234567" class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"></label>
                <label class="block text-sm text-ink-muted">Anything the school should know <span class="text-ink-faint">(optional)</span>
                    <textarea name="note" rows="3" maxlength="1000" placeholder="Previous school, brothers or sisters already here, a good time to call"
                        class="mt-1 block w-full rounded-lg border-line-strong bg-surface text-sm text-ink"></textarea></label>
                {{-- Left empty by people; a bot fills it. --}}
                <div class="absolute -left-[9999px]" aria-hidden="true"><label>Company<input name="company" tabindex="-1" autocomplete="off"></label></div>
                <p class="text-xs text-ink-faint">{{ $shop->invoiceDisplayName() }} keeps these details to deal with your application, and doesn't share them.</p>
                <button type="button" class="w-full rounded-full bg-primary px-5 py-2.5 text-sm font-semibold text-on-primary disabled:opacity-50" data-submit>Send application</button>
            </section>
        </form>
    @endif
@endsection

@section('script')
    @if ($classes->isNotEmpty())
        <script>
            (() => {
                const form = document.querySelector('[data-admission-form]');
                const submit = form.querySelector('[data-submit]');
                const value = (n) => (form.querySelector('[name="' + n + '"]') || {}).value || '';
                const fields = ['student_name', 'student_dob', 'student_gender', 'school_class_id', 'parent_name', 'phone', 'note', 'company'];

                submit.addEventListener('click', async () => {
                    form.querySelectorAll('[aria-invalid]').forEach((i) => i.removeAttribute('aria-invalid'));
                    submit.disabled = true;
                    const payload = Object.fromEntries(fields.map((n) => [n, value(n)]));
                    payload.issued = {{ $issued }};
                    payload.signature = @json($signature);
                    const body = await hokPost(@json(route('admission.apply', $token)), payload);
                    hokSay(body.message, body.ok);
                    if (body.ok) { form.remove(); return; }
                    submit.disabled = false;
                    const bad = body.field && form.querySelector('[name="' + body.field + '"]');
                    if (bad) { bad.setAttribute('aria-invalid', 'true'); bad.focus(); }
                });
            })();
        </script>
    @endif
@endsection
