{{-- The medicine chart's forms (admissions.chart.medicines): a new order, a dose, stopping an order, and one dose entry with striking it out. --}}
@php($ta = 'block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link')
<x-ui.modal name="med-order" max-width="lg">
    <form wire:submit="saveOrder" class="space-y-4 p-6" data-order-form>
        <h2 class="text-lg font-bold text-ink">New medicine order</h2>
        <div>
            <x-ui.field label="Medicine" name="order.medicine" for="orderMedicine" help="Pick one you stock, or type it.">
                <x-ui.input wire:model.live.debounce.300ms="order.medicine" id="orderMedicine" autocomplete="off" />
            </x-ui.field>
            @foreach ($products as $product)
                <button type="button" wire:click="pickProduct({{ $product->id }})" class="block w-full rounded px-2 py-1 text-left text-sm hover:bg-surface-sunken">{{ $product->name }}</button>
            @endforeach
        </div>
        <div class="grid gap-3 sm:grid-cols-3">
            <x-ui.field label="Dose" name="order.dose" for="orderDose"><x-ui.input wire:model="order.dose" id="orderDose" placeholder="500 mg, 1 g, 10 ml" /></x-ui.field>
            <x-ui.field label="Route" name="order.route" for="orderRoute">
                <div wire:key="sel-order.route-{{ $order['route'] ?? '' }}">
                    <x-ui.select wire:model="order.route" id="orderRoute">
                        @foreach (App\Enums\MedicineRoute::cases() as $r)
                            <option value="{{ $r->value }}">{{ $r->label() }}</option>
                        @endforeach
                    </x-ui.select>
                </div>
            </x-ui.field>
            <x-ui.field label="How often" name="order.frequency" for="orderFrequency">
                <div wire:key="sel-order.frequency-{{ $order['frequency'] ?? '' }}">
                    <x-ui.select wire:model.live="order.frequency" id="orderFrequency">
                        @foreach (App\Enums\MedicineFrequency::cases() as $f)
                            <option value="{{ $f->value }}">{{ $f->label() }} · {{ $f->english() }}</option>
                        @endforeach
                    </x-ui.select>
                </div>
            </x-ui.field>
        </div>
        @php($freq = App\Enums\MedicineFrequency::tryFrom($order['frequency'] ?? ''))
        @if ($freq && App\Support\DoseSchedule::timesNeeded($freq) !== null)
            <x-ui.field label="Times" name="order.times" for="orderTimes"
                help="Empty for the usual {{ implode(', ', App\Support\DoseSchedule::defaultTimes($freq)) }}.">
                <x-ui.input wire:model="order.times" id="orderTimes" placeholder="{{ implode(', ', App\Support\DoseSchedule::defaultTimes($freq)) }}" />
            </x-ui.field>
        @endif
        <div class="grid gap-3 sm:grid-cols-2">
            <x-ui.field label="Starts" name="order.starts_at" for="orderStart"><x-ui.input type="datetime-local" wire:model="order.starts_at" id="orderStart" /></x-ui.field>
            <x-ui.field label="For how many days" name="order.days" for="orderDays" help="Empty to run until stopped.">
                <x-ui.input type="number" min="1" max="90" wire:model="order.days" id="orderDays" />
            </x-ui.field>
        </div>
        <x-ui.field label="Ordered by" name="order.employee_id" for="orderDoctor">
            <div wire:key="sel-order.employee_id-{{ $order['employee_id'] ?? '' }}">
                <x-ui.select wire:model="order.employee_id" id="orderDoctor">
                    <option value="">Choose the doctor</option>
                    @foreach ($doctors as $d)
                        <option value="{{ $d->employee_id }}">Dr {{ $d->employee?->name }}</option>
                    @endforeach
                </x-ui.select>
            </div>
        </x-ui.field>
        <x-ui.field label="Instructions" name="order.instructions" for="orderNotes"><textarea wire:model="order.instructions" id="orderNotes" rows="2" class="{{ $ta }}"></textarea></x-ui.field>
        <x-ui.error :messages="$errors->get('order')" />
        <div class="flex justify-end"><x-ui.button type="submit">Write order</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="med-dose" max-width="md">
    <form wire:submit="saveDose" class="space-y-4 p-6" data-dose-form>
        <h2 class="text-lg font-bold text-ink">{{ $doseOrder?->summary() }}</h2>
        @if ($doseDue !== '')
            <p class="text-sm text-ink-muted">Due {{ Carbon\Carbon::parse($doseDue)->timezone('Asia/Karachi')->format('D d M, g:i A') }}</p>
        @endif
        <x-ui.segmented name="doseStatus" wire:model.live="doseStatus"
            :options="collect(App\Enums\DoseStatus::cases())->mapWithKeys(fn ($s) => [$s->value => $s->label()])->all()" label="What happened" />
        <x-ui.field label="When" name="doseAt" for="doseAt"><x-ui.input type="datetime-local" wire:model="doseAt" id="doseAt" /></x-ui.field>
        <x-ui.field :label="$doseStatus === 'given' ? 'Note (optional)' : 'Why'" name="note" for="doseNote">
            <x-ui.input wire:model="doseNote" id="doseNote" placeholder="{{ $doseStatus === 'given' ? '' : 'Nil by mouth, BP low, not in stock…' }}" />
        </x-ui.field>
        <x-ui.error :messages="array_merge($errors->get('dose'), $errors->get('recorded_at'))" />
        <div class="flex justify-end"><x-ui.button type="submit">Record</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="med-stop" max-width="md">
    <form wire:submit="stopOrder" class="space-y-4 p-6">
        <h2 class="text-lg font-bold text-ink">Stop {{ $stopOrder?->summary() }}?</h2>
        <p class="text-sm text-ink-muted">No more doses fall due from now. To change a dose or the times, stop it and write a new order.</p>
        <x-ui.field label="Why (optional)" name="stopReason" for="stopReason"><x-ui.input wire:model="stopReason" id="stopReason" placeholder="Course done, changed to oral…" /></x-ui.field>
        <x-ui.error :messages="$errors->get('order')" />
        <div class="flex justify-end"><x-ui.button type="submit">Stop order</x-ui.button></div>
    </form>
</x-ui.modal>

<x-ui.modal name="med-entry" max-width="md">
    <div class="space-y-4 p-6">
        @if ($entry)
            <h2 class="text-lg font-bold text-ink">{{ $entry->order?->summary() }}</h2>
            <dl class="grid grid-cols-2 gap-2 text-sm">
                <div><dt class="text-xs text-ink-faint">What happened</dt><dd>{{ $entry->status->label() }}</dd></div>
                <div><dt class="text-xs text-ink-faint">When</dt><dd>{{ $entry->recorded_at->timezone('Asia/Karachi')->format('d M g:i A') }}</dd></div>
                <div><dt class="text-xs text-ink-faint">By</dt><dd>{{ $entry->user?->name ?? '—' }}</dd></div>
                @if ($entry->due_at)
                    <div><dt class="text-xs text-ink-faint">Due</dt><dd>{{ $entry->due_at->timezone('Asia/Karachi')->format('d M g:i A') }}</dd></div>
                @endif
            </dl>
            @if (filled($entry->note))
                <p class="text-sm">{{ $entry->note }}</p>
            @endif
            @if ($entry->isStruckOut())
                <x-ui.note>Struck out {{ $entry->voided_at->timezone('Asia/Karachi')->format('d M g:i A') }}: {{ $entry->void_reason }}</x-ui.note>
            @elseif ($open)
                <form wire:submit="strike" class="space-y-3 border-t border-line pt-4">
                    <x-ui.field label="Entered in error? Strike it out" name="strikeReason" for="strikeReason">
                        <x-ui.input wire:model="strikeReason" id="strikeReason" placeholder="Wrong patient, wrong time…" />
                    </x-ui.field>
                    <div class="flex justify-end"><x-ui.button type="submit" variant="secondary">Strike out</x-ui.button></div>
                </form>
            @endif
        @endif
    </div>
</x-ui.modal>
