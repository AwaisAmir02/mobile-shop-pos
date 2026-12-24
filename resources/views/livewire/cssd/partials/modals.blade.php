{{-- CSSD modals: a set, a load, a load's check, sending a pack. --}}
<x-ui.modal name="cssd-set" max-width="md">
    <form wire:submit="saveSet" class="space-y-4 p-6" data-set-form>
        <h2 class="text-lg font-bold text-ink">{{ $setId ? 'Edit set' : 'Add a set' }}</h2>
        <div class="grid gap-3 sm:grid-cols-3">
            <x-ui.field label="Tag code" name="setForm.code" for="csCode"><x-ui.input wire:model="setForm.code" id="csCode" placeholder="LAP-01" /></x-ui.field>
            <div class="sm:col-span-2"><x-ui.field label="Name" name="setForm.name" for="csName"><x-ui.input wire:model="setForm.name" id="csName" placeholder="Laparotomy set" /></x-ui.field></div>
        </div>
        <x-ui.field label="Contents" name="setForm.contents" for="csContents">
            <textarea wire:model="setForm.contents" id="csContents" rows="3"
                class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
        </x-ui.field>
        <x-ui.field label="Sterile for (days)" name="setForm.shelf_days" for="csDays" help="How long a pack stays sterile after its load, by how it is wrapped.">
            <x-ui.input type="number" wire:model="setForm.shelf_days" id="csDays" />
        </x-ui.field>
        <x-ui.checkbox wire:model="setForm.is_active" label="In use" />
        <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="cssd-load" max-width="lg">
    <form wire:submit="runLoad" class="space-y-4 p-6" data-load-form>
        <h2 class="text-lg font-bold text-ink">Record a load</h2>
        <div class="grid gap-3 sm:grid-cols-3">
            <x-ui.field label="Method" name="method" for="clMethod">
                <div wire:key="sel-method-{{ $method }}">
                    <x-ui.select wire:model="method" id="clMethod">
                        @foreach (App\Enums\SterilizationMethod::cases() as $m)
                            <option value="{{ $m->value }}">{{ $m->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </div>
            </x-ui.field>
            <x-ui.field label="Machine" name="machine" for="clMachine"><x-ui.input wire:model="machine" id="clMachine" placeholder="Autoclave 1" /></x-ui.field>
            <x-ui.field label="Run at" name="runAt" for="clAt"><x-ui.input type="datetime-local" wire:model="runAt" id="clAt" /></x-ui.field>
        </div>
        <x-ui.field label="Sets in this load" name="setIds" for="clSets">
            <div class="grid gap-2 sm:grid-cols-2" id="clSets">
                @forelse ($loadable as $s)
                    <x-ui.checkbox wire:model="setIds" value="{{ $s->id }}" :label="$s->code.' '.$s->name" wire:key="ls-{{ $s->id }}" />
                @empty
                    <p class="text-sm text-ink-muted">No set is in CSSD: add sets, or wait for packs to come back.</p>
                @endforelse
            </div>
        </x-ui.field>
        <div class="flex justify-end"><x-ui.button type="submit">Record</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="cssd-check" max-width="md">
    <form wire:submit="check" class="space-y-4 p-6" data-check-form>
        <h2 class="text-lg font-bold text-ink">Check the load</h2>
        <p class="text-sm text-ink-muted">Read its indicators (and the printout or Bowie-Dick test for steam). A failed load keeps its packs back.</p>
        <x-ui.field label="Result" name="result" for="ckResult">
            <div class="flex gap-6" id="ckResult">
                <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model.live="result" value="passed" class="border-line-strong"> Passed</label>
                <label class="flex items-center gap-2 text-sm"><input type="radio" wire:model.live="result" value="failed" class="border-line-strong"> Failed</label>
            </div>
        </x-ui.field>
        <x-ui.field label="{{ $result === 'failed' ? 'What failed' : 'Note' }}" name="note" for="ckNote"><x-ui.input wire:model="note" id="ckNote" /></x-ui.field>
        <div class="flex justify-end"><x-ui.button type="submit">Save</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="cssd-issue" max-width="md">
    <form wire:submit="issue" class="space-y-4 p-6" data-issue-form>
        <h2 class="text-lg font-bold text-ink">Send the pack</h2>
        <x-ui.field label="To" name="destination" for="ciTo">
            <div wire:key="sel-destination-{{ $destination }}">
                <x-ui.select wire:model.live="destination" id="ciTo">
                    <option value="">Choose</option>
                    @if ($theatres->isNotEmpty())
                        <optgroup label="Theatres">
                            @foreach ($theatres as $t)
                                <option value="ot:{{ $t->id }}">{{ $t->name }}</option>
                            @endforeach
                        </optgroup>
                    @endif
                    @if ($wards->isNotEmpty())
                        <optgroup label="Wards">
                            @foreach ($wards as $w)
                                <option value="ward:{{ $w->id }}">{{ $w->name }}</option>
                            @endforeach
                        </optgroup>
                    @endif
                    <option value="other">Somewhere else</option>
                </x-ui.select>
            </div>
        </x-ui.field>
        @if ($destination === 'other')
            <x-ui.field label="Where" name="elsewhere" for="ciWhere"><x-ui.input wire:model="elsewhere" id="ciWhere" placeholder="Labour room" /></x-ui.field>
        @endif
        <x-ui.error :messages="$errors->get('pack')" />
        <div class="flex justify-end"><x-ui.button type="submit">Send</x-ui.button></div>
    </form>
</x-ui.modal>
