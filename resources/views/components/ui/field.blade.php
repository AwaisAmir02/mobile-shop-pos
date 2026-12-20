@props(['label' => null, 'name' => null, 'for' => null, 'required' => false, 'help' => null])

<div {{ $attributes->only('class') }}>
    @if ($label)
        <x-ui.label :for="$for ?? $name" :value="is_string($label) ? \App\Enums\ShopTerm::heading($label) : $label" :required="$required" />
    @endif

    <div @if ($label) class="mt-1.5" @endif>
        {{ $slot }}
    </div>

    @if ($help && ! ($name && $errors->has($name)))
        <p class="mt-1 text-sm text-ink-faint">{{ $help }}</p>
    @endif

    @if ($name)
        <x-ui.error :messages="$errors->get($name)" class="mt-1" />
    @endif
</div>
