{{-- The checks on $finalChecks (App\Livewire\Concerns\RecordsFinalInspection), answered as the goods go into stock. --}}
@if ($finalChecks->isNotEmpty())
    <div class="space-y-2 rounded-lg border border-line p-3" data-final-checks>
        <p class="text-xs font-semibold text-ink-muted">Checks when made <span class="font-normal text-ink-faint">· a failed check stops nothing; enter the failed units as rejects</span></p>
        @foreach ($finalChecks as $check)
            <div class="grid grid-cols-1 gap-1 sm:grid-cols-2 sm:items-center" wire:key="final-check-{{ $check->id }}">
                <label for="final-{{ $check->id }}" class="text-sm text-ink">{{ $check->name }} <span class="text-xs text-ink-faint">{{ $check->limits() }}</span></label>
                @if ($check->kind === \App\Enums\CheckKind::PassFail)
                    <select wire:model="finalResults.{{ $check->id }}" id="final-{{ $check->id }}" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                        <option value="">Choose…</option>
                        <option value="{{ \App\Actions\InspectionResults::PASS }}">Pass</option>
                        <option value="{{ \App\Actions\InspectionResults::FAIL }}">Fail</option>
                    </select>
                @else
                    <x-ui.input wire:model="finalResults.{{ $check->id }}" id="final-{{ $check->id }}" type="number" step="any" />
                @endif
                <x-ui.error class="sm:col-span-2" :messages="$errors->get('results.'.$check->id)" />
            </div>
        @endforeach
    </div>
@endif
