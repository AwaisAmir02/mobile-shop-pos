<?php

use App\Actions\HealthClaims;
use App\Enums\PayerKind;
use App\Livewire\Concerns\Toasts;
use App\Models\HealthPayer;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Volt\Component;

/** Health Setup › Panels & insurers: the list claims are made on, the shop's own. */
new class extends Component
{
    use Toasts;

    public string $payerName = '';
    public string $kind = 'insurer';
    public string $contact = '';

    public function add(): void
    {
        try {
            HealthClaims::savePayer(Auth::user()->shop_id, $this->payerName, PayerKind::from($this->kind), $this->contact);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return;
        }

        $this->reset(['payerName', 'contact']);
        $this->toastSuccess('Added.');
    }

    public function toggle(int $id): void
    {
        $payer = HealthPayer::findOrFail($id);
        HealthClaims::savePayer($payer->shop_id, $payer->name, $payer->kind, $payer->contact, ! $payer->is_active, $payer);
    }

    public function with(): array
    {
        return ['payers' => HealthPayer::query()->orderBy('name')->get()];
    }
}; ?>

<x-ui.card class="p-5">
    <h3 class="mb-3 font-semibold text-ink">Panels &amp; insurers</h3>
    @foreach ($payers as $p)
        <div class="flex items-center justify-between border-b border-line py-2 text-sm last:border-0" wire:key="py-{{ $p->id }}">
            <span><strong @class(['text-ink-faint' => ! $p->is_active])>{{ $p->name }}</strong> <span class="text-ink-faint">{{ $p->kind->label() }}{{ $p->contact ? ' · '.$p->contact : '' }}</span></span>
            <x-ui.button size="sm" variant="ghost" wire:click="toggle({{ $p->id }})">{{ $p->is_active ? 'Stop using' : 'Use again' }}</x-ui.button>
        </div>
    @endforeach
    <form wire:submit="add" class="mt-4 grid gap-2 sm:grid-cols-4">
        <x-ui.input wire:model="payerName" placeholder="State Life, Jubilee, company…" class="sm:col-span-2" aria-label="Name" />
        <x-ui.select wire:model="kind" aria-label="Kind">
            @foreach (PayerKind::cases() as $k)
                <option value="{{ $k->value }}">{{ $k->label() }}</option>
            @endforeach
        </x-ui.select>
        <x-ui.button type="submit">Add</x-ui.button>
        <x-ui.input wire:model="contact" placeholder="Contact (optional)" class="sm:col-span-2" aria-label="Contact" />
    </form>
    <x-ui.error :messages="$errors->get('payerName')" />
</x-ui.card>
