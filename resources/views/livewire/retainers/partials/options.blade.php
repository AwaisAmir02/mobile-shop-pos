{{-- Retainers in a "Project or retainer" list, each as "r" and its id. --}}
@if ($retainers->isNotEmpty())
    <optgroup label="Retainers">
        @foreach ($retainers as $retainer)
            <option value="r{{ $retainer->id }}">{{ $retainer->name }}</option>
        @endforeach
    </optgroup>
@endif
