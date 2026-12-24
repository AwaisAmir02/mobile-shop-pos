{{-- Adding or changing a plan (meal-plans.index). --}}
<x-ui.modal name="meal-plan-form" max-width="2xl">
    <form wire:submit="save" class="space-y-4 p-6" data-meal-plan-form>
        <h2 class="text-lg font-bold text-ink">{{ $editingId ? 'Edit plan' : 'New plan' }}</h2>
        <div class="grid gap-3 sm:grid-cols-2">
            <x-ui.field label="Customer" name="customerId" for="mpCustomer" help="Billed to their account">
                <select wire:model="customerId" id="mpCustomer" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    <option value="">Choose…</option>
                    @foreach ($customers as $customer)
                        <option value="{{ $customer->id }}">{{ $customer->business_name ?: $customer->name }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <x-ui.field label="Name" name="name" for="mpName"><x-ui.input wire:model="name" id="mpName" placeholder="Lunch tiffin" /></x-ui.field>
        </div>
        <fieldset>
            <legend class="mb-1 text-sm font-medium text-ink">Delivers on</legend>
            <div class="flex flex-wrap gap-3" data-weekdays>
                @foreach (range(1, 7) as $day)
                    <label class="flex items-center gap-1.5 text-sm text-ink">
                        <input type="checkbox" wire:model="weekdays" value="{{ $day }}" class="rounded border-line-strong text-primary focus:ring-link">
                        {{ \App\Models\MealPlan::dayName($day) }}
                    </label>
                @endforeach
            </div>
            @error('weekdays')<p class="mt-1 text-xs text-danger">{{ $message }}</p>@enderror
        </fieldset>
        <div class="grid gap-3 sm:grid-cols-3">
            <x-ui.field label="Billed" name="cycle" for="mpCycle">
                <select wire:model="cycle" id="mpCycle" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                    @foreach (\App\Enums\MealPlanCycle::cases() as $option)
                        <option value="{{ $option->value }}">{{ $option->label() }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            <x-ui.field label="Priced" name="pricing" for="mpPricing">
                <select wire:model.live="pricing" id="mpPricing" class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link" data-pricing>
                    @foreach (\App\Enums\MealPlanPricing::cases() as $option)
                        <option value="{{ $option->value }}">{{ $option->label() }}</option>
                    @endforeach
                </select>
            </x-ui.field>
            @if ($pricing === \App\Enums\MealPlanPricing::Fixed->value)
                <x-ui.field label="Price each period (Rs)" name="cyclePrice" for="mpPrice" help="Skips don't change it">
                    <x-ui.input wire:model="cyclePrice" id="mpPrice" type="number" min="0" step="0.01" />
                </x-ui.field>
            @endif
            <x-ui.field label="Starts" name="startsOn" for="mpStarts"><x-ui.input wire:model="startsOn" id="mpStarts" type="date" /></x-ui.field>
            <x-ui.field label="Ends" name="endsOn" for="mpEnds" help="Optional"><x-ui.input wire:model="endsOn" id="mpEnds" type="date" /></x-ui.field>
            <x-ui.field label="Time" name="deliveryTime" for="mpTime" help="Optional"><x-ui.input wire:model="deliveryTime" id="mpTime" placeholder="1 pm" /></x-ui.field>
        </div>
        <x-ui.field label="Deliver to" name="deliveryAddress" for="mpAddress" help="Optional"><x-ui.input wire:model="deliveryAddress" id="mpAddress" /></x-ui.field>

        <fieldset class="border-t border-line pt-4" data-meal-plan-lines>
            <legend class="mb-2 text-sm font-medium text-ink">What it delivers</legend>
            <p class="mb-2 text-xs text-ink-faint">An item from your list, or your own words ("Lunch, chef's choice"). A day makes the line that day's only.</p>
            @error('lines')<p class="mb-2 text-xs text-danger">{{ $message }}</p>@enderror
            <div class="space-y-3">
                @foreach ($lines as $i => $line)
                    <div class="grid gap-2 rounded-lg border border-line p-3 sm:grid-cols-2" wire:key="mp-line-{{ $i }}">
                        <div>
                            <select wire:model.live="lines.{{ $i }}.source" aria-label="Item"
                                class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                <option value="">Own words…</option>
                                @if ($menuItems->isNotEmpty())
                                    <optgroup label="Menu">
                                        @foreach ($menuItems as $menuItem)<option value="m:{{ $menuItem->id }}">{{ $menuItem->name }}</option>@endforeach
                                    </optgroup>
                                @endif
                                @if ($products->isNotEmpty())
                                    <optgroup label="Products">
                                        @foreach ($products as $product)<option value="p:{{ $product->id }}">{{ $product->name }}</option>@endforeach
                                    </optgroup>
                                @endif
                            </select>
                            @error('lines.'.$i.'.source')<p class="mt-1 text-xs text-danger">{{ $message }}</p>@enderror
                        </div>
                        <div>
                            <x-ui.input wire:model="lines.{{ $i }}.name" aria-label="Name" placeholder="Name" />
                            @error('lines.'.$i.'.name')<p class="mt-1 text-xs text-danger">{{ $message }}</p>@enderror
                        </div>
                        <div class="grid grid-cols-3 gap-2 sm:col-span-2">
                            <div>
                                <select wire:model="lines.{{ $i }}.weekday" aria-label="Day"
                                    class="block w-full rounded-lg border-line-strong bg-surface text-sm text-ink focus:border-link focus:ring-link">
                                    <option value="">Each day</option>
                                    @foreach (range(1, 7) as $day)<option value="{{ $day }}">{{ \App\Models\MealPlan::dayName($day) }}</option>@endforeach
                                </select>
                                @error('lines.'.$i.'.weekday')<p class="mt-1 text-xs text-danger">{{ $message }}</p>@enderror
                            </div>
                            <div>
                                <x-ui.input wire:model="lines.{{ $i }}.quantity" aria-label="Quantity" type="number" min="0" step="any" placeholder="Qty" />
                                @error('lines.'.$i.'.quantity')<p class="mt-1 text-xs text-danger">{{ $message }}</p>@enderror
                            </div>
                            <div class="flex gap-1">
                                <x-ui.input wire:model="lines.{{ $i }}.unit_price" aria-label="Price" type="number" min="0" step="0.01" placeholder="Rs" />
                                <button type="button" wire:click="removeLine({{ $i }})" class="px-1 text-ink-faint hover:text-danger" aria-label="Remove line">×</button>
                            </div>
                            @error('lines.'.$i.'.unit_price')<p class="col-span-3 text-xs text-danger">{{ $message }}</p>@enderror
                        </div>
                    </div>
                @endforeach
            </div>
            <x-ui.button type="button" size="sm" variant="ghost" class="mt-2" wire:click="addLine" data-add-line>Add a line</x-ui.button>
        </fieldset>
        <x-ui.field label="Note" name="note" for="mpNote" help="Optional, for the kitchen"><x-ui.input wire:model="note" id="mpNote" /></x-ui.field>
        <p
            class="text-xs text-ink-faint">Each period is billed by itself, unpaid, on the customer's account: one for what was delivered the day
            after it ends, or a fixed price when it starts. Products leave stock when billed.</p>
        <div class="flex justify-end gap-3">
            <x-ui.button type="button" variant="secondary" x-on:click="$dispatch('close-modal', { name: 'meal-plan-form' })">Cancel</x-ui.button>
            <x-ui.button type="submit">Save</x-ui.button>
        </div>
    </form>
</x-ui.modal>
