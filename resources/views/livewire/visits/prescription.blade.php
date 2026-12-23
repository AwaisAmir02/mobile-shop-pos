<?php

use App\Actions\PatientPrescriptions;
use App\Enums\ClinicalStatus;
use App\Enums\HealthTool;
use App\Enums\MedicineFrequency;
use App\Enums\MedicineTiming;
use App\Livewire\Concerns\Toasts;
use App\Models\PatientPrescription;
use App\Models\Product;
use App\Models\Visit;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Locked;
use Livewire\Volt\Component;

/**
 * A visit's prescriptions, inside the visit screen: medicines from the
 * dispensary's stock or typed in, with dose, how often, days and when;
 * signed, then printed on the letterhead. A signed one is fixed: a change
 * is a new prescription.
 */
new class extends Component
{
    use Toasts;

    #[Locked]
    public int $visitId;

    #[Locked]
    public ?int $editingId = null;

    /** @var list<array<string, string>> */
    public array $items = [];

    public string $notes = '';
    public string $medicineSearch = '';

    public function mount(int $visitId): void
    {
        $this->visitId = Visit::findOrFail($visitId)->id;
        $open = PatientPrescription::query()->where('visit_id', $this->visitId)->where('status', ClinicalStatus::Open->value)->latest('id')->first();

        if ($open !== null) {
            $this->edit($open->id);
        }
    }

    public function start(): void
    {
        $this->edit(PatientPrescriptions::create(Visit::findOrFail($this->visitId), Auth::user())->id);
    }

    public function edit(int $id): void
    {
        $rx = PatientPrescription::with('items')->where('visit_id', $this->visitId)->findOrFail($id);
        abort_if($rx->status === ClinicalStatus::Signed, 404);
        $this->editingId = $rx->id;
        $this->notes = (string) $rx->notes;
        $this->items = $rx->items->map(fn ($i) => [
            'product_id' => (string) $i->product_id, 'medicine' => $i->medicine, 'dose' => (string) $i->dose, 'frequency' => (string) $i->frequency?->value,
            'days' => (string) $i->days, 'timing' => (string) $i->timing?->value, 'instructions' => (string) $i->instructions,
            'quantity' => $i->quantity !== null ? rtrim(rtrim((string) $i->quantity, '0'), '.') : '',
        ])->all() ?: [self::blank()];
    }

    public function addRow(?int $productId = null): void
    {
        $product = $productId ? Product::findOrFail($productId) : null;
        $row = self::blank();

        if ($product !== null) {
            $row['product_id'] = (string) $product->id;
            $row['medicine'] = $product->name;
        }

        $last = end($this->items);
        $this->items = $last && trim($last['medicine']) === '' ? [...array_slice($this->items, 0, -1), $row] : [...$this->items, $row];
        $this->medicineSearch = '';
    }

    public function removeRow(int $index): void
    {
        unset($this->items[$index]);
        $this->items = array_values($this->items) ?: [self::blank()];
    }

    public function save(bool $quiet = false): void
    {
        try {
            PatientPrescriptions::save($this->prescription(), $this->items, $this->notes, Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        if (! $quiet) {
            $this->toastSuccess('Prescription saved.');
        }
    }

    public function sign(): void
    {
        $this->save(true);

        if ($this->getErrorBag()->isNotEmpty()) {
            return;
        }

        try {
            PatientPrescriptions::sign($this->prescription(), Auth::user());
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->editingId = null;
        $this->items = [];
        $this->toastSuccess('Prescription signed. Print it, or give it out from the dispensary.');
    }

    protected function prescription(): PatientPrescription
    {
        return PatientPrescription::where('visit_id', $this->visitId)->findOrFail($this->editingId);
    }

    protected static function blank(): array
    {
        return ['product_id' => '', 'medicine' => '', 'dose' => '', 'frequency' => '', 'days' => '', 'timing' => '', 'instructions' => '', 'quantity' => ''];
    }

    public function with(): array
    {
        $stocked = Auth::user()->shop->usesTool(HealthTool::Dispensary);

        return [
            'signed' => PatientPrescription::with('items')->where('visit_id', $this->visitId)->where('status', ClinicalStatus::Signed->value)->orderBy('id')->get(),
            'stocked' => $stocked,
            'medicineMatches' => $stocked && mb_strlen($this->medicineSearch) >= 2
                ? Product::query()->where('name', 'like', '%'.$this->medicineSearch.'%')->orderBy('name')->limit(8)->get(['id', 'name'])
                : collect(),
        ];
    }
}; ?>

<x-ui.card class="p-5" data-prescription>
    <div class="mb-3 flex items-center justify-between">
        <h3 class="text-sm font-semibold text-ink">Prescription</h3>
        @if ($editingId === null)
            <x-ui.button size="sm" wire:click="start" data-new-rx>{{ $signed->isEmpty() ? 'Write prescription' : 'New prescription' }}</x-ui.button>
        @endif
    </div>

    @foreach ($signed as $rx)
        <div class="mb-3 rounded-lg border border-line p-3 text-sm" wire:key="rx-{{ $rx->id }}">
            <div class="mb-1 flex justify-between">
                <span class="text-xs text-ink-faint">{{ $rx->number() }} · signed {{ $rx->signed_at->timezone('Asia/Karachi')->format('d M g:i A') }}{{ $rx->dispensed_at ? ' · given out' : '' }}</span>
                <a href="{{ route('health.print', ['kind' => 'prescription', 'id' => $rx->id]) }}" target="_blank" class="text-xs text-link hover:underline">Print</a>
            </div>
            @foreach ($rx->items as $item)
                <p><strong>{{ $item->medicine }}</strong> <span class="text-ink-muted">{{ $item->summary() }}</span></p>
            @endforeach
            @if ($rx->notes)<p class="mt-1 text-ink-muted">{{ $rx->notes }}</p>@endif
        </div>
    @endforeach

    @if ($editingId !== null)
        <form wire:submit="save" class="space-y-3">
            @if ($stocked)
                <div>
                    <x-ui.input wire:model.live.debounce.300ms="medicineSearch" placeholder="Add from the dispensary…" aria-label="Find a medicine in stock" />
                    @foreach ($medicineMatches as $m)
                        <button type="button" wire:click="addRow({{ $m->id }})" class="block w-full rounded px-2 py-1 text-left text-sm hover:bg-surface-sunken">{{ $m->name }}</button>
                    @endforeach
                </div>
            @endif

            @foreach ($items as $i => $item)
                <div class="grid grid-cols-2 gap-2 rounded-lg border border-line p-2 sm:grid-cols-12" wire:key="row-{{ $i }}">
                    <x-ui.input wire:model="items.{{ $i }}.medicine" placeholder="Medicine and strength" class="col-span-2 sm:col-span-4" aria-label="Medicine" />
                    <x-ui.input wire:model="items.{{ $i }}.dose" placeholder="1 tablet" class="sm:col-span-2" aria-label="Dose" />
                    <x-ui.select wire:model="items.{{ $i }}.frequency" class="sm:col-span-2" aria-label="How often">
                        <option value="">How often</option>
                        @foreach (MedicineFrequency::cases() as $f)
                            <option value="{{ $f->value }}">{{ $f->label() }} · {{ $f->english() }}</option>
                        @endforeach
                    </x-ui.select>
                    <x-ui.input type="number" min="1" wire:model="items.{{ $i }}.days" placeholder="Days" aria-label="Days" />
                    <x-ui.select wire:model="items.{{ $i }}.timing" class="sm:col-span-2" aria-label="When">
                        <option value="">When</option>
                        @foreach (MedicineTiming::cases() as $t)
                            <option value="{{ $t->value }}">{{ $t->english() }}</option>
                        @endforeach
                    </x-ui.select>
                    <button type="button" wire:click="removeRow({{ $i }})" class="text-sm text-ink-faint hover:text-danger" aria-label="Remove">✕</button>
                    <x-ui.input wire:model="items.{{ $i }}.instructions" placeholder="Other instructions" class="col-span-2 sm:col-span-9" aria-label="Instructions" />
                    <x-ui.input type="number" step="0.001" wire:model="items.{{ $i }}.quantity" placeholder="Qty" class="sm:col-span-3" aria-label="Quantity to give" />
                </div>
            @endforeach
            <x-ui.error :messages="collect($errors->getMessages())->flatten()->all()" />
            <button type="button" wire:click="addRow" class="text-sm text-link hover:underline">+ Add a medicine</button>
            <x-ui.field label="Advice for the patient" name="notes" for="rxNotes">
                <textarea wire:model="notes" id="rxNotes" rows="2" class="block w-full rounded-lg border-line-strong bg-surface px-3 py-2 text-sm text-ink focus:border-link focus:ring-link"></textarea>
            </x-ui.field>
            <div class="flex justify-end gap-2">
                <x-ui.button variant="secondary" type="submit">Save</x-ui.button>
                <x-ui.button type="button" wire:click="sign" wire:confirm="Sign this prescription? After signing it can't be changed." data-sign-rx>Sign</x-ui.button>
            </div>
        </form>
    @endif
</x-ui.card>
