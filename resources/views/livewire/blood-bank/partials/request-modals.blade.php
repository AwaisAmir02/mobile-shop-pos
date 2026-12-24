{{-- The blood request page's modals (blood-bank.request): cross-match, issue, return, transfusion times, reaction. --}}
@php($area = 'block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link')

<x-ui.modal name="bb-match" max-width="md">
    <form wire:submit="crossmatch" class="space-y-4 p-6" data-match-form>
        <h2 class="text-lg font-bold text-ink">Cross-match {{ $unit?->unit_no }}</h2>
        <x-ui.field label="Result" name="matchResult" for="cmResult">
            <div wire:key="sel-matchResult-{{ $matchResult }}">
                <x-ui.select wire:model="matchResult" id="cmResult">
                    @foreach (App\Enums\CrossmatchResult::cases() as $r)
                        <option value="{{ $r->value }}">{{ $r->label() }}</option>
                    @endforeach
                </x-ui.select>
            </div>
        </x-ui.field>
        <x-ui.field label="Method (optional)" name="matchMethod" for="cmMethod"><x-ui.input wire:model="matchMethod" id="cmMethod" placeholder="Saline + AHG" /></x-ui.field>
        <x-ui.error :messages="$errors->get('unit')" />
        <div class="flex justify-end"><x-ui.button type="submit">Record</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="bb-issue" max-width="md">
    <form wire:submit="issue" class="space-y-4 p-6" data-issue-form>
        <h2 class="text-lg font-bold text-ink">Sign out {{ $unit?->unit_no }}</h2>
        <x-ui.field label="Taken to the patient by" name="receivedBy" for="isBy"><x-ui.input wire:model="receivedBy" id="isBy" placeholder="Nurse or attendant's name" /></x-ui.field>
        @if ($emergency && $request->component->isRedCells() && $unit && $unit->reserved_request_id !== $request->id)
            <x-ui.alert variant="warning">Not cross-matched. It goes out now only on a doctor's word, and is recorded so.</x-ui.alert>
            <x-ui.field label="Released by" name="releasedBy" for="isDoc">
                <div wire:key="sel-releasedBy-{{ $releasedBy }}">
                    <x-ui.select wire:model="releasedBy" id="isDoc">
                        <option value="">Choose the doctor</option>
                        @foreach ($doctors as $d)
                            <option value="{{ $d->employee_id }}">Dr {{ $d->employee?->name }}</option>
                        @endforeach
                    </x-ui.select>
                </div>
            </x-ui.field>
        @endif
        <x-ui.error :messages="[...$errors->get('unit'), ...$errors->get('request')]" />
        <div class="flex justify-end"><x-ui.button type="submit">Sign out</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="bb-return" max-width="md">
    <form wire:submit="returnUnit" class="space-y-4 p-6" data-return-form>
        <h2 class="text-lg font-bold text-ink">Unit came back unused</h2>
        <p class="text-sm text-ink-muted">Within {{ App\Actions\BloodBank::RETURN_MINUTES }} minutes it goes back on the shelf; later, it is thrown away. Its charge is cancelled.</p>
        <x-ui.field label="Why" name="returnReason" for="rtWhy"><x-ui.input wire:model="returnReason" id="rtWhy" /></x-ui.field>
        <x-ui.error :messages="$errors->get('issue')" />
        <div class="flex justify-end"><x-ui.button type="submit">Record</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="bb-transfusion" max-width="md">
    <form wire:submit="saveTransfusion" class="space-y-4 p-6" data-transfusion-form>
        <h2 class="text-lg font-bold text-ink">Transfusion times</h2>
        <div class="grid gap-3 sm:grid-cols-2">
            <x-ui.field label="Started" name="startedAt" for="tfStart"><x-ui.input type="datetime-local" wire:model="startedAt" id="tfStart" /></x-ui.field>
            <x-ui.field label="Finished" name="endedAt" for="tfEnd" help="Empty while it runs."><x-ui.input type="datetime-local" wire:model="endedAt" id="tfEnd" /></x-ui.field>
        </div>
        <x-ui.error :messages="$errors->get('issue')" />
        <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="bb-reaction" max-width="lg">
    <form wire:submit="saveReaction" class="space-y-4 p-6" data-reaction-form>
        <h2 class="text-lg font-bold text-ink">Report a transfusion reaction</h2>
        <p class="text-sm text-ink-muted">Stop the transfusion first. A report is written once and kept; details are encrypted.</p>
        <div class="grid gap-3 sm:grid-cols-2">
            <x-ui.field label="Noticed at" name="reaction.noticed_at" for="rxAt"><x-ui.input type="datetime-local" wire:model="reaction.noticed_at" id="rxAt" /></x-ui.field>
            <x-ui.field label="Kind" name="reaction.kind" for="rxKind">
                <div wire:key="sel-reaction.kind-{{ $reaction['kind'] ?? '' }}">
                    <x-ui.select wire:model="reaction.kind" id="rxKind">
                        @foreach (App\Enums\TransfusionReactionKind::cases() as $k)
                            <option value="{{ $k->value }}">{{ $k->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </div>
            </x-ui.field>
            <x-ui.field label="Severity" name="reaction.severity" for="rxSev">
                <div wire:key="sel-reaction.severity-{{ $reaction['severity'] ?? '' }}">
                    <x-ui.select wire:model="reaction.severity" id="rxSev">
                        @foreach (App\Enums\ReactionSeverity::cases() as $s)
                            <option value="{{ $s->value }}">{{ $s->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </div>
            </x-ui.field>
        </div>
        <x-ui.field label="What was seen" name="reaction.details" for="rxSeen"><textarea wire:model="reaction.details" id="rxSeen" rows="2" class="{{ $area }}"></textarea></x-ui.field>
        <x-ui.field label="What was done" name="reaction.action_taken" for="rxDone"><textarea wire:model="reaction.action_taken" id="rxDone" rows="2" class="{{ $area }}"></textarea></x-ui.field>
        <x-ui.error :messages="$errors->get('reaction.issue')" />
        <div class="flex justify-end"><x-ui.button type="submit">Report</x-ui.button></div>
    </form>
</x-ui.modal>
